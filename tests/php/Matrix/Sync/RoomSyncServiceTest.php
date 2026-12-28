<?php

declare(strict_types=1);
/**
 * SPDX-FileCopyrightText: 2026 Nextcloud GmbH and Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\Talk\Tests\php\Matrix\Sync;

use GuzzleHttp\Psr7\Response as Psr7Response;
use OCA\Talk\Chat\ChatManager;
use OCA\Talk\Events\AAttendeeRemovedEvent;
use OCA\Talk\Exceptions\ParticipantNotFoundException;
use OCA\Talk\Exceptions\RoomNotFoundException;
use OCA\Talk\Manager;
use OCA\Talk\Matrix\BackgroundJob\MatrixRoomHistoryImport;
use OCA\Talk\Matrix\Client\Client;
use OCA\Talk\Matrix\Client\Exception\MatrixException;
use OCA\Talk\Matrix\Client\Exception\RateLimitedException;
use OCA\Talk\Matrix\Client\Exception\TransportException;
use OCA\Talk\Matrix\Client\Exception\UnknownTokenException;
use OCA\Talk\Matrix\Client\Model\Event;
use OCA\Talk\Matrix\Client\Model\SyncBatch;
use OCA\Talk\Matrix\Model\Account;
use OCA\Talk\Matrix\Model\EventMap;
use OCA\Talk\Matrix\Model\EventMapMapper;
use OCA\Talk\Matrix\Model\HistoryEvent;
use OCA\Talk\Matrix\Model\HistoryEventMapper;
use OCA\Talk\Matrix\Model\MatrixMember;
use OCA\Talk\Matrix\Model\MatrixMemberMapper;
use OCA\Talk\Matrix\Model\MatrixRoom;
use OCA\Talk\Matrix\Model\MatrixRoomMapper;
use OCA\Talk\Matrix\Service\CryptoService;
use OCA\Talk\Matrix\Sync\MessageSyncService;
use OCA\Talk\Matrix\Sync\RoomSyncService;
use OCA\Talk\Model\Attendee;
use OCA\Talk\Model\AttendeeMapper;
use OCA\Talk\Participant;
use OCA\Talk\Room;
use OCA\Talk\Service\AvatarService;
use OCA\Talk\Service\ParticipantService;
use OCA\Talk\Service\RoomService;
use OCA\Talk\Webinary;
use OCP\AppFramework\Db\DoesNotExistException;
use OCP\AppFramework\Utility\ITimeFactory;
use OCP\BackgroundJob\IJobList;
use OCP\Comments\IComment;
use OCP\IL10N;
use OCP\Lock\LockedException;
use OCP\Notification\IManager as INotificationManager;
use OCP\Notification\INotification;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\MockObject\MockObject;
use Psr\Log\LoggerInterface;
use Test\TestCase;

class RoomSyncServiceTest extends TestCase {
	private Manager&MockObject $manager;
	private RoomService&MockObject $roomService;
	private ParticipantService&MockObject $participantService;
	private MatrixRoomMapper&MockObject $roomMapper;
	private MatrixMemberMapper&MockObject $memberMapper;
	private AttendeeMapper&MockObject $attendeeMapper;
	private EventMapMapper&MockObject $eventMapMapper;
	private HistoryEventMapper&MockObject $historyEventMapper;
	/** @var list<HistoryEvent> Events found by the search of the history, like in the database */
	private array $historyEvents = [];
	private int $lastHistoryEventId = 0;
	private MessageSyncService&MockObject $messageSyncService;
	private ChatManager&MockObject $chatManager;
	private CryptoService&MockObject $cryptoService;
	/** @var list<array{0: string, 1: string}> */
	private array $roomKeys = [];
	private AvatarService&MockObject $avatarService;
	private Client&MockObject $client;
	private INotificationManager&MockObject $notificationManager;
	private IJobList&MockObject $jobList;
	private INotification&MockObject $notification;
	private Room&MockObject $room;
	/** @var array<string, MatrixMember> */
	private array $insertedMembers = [];
	private int $now = 0;
	private LoggerInterface&MockObject $logger;
	private RoomSyncService $service;

	protected function setUp(): void {
		parent::setUp();
		$this->manager = $this->createMock(Manager::class);
		$this->roomService = $this->createMock(RoomService::class);
		$this->participantService = $this->createMock(ParticipantService::class);
		$this->roomMapper = $this->createMock(MatrixRoomMapper::class);
		$this->memberMapper = $this->createMock(MatrixMemberMapper::class);
		$this->memberMapper->method('insert')->willReturnCallback(function (MatrixMember $member): MatrixMember {
			$inserted = MatrixMember::fromRow([
				'id' => (string)(count($this->insertedMembers) + 1),
				'matrix_room_id' => $member->getMatrixRoomId(),
				'mxid' => $member->getMxid(),
				'membership' => $member->getMembership(),
				'display_name' => $member->getDisplayName(),
				'account_id' => $member->getAccountId(),
			]);
			$this->insertedMembers[$member->getMxid()] = $inserted;
			return $inserted;
		});
		$this->attendeeMapper = $this->createMock(AttendeeMapper::class);
		$this->eventMapMapper = $this->createMock(EventMapMapper::class);
		$this->historyEventMapper = $this->createMock(HistoryEventMapper::class);
		$this->historyEventMapper->method('add')->willReturnCallback(function (string $matrixRoomId, array $events): void {
			foreach ($events as $event) {
				// Snowflake ids grow with every insert
				$this->historyEvents[] = HistoryEvent::fromRow([
					'id' => (string)++$this->lastHistoryEventId,
					'matrix_room_id' => $matrixRoomId,
					'event_id' => $event->eventId,
					'event' => json_encode($event->toArray(), JSON_THROW_ON_ERROR),
				]);
			}
		});
		$this->historyEventMapper->method('getOldest')->willReturnCallback(fn (string $matrixRoomId, int $limit): array => array_slice(array_reverse(array_values(array_filter(
			$this->historyEvents, static fn (HistoryEvent $historyEvent): bool => $historyEvent->getMatrixRoomId() === $matrixRoomId))), 0, $limit));
		$this->historyEventMapper->method('getByEventIds')->willReturnCallback(fn (string $matrixRoomId, array $eventIds): array => array_values(array_filter(
			$this->historyEvents, static fn (HistoryEvent $historyEvent): bool => $historyEvent->getMatrixRoomId() === $matrixRoomId && in_array($historyEvent->getEventId(), $eventIds, true))));
		$this->historyEventMapper->method('update')->willReturnArgument(0);
		$this->historyEventMapper->method('deleteUpTo')->willReturnCallback(function (string $matrixRoomId, HistoryEvent $newest): void {
			$this->historyEvents = array_values(array_filter($this->historyEvents, static fn (HistoryEvent $historyEvent): bool => $historyEvent->getMatrixRoomId() !== $matrixRoomId
				|| (int)$historyEvent->getId() < (int)$newest->getId()));
		});
		$this->messageSyncService = $this->createMock(MessageSyncService::class);
		$this->chatManager = $this->createMock(ChatManager::class);
		$this->cryptoService = $this->createMock(CryptoService::class);
		$this->cryptoService->method('processSync')->willReturnCallback(fn (): array => $this->roomKeys);
		$this->avatarService = $this->createMock(AvatarService::class);
		$this->client = $this->createMock(Client::class);
		$this->logger = $this->createMock(LoggerInterface::class);
		$this->notification = $this->createMock(INotification::class);
		foreach (['setApp', 'setUser', 'setObject', 'setSubject', 'setDateTime'] as $setter) {
			$this->notification->method($setter)->willReturnSelf();
		}
		$this->notificationManager = $this->createMock(INotificationManager::class);
		$this->jobList = $this->createMock(IJobList::class);
		$this->notificationManager->method('createNotification')->willReturn($this->notification);
		$timeFactory = $this->createMock(ITimeFactory::class);
		$timeFactory->method('getDateTime')->willReturnCallback(static fn (string $time = 'now'): \DateTime => new \DateTime($time === 'now' ? '2026-10-09 12:00:00' : $time));
		$timeFactory->method('getTime')->willReturnCallback(fn (): int => $this->now);
		$this->room = $this->createMock(Room::class);
		$this->room->method('getId')->willReturn(23);

		$l = $this->createMock(IL10N::class);
		$l->method('t')->willReturnArgument(0);

		$this->service = new RoomSyncService(
			$this->manager,
			$this->roomService,
			$this->participantService,
			$this->roomMapper,
			$this->memberMapper,
			$this->attendeeMapper,
			$this->eventMapMapper,
			$this->historyEventMapper,
			$this->messageSyncService,
			$this->chatManager,
			$this->cryptoService,
			$this->avatarService,
			$this->notificationManager,
			$this->jobList,
			$timeFactory,
			$l,
			$this->logger,
		);
	}

	private function account(): Account {
		return Account::fromRow([
			'id' => '7',
			'user_id' => 'alice',
			'mxid' => '@alice:example.org',
		]);
	}

	private function matrixRoom(int $roomId = 23): MatrixRoom {
		return MatrixRoom::fromRow([
			'id' => '100',
			'account_id' => '7',
			'room_id' => $roomId,
			'matrix_room_id' => '!room:example.org',
			'name' => null,
			'topic' => null,
			'canonical_alias' => null,
		]);
	}

	private function member(string $mxid, string $membership, ?string $accountId = null, ?string $displayName = null): MatrixMember {
		return MatrixMember::fromRow([
			'id' => '1' . strlen($mxid),
			'matrix_room_id' => '100',
			'mxid' => $mxid,
			'membership' => $membership,
			'display_name' => $displayName,
			'account_id' => $accountId,
		]);
	}

	private function participant(string $actorType, string $actorId, string $displayName = ''): Participant&MockObject {
		$attendee = Attendee::fromRow([
			'actor_type' => $actorType,
			'actor_id' => $actorId,
			'display_name' => $displayName,
		]);
		$participant = $this->createMock(Participant::class);
		$participant->method('getAttendee')->willReturn($attendee);
		return $participant;
	}

	private static function memberEvent(string $mxid, string $membership, ?string $displayName = null): array {
		$content = ['membership' => $membership];
		if ($displayName !== null) {
			$content['displayname'] = $displayName;
		}
		return ['type' => 'm.room.member', 'state_key' => $mxid, 'sender' => $mxid, 'content' => $content];
	}

	private static function batch(array $joinedRoom, array $left = []): SyncBatch {
		return SyncBatch::fromArray([
			'next_batch' => 'next',
			'rooms' => [
				'join' => $joinedRoom === [] ? [] : ['!room:example.org' => $joinedRoom],
				'leave' => array_fill_keys($left, []),
			],
		]);
	}

	public function testNewRoom(): void {
		$this->now = 1000;
		// The lazy-loading sync may not bring all members, the full list is fetched before the history import starts
		$this->client->expects(self::once())
			->method('getMemberEvents')
			->willReturn([
				Event::fromArray(self::memberEvent('@alice:example.org', 'join', 'Alice')),
				Event::fromArray(self::memberEvent('@bob:example.org', 'join', 'Bob')),
				Event::fromArray(self::memberEvent('@carol:example.org', 'invite', 'Carol')),
			]);
		$this->roomMapper->method('getByMatrixRoomId')->with('7', '!room:example.org')->willThrowException(new DoesNotExistException(''));
		$this->roomMapper->expects(self::once())
			->method('insert')
			->willReturnCallback(static function (MatrixRoom $matrixRoom): MatrixRoom {
				self::assertSame('7', $matrixRoom->getAccountId(), 'Mirrored for the syncing account');
				return MatrixRoom::fromRow([
					'id' => '100',
					'account_id' => $matrixRoom->getAccountId(),
					'room_id' => 0,
					'matrix_room_id' => $matrixRoom->getMatrixRoomId(),
				]);
			});
		$this->roomService->expects(self::once())
			->method('createConversation')
			->with(Room::TYPE_GROUP, 'Bob and Carol', null, Room::OBJECT_TYPE_MATRIX, '100', '', Room::READ_ONLY, Room::LISTABLE_NONE, 0, Webinary::LOBBY_NONE, null, Webinary::SIP_DISABLED, RoomSyncService::DEFAULT_PERMISSIONS)
			->willReturn($this->room);
		$historyStates = [];
		$this->roomMapper->expects(self::exactly(2))
			->method('update')
			->willReturnCallback(static function (MatrixRoom $matrixRoom) use (&$historyStates, &$added): MatrixRoom {
				self::assertSame(23, $matrixRoom->getRoomId());
				self::assertNull($matrixRoom->getHistoryToken());
				$historyStates[] = [$matrixRoom->getHistoryState(), $added];
				return $matrixRoom;
			});
		$this->participantService->method('getParticipantsForRoom')->willReturn([]);
		$added = false;
		$this->participantService->expects(self::once())
			->method('addUsers')
			->with($this->room, [
				['actorType' => Attendee::ACTOR_USERS, 'actorId' => 'alice', 'displayName' => 'Alice', 'participantType' => Participant::USER],
				// The creator is admin while the room has no power levels
				['actorType' => Attendee::ACTOR_MATRIX, 'actorId' => '@bob:example.org', 'displayName' => 'Bob', 'participantType' => Participant::OWNER],
			])
			->willReturnCallback(static function () use (&$posted, &$added): array {
				self::assertTrue($posted, 'Posted before the users are added, so it is not unread');
				$added = true;
				return [];
			});

		$posted = false;
		$this->chatManager->expects(self::once())
			->method('addSystemMessage')
			->with($this->room, null, Attendee::ACTOR_MATRIX, '@bob:example.org', '{"message":"conversation_created","parameters":[]}', new \DateTime('@1600000000'), false)
			->willReturnCallback(function () use (&$posted): IComment {
				$posted = true;
				return $this->createMock(IComment::class);
			});
		// The history is loaded oldest first later on, it reaches the timeline
		$this->client->expects(self::never())->method('getMessages');
		$this->messageSyncService->expects(self::never())->method('apply');

		$stats = $this->service->process($this->account(), $this->client, self::batch([
			'state_after' => ['events' => [
				['event_id' => '$create', 'type' => 'm.room.create', 'state_key' => '', 'sender' => '@bob:example.org', 'origin_server_ts' => 1600000000123, 'content' => ['room_version' => '11']],
				self::memberEvent('@alice:example.org', 'join', 'Alice'),
				self::memberEvent('@bob:example.org', 'join', 'Bob'),
				self::memberEvent('@carol:example.org', 'invite', 'Carol'),
			]],
			'timeline' => ['events' => [self::messageEvent('$1')], 'prev_batch' => 't1'],
		]), false);

		self::assertSame(['rooms' => 1, 'messages' => 0, 'failed' => 0], $stats);
		// The history import job only starts once all members are participants
		self::assertSame([[MatrixRoom::HISTORY_PENDING, false], [MatrixRoom::HISTORY_SEEK, true]], $historyStates);
		self::assertSame('7', $this->insertedMembers['@alice:example.org']->getAccountId());
		self::assertNull($this->insertedMembers['@bob:example.org']->getAccountId());
		self::assertSame('invite', $this->insertedMembers['@carol:example.org']->getMembership());
	}

	public static function dataConversationCreator(): array {
		return [
			'the linked account' => ['@alice:example.org', Attendee::ACTOR_USERS, 'alice'],
			'another Matrix user' => ['@bob:example.org', Attendee::ACTOR_MATRIX, '@bob:example.org'],
		];
	}

	#[DataProvider('dataConversationCreator')]
	public function testConversationCreatedByTheCreatorOfTheMatrixRoom(string $creator, string $actorType, string $actorId): void {
		$this->roomMapper->method('getByMatrixRoomId')->willThrowException(new DoesNotExistException(''));
		$this->roomMapper->method('insert')->willReturnCallback(static fn (MatrixRoom $matrixRoom): MatrixRoom => MatrixRoom::fromRow(['id' => '100', 'account_id' => '7', 'room_id' => 0, 'matrix_room_id' => $matrixRoom->getMatrixRoomId()]));
		$this->roomService->method('createConversation')->willReturn($this->room);
		$this->participantService->method('getParticipantsForRoom')->willReturn([]);
		$this->chatManager->expects(self::once())
			->method('addSystemMessage')
			->with($this->room, null, $actorType, $actorId, '{"message":"conversation_created","parameters":[]}');

		$this->service->process($this->account(), $this->client, self::batch([
			'state_after' => ['events' => [
				['event_id' => '$create', 'type' => 'm.room.create', 'state_key' => '', 'sender' => $creator, 'origin_server_ts' => 1600000000123, 'content' => ['room_version' => '11']],
				self::memberEvent('@alice:example.org', 'join', 'Alice'),
			]],
			'timeline' => ['events' => []],
		]), false);
	}

	public function testEncryptedRoomIsHeldBackUntilVerified(): void {
		$this->roomMapper->method('getByMatrixRoomId')->willThrowException(new DoesNotExistException(''));
		$this->roomMapper->method('insert')->willReturnCallback(static fn (MatrixRoom $matrixRoom): MatrixRoom => MatrixRoom::fromRow([
			'id' => '100',
			'account_id' => $matrixRoom->getAccountId(),
			'room_id' => 0,
			'matrix_room_id' => $matrixRoom->getMatrixRoomId(),
		]));
		$this->cryptoService->method('holdsBackEncryptedRooms')->willReturn(true);
		$this->roomService->expects(self::never())->method('createConversation');
		$this->messageSyncService->expects(self::never())->method('apply');
		$this->cryptoService->expects(self::never())->method('requestRoomKeys');
		$this->roomMapper->expects(self::once())
			->method('update')
			->with(self::callback(static fn (MatrixRoom $matrixRoom): bool => $matrixRoom->getHeldBack() && $matrixRoom->getEncrypted()))
			->willReturnArgument(0);

		$stats = $this->service->process($this->account(), $this->client, self::batch([
			'state_after' => ['events' => [
				self::memberEvent('@alice:example.org', 'join', 'Alice'),
				['type' => 'm.room.encryption', 'state_key' => '', 'sender' => '@bob:example.org', 'content' => ['algorithm' => 'm.megolm.v1.aes-sha2']],
			]],
			'timeline' => ['events' => [['event_id' => '$1', 'type' => 'm.room.encrypted', 'sender' => '@bob:example.org', 'content' => ['session_id' => 'session']]]],
		]), false);

		self::assertSame(['rooms' => 1, 'messages' => 0, 'failed' => 0], $stats);
	}

	public function testMirroredEncryptedRoomIsNotHeldBack(): void {
		$this->existingRoom(null, ['@alice:example.org' => $this->member('@alice:example.org', 'join', '7')]);
		$this->cryptoService->method('holdsBackEncryptedRooms')->willReturn(true);
		$this->messageSyncService->expects(self::once())->method('apply')->willReturn(0);

		$this->service->process($this->account(), $this->client, self::batch([
			'state_after' => ['events' => [
				['type' => 'm.room.encryption', 'state_key' => '', 'sender' => '@bob:example.org', 'content' => ['algorithm' => 'm.megolm.v1.aes-sha2']],
			]],
			'timeline' => ['events' => []],
		]), false);
	}

	private function heldRoom(string $matrixRoomId = '!room:example.org'): MatrixRoom {
		return MatrixRoom::fromRow(['id' => '100', 'account_id' => '7', 'room_id' => 0, 'matrix_room_id' => $matrixRoomId, 'held_back' => true]);
	}

	public static function dataCanReleaseHeldRooms(): array {
		return [
			'verified' => [true, false, true],
			'unverified' => [true, true, false],
			'nothing held back' => [false, false, false],
		];
	}

	#[DataProvider('dataCanReleaseHeldRooms')]
	public function testCanReleaseHeldRooms(bool $held, bool $holdsBack, bool $expected): void {
		$this->roomMapper->method('getHeldBack')->with('7')->willReturn($held ? [$this->heldRoom()] : []);
		$this->cryptoService->method('holdsBackEncryptedRooms')->willReturn($holdsBack);

		self::assertSame($expected, $this->service->canReleaseHeldRooms($this->account(), $this->client));
	}

	public function testHeldRoomsAreMirroredOnceVerified(): void {
		$this->existingRoom(null, ['@alice:example.org' => $this->member('@alice:example.org', 'join', '7')]);
		$this->roomMapper->method('getHeldBack')->with('7')->willReturn([$this->heldRoom()]);
		$this->cryptoService->method('holdsBackEncryptedRooms')->willReturn(false);
		$this->client->expects(self::once())
			->method('sync')
			->with('', self::callback(static fn (string $filter): bool => json_decode($filter, true)['room']['rooms'] === ['!room:example.org']))
			->willReturn(self::batch(['timeline' => ['events' => []]]));
		$this->messageSyncService->expects(self::once())->method('apply')->willReturn(2);
		$account = $this->account();

		self::assertSame(['rooms' => 1, 'messages' => 2, 'failed' => 0, 'next' => null], $this->service->releaseHeldRooms($account, $this->client, PHP_INT_MAX));
		// Not mixed with the rooms that failed
		self::assertNull($account->getFailedRooms());
	}

	public function testHeldRoomsWaitForVerification(): void {
		$this->roomMapper->method('getHeldBack')->willReturn([$this->heldRoom()]);
		$this->cryptoService->method('holdsBackEncryptedRooms')->willReturn(true);
		$this->client->expects(self::never())->method('sync');
		$this->roomMapper->expects(self::never())->method('update');

		self::assertSame(['rooms' => 0, 'messages' => 0, 'failed' => 0, 'next' => null], $this->service->releaseHeldRooms($this->account(), $this->client, PHP_INT_MAX));
	}

	public function testReleaseContinuesAfterTheDeadline(): void {
		$this->now = 1000;
		$left = $this->heldRoom();
		$other = $this->heldRoom('!other:example.org');
		$this->roomMapper->method('getHeldBack')->willReturn([$left, $other]);
		$this->cryptoService->method('holdsBackEncryptedRooms')->willReturn(false);
		$this->client->expects(self::once())
			->method('sync')
			->willReturnCallback(function (): SyncBatch {
				$this->now = 1010;
				return self::batch([]);
			});

		self::assertSame(['rooms' => 1, 'messages' => 0, 'failed' => 0, 'next' => 1010], $this->service->releaseHeldRooms($this->account(), $this->client, 1010));
		self::assertFalse($left->getHeldBack(), 'The account left the room, nothing to release');
		self::assertTrue($other->getHeldBack(), 'The other room waits for the next turn');
	}

	public function testFailingHeldRoomContinuesAsFailedRoom(): void {
		$this->now = 1000;
		$held = $this->heldRoom();
		$this->roomMapper->method('getHeldBack')->willReturn([$held]);
		$this->cryptoService->method('holdsBackEncryptedRooms')->willReturn(false);
		$this->client->method('sync')->willThrowException(new \RuntimeException('Database error'));
		$account = $this->account();

		self::assertSame(['rooms' => 0, 'messages' => 0, 'failed' => 1, 'next' => null], $this->service->releaseHeldRooms($account, $this->client, PHP_INT_MAX));
		self::assertFalse($held->getHeldBack());
		self::assertSame(['!room:example.org' => ['attempts' => 0, 'retryAt' => 1000 + RoomSyncService::FAILED_ROOM_RETRY_DELAY]], $account->getFailedRoomsArray());
	}

	public function testReleaseWaitsForAnUnavailableHomeserver(): void {
		$this->now = 1000;
		$held = $this->heldRoom();
		$this->roomMapper->method('getHeldBack')->willReturn([$held, $this->heldRoom('!other:example.org')]);
		$this->cryptoService->method('holdsBackEncryptedRooms')->willReturn(false);
		$this->client->expects(self::once())->method('sync')->willThrowException(new TransportException('Timeout'));
		$account = $this->account();

		self::assertSame(['rooms' => 0, 'messages' => 0, 'failed' => 1, 'next' => 1000 + RoomSyncService::FAILED_ROOM_RETRY_DELAY], $this->service->releaseHeldRooms($account, $this->client, PHP_INT_MAX));
		self::assertTrue($held->getHeldBack());
		self::assertNull($account->getFailedRooms());
	}

	public function testReleaseStopsOnRejectedToken(): void {
		$this->roomMapper->method('getHeldBack')->willReturn([$this->heldRoom()]);
		$this->cryptoService->method('holdsBackEncryptedRooms')->willReturn(false);
		$this->client->method('sync')->willThrowException(new UnknownTokenException('Token expired'));

		$this->expectException(UnknownTokenException::class);
		$this->service->releaseHeldRooms($this->account(), $this->client, PHP_INT_MAX);
	}

	public function testWaitingRoomKeysAreRequestedAgain(): void {
		$this->cryptoService->method('takeKeysToRequestAgain')->willReturn(true);
		$this->roomMapper->method('getForAccount')->with('7')->willReturn([$this->matrixRoom(), $this->matrixRoom(0)]);
		$this->eventMapMapper->method('findWaitingForKey')->with('100')->willReturn([
			EventMap::fromRow(['id' => '1', 'event_id' => '$secret', 'sender' => '@bob:example.org', 'megolm_session' => 'session', 'ciphertext' => '{"session_id":"session"}']),
		]);
		$this->cryptoService->expects(self::once())
			->method('requestRoomKeys')
			->with(self::anything(), $this->client, '!room:example.org', self::callback(static fn (array $events): bool => count($events) === 1 && $events[0]->content === ['session_id' => 'session']), true)
			->willReturn([]);

		$this->service->process($this->account(), $this->client, self::batch([]), false);
	}

	public function testWithheldRoomKeyUpdatesPlaceholdersOfTheSender(): void {
		$this->existingRoom(null, []);
		$this->cryptoService->method('takeReceivedWithheld')->willReturn([['roomId' => '!room:example.org', 'sessionId' => 'session', 'sender' => '@bob:example.org', 'code' => 'm.unverified']]);
		$fromBob = EventMap::fromRow(['id' => '1', 'event_id' => '$1', 'sender' => '@bob:example.org', 'megolm_session' => 'session', 'ciphertext' => '{}']);
		$this->eventMapMapper->method('findWaitingForKey')->with('100')->willReturn([
			$fromBob,
			EventMap::fromRow(['id' => '2', 'event_id' => '$2', 'sender' => '@mallory:example.org', 'megolm_session' => 'session', 'ciphertext' => '{}']),
			EventMap::fromRow(['id' => '3', 'event_id' => '$3', 'sender' => '@bob:example.org', 'megolm_session' => 'other', 'ciphertext' => '{}']),
		]);
		$this->messageSyncService->expects(self::once())->method('updatePlaceholder')->with($fromBob, 'm.unverified');

		$this->service->process($this->account(), $this->client, self::batch([]), false);
	}

	public function testExistingRoomUpdatesMembersAndName(): void {
		$this->roomMapper->method('getByMatrixRoomId')->willReturn($this->matrixRoom());
		$this->manager->method('getRoomById')->with(23)->willReturn($this->room);
		$this->memberMapper->method('getForRoom')->with('100')->willReturn([
			'@alice:example.org' => $this->member('@alice:example.org', 'join', '7', 'Alice'),
			'@bob:example.org' => $this->member('@bob:example.org', 'join', null, 'Bob'),
		]);
		$this->roomService->expects(self::never())->method('createConversation');
		$this->roomService->expects(self::once())->method('setName')->with($this->room, 'Robert and @carol:example.org');
		$this->roomService->expects(self::once())->method('setDescription')->with($this->room, 'About us');

		$alice = $this->participant(Attendee::ACTOR_USERS, 'alice');
		$bob = $this->participant(Attendee::ACTOR_MATRIX, '@bob:example.org', 'Bob');
		$dave = $this->participant(Attendee::ACTOR_MATRIX, '@dave:example.org', 'Dave');
		$this->participantService->method('getParticipantsForRoom')->willReturn([$alice, $bob, $dave]);
		$this->participantService->expects(self::never())->method('updateDisplayNameForActor');
		$this->attendeeMapper->expects(self::once())
			->method('update')
			->with(self::callback(static fn (Attendee $attendee): bool => $attendee->getActorId() === '@bob:example.org' && $attendee->getDisplayName() === 'Robert'));
		$this->participantService->expects(self::once())
			->method('removeAttendee')
			->with($this->room, $dave, AAttendeeRemovedEvent::REASON_REMOVED);
		$this->participantService->expects(self::once())
			->method('addUsers')
			->with($this->room, [
				['actorType' => Attendee::ACTOR_MATRIX, 'actorId' => '@carol:example.org', 'displayName' => '@carol:example.org', 'participantType' => Participant::USER],
			]);

		$this->messageSyncService->expects(self::once())
			->method('apply')
			->with($this->room, self::anything(), self::countOf(3), self::anything(), self::callback(static fn (array $accounts): bool => array_keys($accounts) === ['@alice:example.org']), false)
			->willReturn(0);

		$stats = $this->service->process($this->account(), $this->client, self::batch([
			'state_after' => ['events' => [
				['type' => 'm.room.topic', 'state_key' => '', 'sender' => '@bob:example.org', 'content' => ['topic' => 'About us']],
				self::memberEvent('@bob:example.org', 'join', 'Robert'),
				self::memberEvent('@carol:example.org', 'join'),
			]],
			'timeline' => ['events' => [
				self::memberEvent('@bob:example.org', 'join', 'Bob'),
				self::memberEvent('@bob:example.org', 'join', 'Robert'),
				self::memberEvent('@carol:example.org', 'join'),
			]],
		]), false);

		self::assertSame(['rooms' => 1, 'messages' => 0, 'failed' => 0], $stats);
	}

	public function testEncryptedRoomIsWritableWithEncryption(): void {
		$this->existingRoom(null, ['@alice:example.org' => $this->member('@alice:example.org', 'join', '7')]);
		$this->cryptoService->method('isAvailable')->willReturn(true);
		$this->roomService->expects(self::once())->method('setReadOnly')->with($this->room, Room::READ_WRITE);

		$this->service->process($this->account(), $this->client, self::batch([
			'state_after' => ['events' => [['type' => 'm.room.encryption', 'state_key' => '', 'sender' => '@bob:example.org', 'content' => ['algorithm' => 'm.megolm.v1.aes-sha2']]]],
		]), false);
	}

	public function testRoomKeyRotationOfTheRoom(): void {
		$matrixRoom = $this->existingRoom(null, ['@alice:example.org' => $this->member('@alice:example.org', 'join', '7')]);
		$this->cryptoService->method('isAvailable')->willReturn(true);

		$this->service->process($this->account(), $this->client, self::batch([
			'state_after' => ['events' => [['type' => 'm.room.encryption', 'state_key' => '', 'sender' => '@bob:example.org', 'content' => ['algorithm' => 'm.megolm.v1.aes-sha2', 'rotation_period_ms' => 3600000, 'rotation_period_msgs' => 'many']]]],
		]), false);
		self::assertSame(3600000, $matrixRoom->getRotationPeriodMs());
		self::assertNull($matrixRoom->getRotationPeriodMsgs(), 'Invalid values are ignored');

		$this->service->process($this->account(), $this->client, self::batch(['timeline' => ['events' => []]]), false);
		self::assertTrue($matrixRoom->getEncrypted());
		self::assertSame(3600000, $matrixRoom->getRotationPeriodMs(), 'Kept when the state did not change');
	}

	public function testEncryptedRoomAndPowerLevels(): void {
		$this->roomMapper->method('getByMatrixRoomId')->willReturn($this->matrixRoom());
		$this->manager->method('getRoomById')->with(23)->willReturn($this->room);
		$this->room->method('getDefaultPermissions')->willReturn(Attendee::PERMISSIONS_DEFAULT);
		$this->memberMapper->method('getForRoom')->with('100')->willReturn([
			'@alice:example.org' => $this->member('@alice:example.org', 'join', '7', 'Alice'),
		]);
		$this->roomService->expects(self::once())->method('setReadOnly')->with($this->room, Room::READ_ONLY);
		$this->roomService->expects(self::once())->method('setDefaultPermissions')->with($this->room, RoomSyncService::DEFAULT_PERMISSIONS);

		$alice = $this->participant(Attendee::ACTOR_USERS, 'alice');
		$this->participantService->method('getParticipantsForRoom')->willReturn([$alice]);
		$this->participantService->expects(self::once())
			->method('updatePermissions')
			->with($this->room, $alice, Attendee::PERMISSIONS_MODIFY_SET, Attendee::PERMISSIONS_CUSTOM | Attendee::PERMISSIONS_REACT);

		$this->service->process($this->account(), $this->client, self::batch([
			'state_after' => ['events' => [
				['type' => 'm.room.encryption', 'state_key' => '', 'sender' => '@bob:example.org', 'content' => ['algorithm' => 'm.megolm.v1.aes-sha2']],
				['type' => 'm.room.power_levels', 'state_key' => '', 'sender' => '@bob:example.org', 'content' => ['users' => ['@bob:example.org' => 100], 'events' => ['m.room.message' => 50]]],
			]],
		]), false);
	}

	private static function inviteBatch(): SyncBatch {
		return SyncBatch::fromArray([
			'next_batch' => 'next',
			'rooms' => ['invite' => ['!room:example.org' => ['invite_state' => ['events' => [
				['type' => 'm.room.name', 'state_key' => '', 'sender' => '@bob:example.org', 'content' => ['name' => 'Team']],
				['type' => 'm.room.member', 'state_key' => '@bob:example.org', 'sender' => '@bob:example.org', 'content' => ['membership' => 'join', 'displayname' => 'Bob']],
				['type' => 'm.room.member', 'state_key' => '@alice:example.org', 'sender' => '@bob:example.org', 'content' => ['membership' => 'invite']],
			]]]]],
		]);
	}

	public function testInvite(): void {
		$this->roomMapper->method('getByMatrixRoomId')->willThrowException(new DoesNotExistException(''));
		$this->roomMapper->expects(self::once())
			->method('insert')
			->willReturnCallback(static function (MatrixRoom $matrixRoom): MatrixRoom {
				self::assertSame('Team', $matrixRoom->getName());
				self::assertSame('7', $matrixRoom->getAccountId());
				return MatrixRoom::fromRow(['id' => '100', 'account_id' => '7', 'room_id' => 0, 'matrix_room_id' => $matrixRoom->getMatrixRoomId(), 'name' => 'Team']);
			});
		$this->memberMapper->method('getForRoom')->with('100')->willReturn([]);
		$this->roomService->expects(self::never())->method('createConversation');
		$this->notification->expects(self::once())->method('setObject')->with('matrix_invite', '100')->willReturnSelf();
		$this->notification->expects(self::once())
			->method('setSubject')
			->with('matrix_invite', ['inviter' => '@bob:example.org', 'inviterName' => 'Bob', 'roomName' => 'Team'])
			->willReturnSelf();
		$this->notificationManager->expects(self::once())->method('notify')->with($this->notification);

		self::assertSame(['rooms' => 0, 'messages' => 0, 'failed' => 0], $this->service->process($this->account(), $this->client, self::inviteBatch(), false));
		self::assertSame('invite', $this->insertedMembers['@alice:example.org']->getMembership());
		self::assertSame('7', $this->insertedMembers['@alice:example.org']->getAccountId());
	}

	public function testRepeatedInviteIsNotNotified(): void {
		$this->roomMapper->method('getByMatrixRoomId')->willReturn($this->matrixRoom(0));
		$this->memberMapper->method('getForRoom')->with('100')->willReturn([
			'@alice:example.org' => $this->member('@alice:example.org', 'invite', '7'),
		]);
		$this->memberMapper->expects(self::never())->method('insert');
		$this->notificationManager->expects(self::never())->method('notify');

		$this->service->process($this->account(), $this->client, self::inviteBatch(), false);
	}

	public function testJoinAfterInviteAndRoles(): void {
		$this->roomMapper->method('getByMatrixRoomId')->willReturn($this->matrixRoom());
		$this->manager->method('getRoomById')->with(23)->willReturn($this->room);
		$this->memberMapper->method('getForRoom')->with('100')->willReturn([
			'@alice:example.org' => $this->member('@alice:example.org', 'invite', '7', 'Alice'),
			'@bob:example.org' => $this->member('@bob:example.org', 'join', null, 'Bob'),
		]);
		$this->notification->expects(self::once())->method('setObject')->with('matrix_invite', '100')->willReturnSelf();
		$this->notificationManager->expects(self::once())->method('markProcessed')->with($this->notification);

		$alice = $this->participant(Attendee::ACTOR_USERS, 'alice', 'Alice');
		$bob = $this->participant(Attendee::ACTOR_MATRIX, '@bob:example.org', 'Bob');
		$this->participantService->method('getParticipantsForRoom')->willReturnOnConsecutiveCalls([$bob], [$alice, $bob]);
		$this->participantService->expects(self::once())
			->method('addUsers')
			->with($this->room, [
				['actorType' => Attendee::ACTOR_USERS, 'actorId' => 'alice', 'displayName' => 'Alice', 'participantType' => Participant::MODERATOR],
			]);
		$this->participantService->expects(self::exactly(2))
			->method('updateParticipantType')
			->willReturnCallback(function (Room $room, Participant $participant, int $participantType) use ($alice, $bob): void {
				// Alice was added as a mock with the default type, Bob has power level 100
				self::assertSame($participant === $alice ? Participant::MODERATOR : Participant::OWNER, $participantType);
			});
		$this->participantService->expects(self::never())->method('updatePermissions');

		$this->service->process($this->account(), $this->client, self::batch([
			'state_after' => ['events' => [
				self::memberEvent('@alice:example.org', 'join', 'Alice'),
				['type' => 'm.room.power_levels', 'state_key' => '', 'sender' => '@bob:example.org', 'content' => ['users' => ['@bob:example.org' => 100, '@alice:example.org' => 50]]],
			]],
		]), false);
	}

	/**
	 * @param array<string, MatrixMember> $members
	 */
	private function existingRoom(?string $avatarUrl, array $members): MatrixRoom {
		$matrixRoom = MatrixRoom::fromRow(['id' => '100', 'account_id' => '7', 'room_id' => 23, 'matrix_room_id' => '!room:example.org', 'avatar_url' => $avatarUrl]);
		$this->roomMapper->method('getByMatrixRoomId')->willReturn($matrixRoom);
		$this->manager->method('getRoomById')->with(23)->willReturn($this->room);
		$this->memberMapper->method('getForRoom')->with('100')->willReturn($members);
		$this->participantService->method('getParticipantsForRoom')->willReturn([]);
		return $matrixRoom;
	}

	public function testFetchesAllMembers(): void {
		$this->now = 1000;
		$matrixRoom = $this->existingRoom(null, [
			'@alice:example.org' => $this->member('@alice:example.org', 'join', '7'),
			'@dave:example.org' => $this->member('@dave:example.org', 'join', null, 'Dave'),
		]);
		$this->client->expects(self::once())
			->method('getMemberEvents')
			->with('!room:example.org', 'next')
			->willReturn([
				Event::fromArray(self::memberEvent('@alice:example.org', 'join', 'Alice')),
				Event::fromArray(self::memberEvent('@carol:example.org', 'join', 'Carol')),
			]);
		$updated = [];
		$this->memberMapper->method('update')->willReturnCallback(static function (MatrixMember $member) use (&$updated): MatrixMember {
			$updated[$member->getMxid()] = $member->getMembership();
			return $member;
		});
		$this->participantService->expects(self::once())
			->method('addUsers')
			->with($this->room, [
				['actorType' => Attendee::ACTOR_USERS, 'actorId' => 'alice', 'displayName' => 'Alice', 'participantType' => Participant::USER],
				['actorType' => Attendee::ACTOR_MATRIX, 'actorId' => '@carol:example.org', 'displayName' => 'Carol', 'participantType' => Participant::USER],
			]);

		$this->service->process($this->account(), $this->client, self::batch(['timeline' => ['events' => []]]), false);

		self::assertSame(['@dave:example.org' => 'leave'], array_intersect_key($updated, ['@dave:example.org' => true]));
		self::assertSame('join', $this->insertedMembers['@carol:example.org']->getMembership());
		self::assertFalse($matrixRoom->getMembersOutdated());
		self::assertSame(1000, $matrixRoom->getMembersFetchedAt());
	}

	public function testMembersNotFetchedDuringCooldown(): void {
		$this->now = 1000;
		$matrixRoom = $this->existingRoom(null, ['@alice:example.org' => $this->member('@alice:example.org', 'join', '7')]);
		$matrixRoom->setMembersFetchedAt(1000 - RoomSyncService::MEMBERS_RETRY_FETCH_COOLDOWN + 1);
		$this->client->expects(self::never())->method('getMemberEvents');

		$this->service->process($this->account(), $this->client, self::batch(['timeline' => ['events' => []]]), false);

		self::assertTrue($matrixRoom->getMembersOutdated());
	}

	public static function dataMembersOutdated(): array {
		return [
			'gap in the sync' => [['timeline' => ['events' => [], 'limited' => true]], false],
			'initial sync' => [['timeline' => ['events' => []]], true],
			'other member count' => [['summary' => ['m.joined_member_count' => 3], 'timeline' => ['events' => []]], false],
		];
	}

	#[DataProvider('dataMembersOutdated')]
	public function testMembersOutdated(array $joinedRoom, bool $initial): void {
		$matrixRoom = $this->existingRoom(null, ['@alice:example.org' => $this->member('@alice:example.org', 'join', '7')]);
		$matrixRoom->setMembersOutdated(false);
		$this->client->expects(self::never())->method('getMemberEvents');

		$this->service->process($this->account(), $this->client, self::batch($joinedRoom), $initial);

		self::assertTrue($matrixRoom->getMembersOutdated());
	}

	public function testMembersUpToDate(): void {
		$matrixRoom = $this->existingRoom(null, ['@alice:example.org' => $this->member('@alice:example.org', 'join', '7')]);
		$matrixRoom->setMembersOutdated(false);

		$this->service->process($this->account(), $this->client, self::batch(['summary' => ['m.joined_member_count' => 1], 'timeline' => ['events' => []]]), false);

		self::assertFalse($matrixRoom->getMembersOutdated());
	}

	public function testFailedMemberFetchWaitsForCooldown(): void {
		$this->now = 1000;
		$matrixRoom = $this->existingRoom(null, ['@alice:example.org' => $this->member('@alice:example.org', 'join', '7')]);
		$this->client->expects(self::once())->method('getMemberEvents')->willThrowException(new MatrixException('Unreachable'));
		$this->participantService->expects(self::never())->method('removeAttendee');

		$this->service->process($this->account(), $this->client, self::batch(['timeline' => ['events' => []]]), false);

		self::assertTrue($matrixRoom->getMembersOutdated());
		self::assertSame(1000, $matrixRoom->getMembersFetchedAt());
	}

	public function testPendingHistoryStartsOnceAllMembersAreParticipants(): void {
		$this->now = 1000;
		$matrixRoom = $this->existingRoom(null, ['@alice:example.org' => $this->member('@alice:example.org', 'join', '7')]);
		$matrixRoom->setHistoryState(MatrixRoom::HISTORY_PENDING);
		$this->client->expects(self::once())->method('getMemberEvents')->willReturn([Event::fromArray(self::memberEvent('@alice:example.org', 'join', 'Alice'))]);
		$this->messageSyncService->expects(self::never())->method('apply');
		$this->jobList->expects(self::once())->method('add')->with(MatrixRoomHistoryImport::class, ['matrixRoom' => '100']);

		$this->service->process($this->account(), $this->client, self::batch(['timeline' => ['events' => [self::messageEvent('$1')]]]), false);

		self::assertSame(MatrixRoom::HISTORY_SEEK, $matrixRoom->getHistoryState());
	}

	public function testPendingHistoryWaitsForTheFullMemberList(): void {
		$this->now = 1000;
		$matrixRoom = $this->existingRoom(null, ['@alice:example.org' => $this->member('@alice:example.org', 'join', '7')]);
		$matrixRoom->setHistoryState(MatrixRoom::HISTORY_PENDING);
		$this->client->expects(self::once())->method('getMemberEvents')->willThrowException(new MatrixException('Unreachable'));
		$this->messageSyncService->expects(self::never())->method('apply');
		$this->jobList->expects(self::never())->method('add');
		$this->roomService->method('setReadOnly')->willReturnCallback(static function (Room $room, int $state): bool {
			self::assertSame(Room::READ_ONLY, $state);
			return false;
		});

		$this->service->process($this->account(), $this->client, self::batch(['timeline' => ['events' => [self::messageEvent('$1')]]]), false);

		self::assertSame(MatrixRoom::HISTORY_PENDING, $matrixRoom->getHistoryState(), 'A later sync tries again');
	}

	public function testFailedRoomIsRecorded(): void {
		$this->now = 1000;
		$this->existingRoom(null, ['@alice:example.org' => $this->member('@alice:example.org', 'join', '7')]);
		$this->messageSyncService->method('apply')->willThrowException(new \RuntimeException('Database error'));
		$account = $this->account();

		$stats = $this->service->process($account, $this->client, self::batch(['timeline' => ['events' => []]]), false);

		self::assertSame(1, $stats['failed']);
		self::assertSame(['!room:example.org' => ['attempts' => 0, 'retryAt' => 1060]], $account->getFailedRoomsArray());
	}

	public function testRoomFailingAgainKeepsItsRetryTime(): void {
		$this->now = 1000;
		$this->roomMapper->method('getByMatrixRoomId')->willThrowException(new \RuntimeException('Database is gone'));
		$account = $this->account();
		$account->setFailedRoomsArray(['!room:example.org' => ['attempts' => 2, 'retryAt' => 1200]]);

		$this->service->process($account, $this->client, self::batch(['timeline' => ['events' => []]]), false);

		self::assertSame(['!room:example.org' => ['attempts' => 2, 'retryAt' => 1200]], $account->getFailedRoomsArray());
	}

	public function testFailedRoomIsSyncedAgainOnItsOwn(): void {
		$this->now = 1000;
		$this->existingRoom(null, ['@alice:example.org' => $this->member('@alice:example.org', 'join', '7')]);
		$account = $this->account();
		$account->setFailedRoomsArray([
			'!room:example.org' => ['attempts' => 1, 'retryAt' => 1000],
			'!later:example.org' => ['attempts' => 0, 'retryAt' => 1060],
		]);
		$this->client->expects(self::once())
			->method('sync')
			->with('', self::callback(static fn (string $filter): bool => json_decode($filter, true)['room']['rooms'] === ['!room:example.org']))
			->willReturn(self::batch(['timeline' => ['events' => []]]));
		$this->messageSyncService->expects(self::once())
			->method('apply')
			->with($this->room, self::anything(), self::anything(), self::anything(), self::anything(), false, false)
			->willReturn(2);

		self::assertSame(['rooms' => 1, 'messages' => 2, 'failed' => 0], $this->service->retryFailedRooms($account, $this->client, PHP_INT_MAX));
		self::assertSame(['!later:example.org' => ['attempts' => 0, 'retryAt' => 1060]], $account->getFailedRoomsArray());
	}

	public function testRetryStopsAfterTheDeadline(): void {
		$this->now = 1000;
		$account = $this->account();
		$account->setFailedRoomsArray([
			'!room:example.org' => ['attempts' => 0, 'retryAt' => 0],
			'!other:example.org' => ['attempts' => 0, 'retryAt' => 0],
		]);
		$this->client->expects(self::once())
			->method('sync')
			->willReturnCallback(function (): SyncBatch {
				$this->now = 1010;
				return self::batch([]);
			});

		self::assertSame(['rooms' => 1, 'messages' => 0, 'failed' => 0], $this->service->retryFailedRooms($account, $this->client, 1010));
		self::assertSame(['!other:example.org' => ['attempts' => 0, 'retryAt' => 0]], $account->getFailedRoomsArray(), 'The other room waits for the next sync');
	}

	public function testOneRoomIsRetriedWhenTheBudgetIsUsedUp(): void {
		$this->now = 1000;
		$account = $this->account();
		$account->setFailedRoomsArray(['!room:example.org' => ['attempts' => 0, 'retryAt' => 0]]);
		$this->client->expects(self::once())->method('sync')->willReturn(self::batch([]));

		self::assertSame(1, $this->service->retryFailedRooms($account, $this->client, 900)['rooms']);
	}

	public function testFailedRetryBacksOff(): void {
		$this->now = 1000;
		$this->existingRoom(null, ['@alice:example.org' => $this->member('@alice:example.org', 'join', '7')]);
		$account = $this->account();
		$account->setFailedRoomsArray(['!room:example.org' => ['attempts' => 1, 'retryAt' => 1000]]);
		$this->client->method('sync')->willReturn(self::batch(['timeline' => ['events' => []]]));
		$this->messageSyncService->method('apply')->willThrowException(new \RuntimeException('Database error'));

		self::assertSame(['rooms' => 0, 'messages' => 0, 'failed' => 1], $this->service->retryFailedRooms($account, $this->client, PHP_INT_MAX));
		self::assertSame(['!room:example.org' => ['attempts' => 2, 'retryAt' => 1240]], $account->getFailedRoomsArray());
		self::assertSame(RoomSyncService::FAILED_ROOM_MAX_RETRY_DELAY, RoomSyncService::getRetryDelay(100));
	}

	public static function dataUnavailableHomeserver(): array {
		return [
			'unreachable' => [new TransportException('Timeout')],
			'server error' => [new TransportException('Unexpected response from homeserver: HTTP 502', 502)],
			'rate limited' => [new RateLimitedException('Too many requests', 429, 'M_LIMIT_EXCEEDED')],
		];
	}

	#[DataProvider('dataUnavailableHomeserver')]
	public function testUnavailableHomeserverIsNoFailedAttempt(MatrixException $exception): void {
		$this->now = 1000;
		$account = $this->account();
		$account->setFailedRoomsArray([
			'!room:example.org' => ['attempts' => 1, 'retryAt' => 1000],
			'!other:example.org' => ['attempts' => 0, 'retryAt' => 1000],
		]);
		$this->client->expects(self::once())->method('sync')->willThrowException($exception);

		self::assertSame(['rooms' => 0, 'messages' => 0, 'failed' => 1], $this->service->retryFailedRooms($account, $this->client, PHP_INT_MAX));
		self::assertSame([
			'!room:example.org' => ['attempts' => 1, 'retryAt' => 1120],
			'!other:example.org' => ['attempts' => 0, 'retryAt' => 1000],
		], $account->getFailedRoomsArray(), 'The attempts stay, the other room waits for the next sync');
	}

	public function testRetrySkipsFailingEventsAfterSeveralAttempts(): void {
		$this->existingRoom(null, ['@alice:example.org' => $this->member('@alice:example.org', 'join', '7')]);
		$account = $this->account();
		$account->setFailedRoomsArray(['!room:example.org' => ['attempts' => RoomSyncService::FAILED_ROOM_SKIP_EVENTS_AFTER, 'retryAt' => 0]]);
		$this->client->method('sync')->willReturn(self::batch(['timeline' => ['events' => []]]));
		$this->messageSyncService->expects(self::once())
			->method('apply')
			->with($this->room, self::anything(), self::anything(), self::anything(), self::anything(), false, true)
			->willReturn(0);

		$this->service->retryFailedRooms($account, $this->client, PHP_INT_MAX);

		self::assertSame([], $account->getFailedRoomsArray());
	}

	public function testRetryDropsRoomTheAccountLeft(): void {
		$account = $this->account();
		$account->setFailedRoomsArray(['!room:example.org' => ['attempts' => 0, 'retryAt' => 0]]);
		$this->client->method('sync')->willReturn(self::batch([]));
		$this->roomService->expects(self::never())->method('deleteRoom');

		self::assertSame(['rooms' => 1, 'messages' => 0, 'failed' => 0], $this->service->retryFailedRooms($account, $this->client, PHP_INT_MAX));
		self::assertNull($account->getFailedRooms());
	}

	public function testRetryStopsOnRejectedToken(): void {
		$account = $this->account();
		$account->setFailedRoomsArray(['!room:example.org' => ['attempts' => 0, 'retryAt' => 0]]);
		$this->client->method('sync')->willThrowException(new UnknownTokenException('Token expired'));

		$this->expectException(UnknownTokenException::class);
		$this->service->retryFailedRooms($account, $this->client, PHP_INT_MAX);
	}

	public function testRoomAvatar(): void {
		$matrixRoom = $this->existingRoom(null, ['@alice:example.org' => $this->member('@alice:example.org', 'join', '7')]);
		$this->client->expects(self::once())
			->method('downloadThumbnail')
			->with('mxc://example.org/avatar', RoomSyncService::AVATAR_SIZE)
			->willReturn(new Psr7Response(200, ['Content-Type' => 'image/png'], 'png'));
		$this->avatarService->expects(self::once())->method('setAvatarFromData')->with($this->room, 'png');

		$this->service->process($this->account(), $this->client, self::batch([
			'state_after' => ['events' => [['type' => 'm.room.avatar', 'state_key' => '', 'sender' => '@bob:example.org', 'content' => ['url' => 'mxc://example.org/avatar']]]],
		]), false);

		self::assertSame('mxc://example.org/avatar', $matrixRoom->getAvatarUrl());
	}

	public function testDirectChatShowsAvatarOfOtherMember(): void {
		$this->existingRoom(null, [
			'@alice:example.org' => $this->member('@alice:example.org', 'join', '7'),
			'@bob:example.org' => MatrixMember::fromRow(['id' => '2', 'matrix_room_id' => '100', 'mxid' => '@bob:example.org', 'membership' => 'join', 'avatar_url' => 'mxc://example.org/bob']),
		]);
		$this->client->expects(self::once())
			->method('downloadThumbnail')
			->with('mxc://example.org/bob')
			->willReturn(new Psr7Response(200, [], 'png'));
		$this->avatarService->expects(self::once())->method('setAvatarFromData');

		$this->service->process($this->account(), $this->client, self::batch(['state_after' => ['events' => []]]), false);
	}

	public function testUnchangedAvatarIsNotDownloaded(): void {
		$this->existingRoom('mxc://example.org/avatar', ['@alice:example.org' => $this->member('@alice:example.org', 'join', '7')]);
		$this->client->expects(self::never())->method('downloadThumbnail');
		$this->avatarService->expects(self::never())->method('setAvatarFromData');
		$this->avatarService->expects(self::never())->method('deleteAvatar');

		$this->service->process($this->account(), $this->client, self::batch(['state_after' => ['events' => []]]), false);
	}

	public function testRemovedAvatar(): void {
		$matrixRoom = $this->existingRoom('mxc://example.org/avatar', ['@alice:example.org' => $this->member('@alice:example.org', 'join', '7')]);
		$this->avatarService->expects(self::once())->method('deleteAvatar')->with($this->room);

		$this->service->process($this->account(), $this->client, self::batch([
			'state_after' => ['events' => [['type' => 'm.room.avatar', 'state_key' => '', 'sender' => '@bob:example.org', 'content' => []]]],
		]), false);

		self::assertNull($matrixRoom->getAvatarUrl());
	}

	public function testBrokenAvatarIsRetried(): void {
		$matrixRoom = $this->existingRoom(null, ['@alice:example.org' => $this->member('@alice:example.org', 'join', '7')]);
		$this->client->method('downloadThumbnail')->willReturn(new Psr7Response(200, [], 'not an image'));
		$this->avatarService->method('setAvatarFromData')->willThrowException(new \InvalidArgumentException('Invalid image'));

		$stats = $this->service->process($this->account(), $this->client, self::batch([
			'state_after' => ['events' => [['type' => 'm.room.avatar', 'state_key' => '', 'sender' => '@bob:example.org', 'content' => ['url' => 'mxc://example.org/avatar']]]],
		]), false);

		self::assertSame(1, $stats['rooms'], 'The room is synced without the avatar');
		self::assertNull($matrixRoom->getAvatarUrl());
	}

	public function testSpaceIsSkipped(): void {
		$this->roomMapper->method('getByMatrixRoomId')->willThrowException(new DoesNotExistException(''));
		$this->roomMapper->expects(self::once())
			->method('insert')
			->with(self::callback(static fn (MatrixRoom $matrixRoom): bool => $matrixRoom->getRoomType() === 'm.space' && $matrixRoom->getMatrixRoomId() === '!room:example.org'))
			->willReturnArgument(0);
		$this->memberMapper->expects(self::never())->method('insert');
		$this->roomService->expects(self::never())->method('createConversation');

		$stats = $this->service->process($this->account(), $this->client, self::batch([
			'state_after' => ['events' => [
				['type' => 'm.room.create', 'state_key' => '', 'sender' => '@bob:example.org', 'content' => ['type' => 'm.space']],
				self::memberEvent('@alice:example.org', 'join', 'Alice'),
			]],
		]), false);

		self::assertSame(['rooms' => 1, 'messages' => 0, 'failed' => 0], $stats);
	}

	public function testKnownSpaceStaysSkippedWithoutCreateEvent(): void {
		$this->roomMapper->method('getByMatrixRoomId')->willReturn(MatrixRoom::fromRow(['id' => '100', 'account_id' => '7', 'room_id' => 0, 'matrix_room_id' => '!room:example.org', 'room_type' => 'm.space']));
		$this->memberMapper->method('getForRoom')->willReturn([]);
		$this->roomMapper->expects(self::never())->method('insert');
		$this->roomMapper->expects(self::never())->method('update');
		$this->roomService->expects(self::never())->method('createConversation');

		$this->service->process($this->account(), $this->client, self::batch([
			'state_after' => ['events' => [self::memberEvent('@bob:example.org', 'join', 'Bob')]],
			'timeline' => ['events' => [['type' => 'm.room.message', 'event_id' => '$1', 'sender' => '@bob:example.org', 'content' => ['msgtype' => 'm.text', 'body' => 'Hi']]]],
		]), false);
	}

	public function testOtherRoomTypesAreSkipped(): void {
		$this->roomMapper->method('getByMatrixRoomId')->willThrowException(new DoesNotExistException(''));
		$this->roomMapper->expects(self::once())
			->method('insert')
			->with(self::callback(static fn (MatrixRoom $matrixRoom): bool => $matrixRoom->getRoomType() === 'm.policy'))
			->willReturnArgument(0);
		$this->roomService->expects(self::never())->method('createConversation');

		$this->service->process($this->account(), $this->client, self::batch([
			'state_after' => ['events' => [
				['type' => 'm.room.create', 'state_key' => '', 'sender' => '@bob:example.org', 'content' => ['type' => 'm.policy']],
			]],
		]), false);
	}

	public function testInviteToSpaceIsDroppedOnJoin(): void {
		$this->roomMapper->method('getByMatrixRoomId')->willReturn(MatrixRoom::fromRow(['id' => '100', 'account_id' => '7', 'room_id' => 0, 'matrix_room_id' => '!room:example.org']));
		$this->memberMapper->method('getForRoom')->willReturn(['@alice:example.org' => $this->member('@alice:example.org', 'invite', '7')]);
		$this->notificationManager->expects(self::once())->method('markProcessed');
		$this->memberMapper->expects(self::once())->method('deleteForRoom')->with('100');
		$this->roomMapper->expects(self::once())
			->method('update')
			->with(self::callback(static fn (MatrixRoom $matrixRoom): bool => $matrixRoom->getRoomType() === 'm.space'));
		$this->roomService->expects(self::never())->method('createConversation');

		$this->service->process($this->account(), $this->client, self::batch([
			'state_after' => ['events' => [
				['type' => 'm.room.create', 'state_key' => '', 'sender' => '@bob:example.org', 'content' => ['type' => 'm.space']],
				self::memberEvent('@alice:example.org', 'join', 'Alice'),
			]],
		]), false);
	}

	public function testInviteToSpaceIsIgnored(): void {
		$this->roomMapper->expects(self::never())->method('insert');
		$this->notificationManager->expects(self::never())->method('notify');

		$this->service->process($this->account(), $this->client, SyncBatch::fromArray([
			'next_batch' => 'next',
			'rooms' => ['invite' => ['!space:example.org' => ['invite_state' => ['events' => [
				['type' => 'm.room.create', 'state_key' => '', 'sender' => '@bob:example.org', 'content' => ['type' => 'm.space']],
				self::memberEvent('@alice:example.org', 'invite'),
			]]]]],
		]), false);
	}

	public function testRoomSummaryIsKeptWhenLeftOut(): void {
		$matrixRoom = MatrixRoom::fromRow([
			'id' => '100', 'account_id' => '7', 'room_id' => 23, 'matrix_room_id' => '!room:example.org',
			'heroes' => '["@bob:example.org","@carol:example.org"]', 'joined_member_count' => 5, 'invited_member_count' => 0,
		]);
		$this->roomMapper->method('getByMatrixRoomId')->willReturn($matrixRoom);
		$this->manager->method('getRoomById')->with(23)->willReturn($this->room);
		$this->memberMapper->method('getForRoom')->willReturn([
			'@alice:example.org' => $this->member('@alice:example.org', 'join', '7'),
			'@bob:example.org' => $this->member('@bob:example.org', 'join', null, 'Bob'),
			'@carol:example.org' => $this->member('@carol:example.org', 'join', null, 'Carol'),
		]);
		$this->participantService->method('getParticipantsForRoom')->willReturn([]);
		$this->roomService->expects(self::once())->method('setName')->with($this->room, 'Bob, Carol and 2 others');

		$this->service->process($this->account(), $this->client, self::batch(['timeline' => ['events' => []]]), false);

		self::assertSame(['@bob:example.org', '@carol:example.org'], $matrixRoom->getHeroesArray());
		self::assertSame(5, $matrixRoom->getJoinedMemberCount());
	}

	public function testRoomSummaryIsUpdated(): void {
		$matrixRoom = $this->existingRoom(null, ['@alice:example.org' => $this->member('@alice:example.org', 'join', '7')]);

		$this->service->process($this->account(), $this->client, self::batch([
			'summary' => ['m.heroes' => ['@dave:example.org'], 'm.joined_member_count' => 2, 'm.invited_member_count' => 1],
		]), false);

		self::assertSame(['@dave:example.org'], $matrixRoom->getHeroesArray());
		self::assertSame(2, $matrixRoom->getJoinedMemberCount());
		self::assertSame(1, $matrixRoom->getInvitedMemberCount());
	}

	public function testFailingRoomIsCounted(): void {
		$this->roomMapper->method('getByMatrixRoomId')->willThrowException(new \RuntimeException('Database is gone'));

		$stats = $this->service->process($this->account(), $this->client, self::batch([
			'state_after' => ['events' => [self::memberEvent('@alice:example.org', 'join')]],
		]), false);

		self::assertSame(['rooms' => 0, 'messages' => 0, 'failed' => 1], $stats);
	}

	public function testLeaveDeletesConversation(): void {
		$matrixRoom = $this->matrixRoom();
		$this->roomMapper->method('getByMatrixRoomId')->with('7', '!room:example.org')->willReturn($matrixRoom);
		$this->manager->method('getRoomById')->with(23)->willReturn($this->room);
		$this->notification->expects(self::once())->method('setObject')->with('matrix_invite', '100')->willReturnSelf();
		$this->notificationManager->expects(self::once())->method('markProcessed')->with($this->notification);
		$this->memberMapper->expects(self::once())->method('deleteForRoom')->with('100');
		$this->eventMapMapper->expects(self::once())->method('deleteForRoom')->with('100');
		$this->roomMapper->expects(self::once())->method('delete')->with($matrixRoom);
		$this->roomService->expects(self::once())->method('deleteRoom')->with($this->room);

		$this->service->process($this->account(), $this->client, self::batch([], ['!room:example.org']), false);
	}

	public function testRemoveAccountDeletesConversationsAndInvites(): void {
		$joined = $this->matrixRoom();
		$invited = MatrixRoom::fromRow(['id' => '101', 'account_id' => '7', 'room_id' => 0, 'matrix_room_id' => '!invite:example.org']);
		$this->roomMapper->method('getForAccount')->with('7')->willReturn([$joined, $invited]);
		$this->manager->method('getRoomById')->with(23)->willReturn($this->room);
		$this->notificationManager->expects(self::exactly(2))->method('markProcessed');
		$this->memberMapper->expects(self::exactly(2))->method('deleteForRoom');
		$this->eventMapMapper->expects(self::exactly(2))->method('deleteForRoom');
		$this->historyEventMapper->expects(self::exactly(2))->method('deleteForRoom');
		$this->roomMapper->expects(self::exactly(2))->method('delete');
		$this->roomService->expects(self::once())->method('deleteRoom')->with($this->room);

		$this->service->removeAccount($this->account());
	}

	public function testForgetMirrorSyncsTheRoomAgainOnItsOwn(): void {
		$account = $this->account();
		$account->setFailedRoomsArray(['!other:example.org' => ['attempts' => 2, 'retryAt' => 100]]);
		$matrixRoom = $this->matrixRoom();
		$this->memberMapper->expects(self::once())->method('deleteForRoom')->with('100');
		$this->eventMapMapper->expects(self::once())->method('deleteForRoom')->with('100');
		$this->historyEventMapper->expects(self::once())->method('deleteForRoom')->with('100');
		$this->jobList->expects(self::once())->method('remove')->with(MatrixRoomHistoryImport::class, ['matrixRoom' => '100']);
		$this->roomMapper->expects(self::once())->method('delete')->with($matrixRoom);
		// The conversation is deleted already
		$this->roomService->expects(self::never())->method('deleteRoom');

		$this->service->forgetMirror($account, $matrixRoom);

		self::assertSame([
			'!other:example.org' => ['attempts' => 2, 'retryAt' => 100],
			'!room:example.org' => ['attempts' => 0, 'retryAt' => 0],
		], $account->getFailedRoomsArray());
	}

	private static function messageEvent(string $eventId): array {
		return ['event_id' => $eventId, 'type' => 'm.room.message', 'sender' => '@bob:example.org', 'content' => ['msgtype' => 'm.text', 'body' => $eventId]];
	}

	private static function creation(): Event {
		return new Event('$0', 'm.room.create', '@bob:example.org', [], '');
	}

	private static function message(string $eventId): Event {
		return Event::fromArray(['event_id' => $eventId, 'type' => 'm.room.message', 'sender' => '@bob:example.org', 'content' => ['msgtype' => 'm.text', 'body' => $eventId]]);
	}

	/**
	 * @param list<Event> $timeline
	 * @return list<string>
	 */
	private static function eventIds(array $timeline): array {
		return array_map(static fn (Event $event): string => $event->eventId, $timeline);
	}

	private function loadingRoom(int $state = MatrixRoom::HISTORY_IMPORT, ?string $token = null, int $attempts = 0, ?string $resumeToken = null): MatrixRoom {
		return MatrixRoom::fromRow([
			'id' => '100',
			'account_id' => '7',
			'room_id' => 23,
			'matrix_room_id' => '!room:example.org',
			'history_state' => $state,
			'history_token' => $token,
			'history_attempts' => $attempts,
			'history_resume_token' => $resumeToken,
		]);
	}

	/**
	 * @return list<string> Ids of the events found by the search of the history, newest first
	 */
	private function historyEventIds(): array {
		return array_map(static fn (HistoryEvent $historyEvent): string => Event::fromArray(json_decode($historyEvent->getEvent(), true, 512, JSON_THROW_ON_ERROR))->eventId, $this->historyEvents);
	}

	public function testTimelineIsNotMirroredWhileTheHistoryIsLoaded(): void {
		$this->roomMapper->method('getByMatrixRoomId')->willReturn($this->loadingRoom());
		$this->manager->method('getRoomById')->with(23)->willReturn($this->room);
		$this->memberMapper->method('getForRoom')->willReturn(['@alice:example.org' => $this->member('@alice:example.org', 'join', '7')]);
		$this->participantService->method('getParticipantsForRoom')->willReturn([]);
		$this->roomService->expects(self::once())->method('setReadOnly')->with($this->room, Room::READ_ONLY);
		$this->messageSyncService->expects(self::never())->method('apply');
		$this->client->expects(self::never())->method('getMessages');

		$this->service->process($this->account(), $this->client, self::batch([
			'timeline' => ['events' => [self::messageEvent('$4')], 'limited' => true, 'prev_batch' => 't3'],
		]), false);
	}

	/**
	 * @return array<string, array<string, mixed>> Content of the events the search found in the room, by event id
	 */
	private function historyContents(string $matrixRoomId): array {
		$contents = [];
		foreach ($this->historyEvents as $historyEvent) {
			if ($historyEvent->getMatrixRoomId() !== $matrixRoomId) {
				continue;
			}
			$contents[$historyEvent->getEventId()] = Event::fromArray(json_decode($historyEvent->getEvent(), true, 512, JSON_THROW_ON_ERROR))->content;
		}
		return $contents;
	}

	public function testRedactionsPruneTheFoundHistory(): void {
		$matrixRoom = $this->loadingRoom(MatrixRoom::HISTORY_SEEK, 'b3');
		$matrixRoom->setPowerLevels(json_encode(['users' => ['@mod:example.org' => 50]], JSON_THROW_ON_ERROR));
		$encrypted = Event::fromArray(['event_id' => '$secret', 'type' => 'm.room.encrypted', 'sender' => '@bob:example.org', 'content' => ['algorithm' => 'm.megolm.v1.aes-sha2', 'ciphertext' => 'abc', 'session_id' => 's']]);
		$carol = Event::fromArray(['event_id' => '$carol', 'type' => 'm.room.message', 'sender' => '@carol:example.org', 'content' => ['body' => 'Carol']]);
		$name = new Event('$name', 'm.room.name', '@bob:example.org', ['name' => 'Room'], '', prevContent: ['name' => 'Old']);
		$create = new Event('$create', 'm.room.create', '@bob:example.org', ['room_version' => '11'], '');
		$this->historyEventMapper->add('100', [self::message('$own'), $encrypted, $carol, self::message('$moderated'), $name, $create, self::message('$kept')]);
		$this->historyEventMapper->add('101', [self::message('$own')]);
		$this->roomMapper->method('getByMatrixRoomId')->willReturn($matrixRoom);
		$this->manager->method('getRoomById')->with(23)->willReturn($this->room);
		$this->memberMapper->method('getForRoom')->willReturn(['@alice:example.org' => $this->member('@alice:example.org', 'join', '7')]);
		$this->participantService->method('getParticipantsForRoom')->willReturn([]);
		$this->messageSyncService->expects(self::never())->method('apply');

		$redaction = static fn (string $eventId, string $sender, string $redacts): array => ['event_id' => $eventId, 'type' => 'm.room.redaction', 'sender' => $sender, 'content' => ['redacts' => $redacts]];
		$this->service->process($this->account(), $this->client, self::batch([
			'timeline' => ['events' => [
				$redaction('$r1', '@bob:example.org', '$own'),
				$redaction('$r2', '@bob:example.org', '$secret'),
				// Bob may only redact his own events
				$redaction('$r3', '@bob:example.org', '$carol'),
				$redaction('$r4', '@mod:example.org', '$moderated'),
				$redaction('$r5', '@bob:example.org', '$name'),
				$redaction('$r6', '@bob:example.org', '$create'),
			]],
		]), false);

		self::assertSame([
			'$own' => [],
			// Like a redacted event from the homeserver, it gets no placeholder and is never decrypted
			'$secret' => [],
			'$carol' => ['body' => 'Carol'],
			'$moderated' => [],
			'$name' => [],
			'$create' => ['room_version' => '11'],
			'$kept' => ['msgtype' => 'm.text', 'body' => '$kept'],
		], $this->historyContents('100'));
		self::assertSame(['$own' => ['msgtype' => 'm.text', 'body' => '$own']], $this->historyContents('101'), 'Events of other rooms are kept');
		$pruned = array_values(array_filter($this->historyEvents, static fn (HistoryEvent $historyEvent): bool => $historyEvent->getEventId() === '$name'))[0];
		$pruned = Event::fromArray(json_decode($pruned->getEvent(), true, 512, JSON_THROW_ON_ERROR));
		self::assertTrue($pruned->redacted);
		self::assertNull($pruned->prevContent);
		self::assertSame('', $pruned->stateKey);
	}

	public function testHistoryIsLoadedOldestFirst(): void {
		$matrixRoom = $this->loadingRoom();
		$this->roomMapper->method('getLoadingHistory')->with('7', RoomSyncService::IMPORT_STATES, 0, RoomSyncService::HISTORY_ROOMS_PER_RUN)->willReturn([$matrixRoom]);
		$this->manager->method('getRoomById')->with(23)->willReturn($this->room);
		$this->room->method('getLastMessageId')->willReturn(42);
		$this->client->expects(self::exactly(2))
			->method('getMessages')
			->willReturnMap([
				['!room:example.org', null, RoomSyncService::HISTORY_PAGE_SIZE, true, ['events' => [self::message('$1'), self::message('$2')], 'end' => 't2']],
				['!room:example.org', 't2', RoomSyncService::HISTORY_PAGE_SIZE, true, ['events' => [], 'end' => null]],
			]);
		$pages = [];
		$this->messageSyncService->expects(self::exactly(2))
			->method('apply')
			->willReturnCallback(static function (Room $room, MatrixRoom $matrixRoom, array $timeline, array $members, array $accounts, bool $silent, bool $skipFailingEvents) use (&$pages): int {
				self::assertTrue($silent, 'History does not notify');
				self::assertFalse($skipFailingEvents);
				$pages[] = self::eventIds($timeline);
				return count($timeline);
			});
		$alice = $this->participant(Attendee::ACTOR_USERS, 'alice');
		$this->participantService->method('getParticipantByActor')->with($this->room, Attendee::ACTOR_USERS, 'alice')->willReturn($alice);
		$this->participantService->expects(self::atLeastOnce())->method('updateLastReadMessage')->with($alice, 42);
		$this->roomService->expects(self::never())->method('setReadOnly');

		$stats = $this->service->loadHistory($this->account(), $this->client, 10, RoomSyncService::IMPORT_STATES);

		self::assertSame(['rooms' => 1, 'messages' => 2, 'failed' => 0], $stats);
		self::assertSame([['$1', '$2'], []], $pages);
		self::assertSame(MatrixRoom::HISTORY_GAP, $matrixRoom->getHistoryState(), 'The sync loads the events since the last page');
		self::assertSame('t2', $matrixRoom->getHistoryToken());
	}

	public function testEmptyPageDoesNotEndTheHistory(): void {
		$matrixRoom = $this->loadingRoom();
		$this->roomMapper->method('getLoadingHistory')->willReturn([$matrixRoom]);
		$this->manager->method('getRoomById')->with(23)->willReturn($this->room);
		$this->client->expects(self::exactly(3))
			->method('getMessages')
			->willReturnMap([
				['!room:example.org', null, RoomSyncService::HISTORY_PAGE_SIZE, true, ['events' => [self::message('$1')], 'end' => 't1']],
				// Events the user may not see are left out
				['!room:example.org', 't1', RoomSyncService::HISTORY_PAGE_SIZE, true, ['events' => [], 'end' => 't2']],
				['!room:example.org', 't2', RoomSyncService::HISTORY_PAGE_SIZE, true, ['events' => [self::message('$3')], 'end' => null]],
			]);
		$pages = [];
		$this->messageSyncService->method('apply')
			->willReturnCallback(static function (Room $room, MatrixRoom $matrixRoom, array $timeline) use (&$pages): int {
				$pages[] = self::eventIds($timeline);
				return count($timeline);
			});

		$this->service->loadHistory($this->account(), $this->client, 10, RoomSyncService::IMPORT_STATES);

		self::assertSame([['$1'], [], ['$3']], $pages);
		self::assertSame(MatrixRoom::HISTORY_GAP, $matrixRoom->getHistoryState(), 'The sync loads the events since the last page');
	}

	public function testHistoryEndsWhenTheHomeserverDoesNotMoveOn(): void {
		$matrixRoom = $this->loadingRoom();
		$this->roomMapper->method('getLoadingHistory')->willReturn([$matrixRoom]);
		$this->manager->method('getRoomById')->with(23)->willReturn($this->room);
		$this->client->expects(self::exactly(2))
			->method('getMessages')
			->willReturnMap([
				['!room:example.org', null, RoomSyncService::HISTORY_PAGE_SIZE, true, ['events' => [self::message('$1')], 'end' => 't1']],
				['!room:example.org', 't1', RoomSyncService::HISTORY_PAGE_SIZE, true, ['events' => [], 'end' => 't1']],
			]);
		$this->messageSyncService->method('apply')->willReturn(0);

		$this->service->loadHistory($this->account(), $this->client, 10, RoomSyncService::IMPORT_STATES);

		self::assertSame(MatrixRoom::HISTORY_GAP, $matrixRoom->getHistoryState(), 'The sync loads the events since the last page');
		self::assertSame('t1', $matrixRoom->getHistoryToken());
	}

	public function testHistoryStartIsSearchedBackwardsBeforeItIsLoaded(): void {
		$matrixRoom = $this->loadingRoom(MatrixRoom::HISTORY_SEEK);
		$this->roomMapper->method('getLoadingHistory')->willReturn([$matrixRoom]);
		$this->manager->method('getRoomById')->with(23)->willReturn($this->room);
		$this->client->expects(self::exactly(4))
			->method('getMessages')
			->willReturnMap([
				// Backwards from the newest event, so the homeserver fetches the older events from other servers
				['!room:example.org', null, RoomSyncService::HISTORY_PAGE_SIZE, false, ['events' => [self::message('$3'), self::message('$2')], 'start' => 's3', 'end' => 'b2']],
				['!room:example.org', 'b2', RoomSyncService::HISTORY_PAGE_SIZE, false, ['events' => [self::message('$1'), self::creation()], 'start' => 'b2', 'end' => 'b0']],
				// Forwards from where the search started, only the events that arrived meanwhile are loaded again
				['!room:example.org', 's3', RoomSyncService::HISTORY_PAGE_SIZE, true, ['events' => [self::message('$4')], 'start' => 's3', 'end' => 'f4']],
				['!room:example.org', 'f4', RoomSyncService::HISTORY_PAGE_SIZE, true, ['events' => [], 'start' => 'f4', 'end' => null]],
			]);
		$this->client->expects(self::never())->method('getHistoryVisibility');
		$pages = [];
		$this->messageSyncService->method('apply')
			->willReturnCallback(static function (Room $room, MatrixRoom $matrixRoom, array $timeline, array $members, array $accounts, bool $silent) use (&$pages): int {
				self::assertTrue($silent);
				$pages[] = self::eventIds($timeline);
				return count($timeline);
			});

		$stats = $this->service->loadHistory($this->account(), $this->client, 10, RoomSyncService::IMPORT_STATES);

		self::assertSame(['rooms' => 1, 'messages' => 5, 'failed' => 0], $stats);
		// The found events are mirrored oldest first, before the newer events
		self::assertSame([['$0', '$1', '$2', '$3'], ['$4'], []], $pages);
		self::assertSame([], $this->historyEvents, 'Mirrored events are not kept');
		self::assertSame(MatrixRoom::HISTORY_GAP, $matrixRoom->getHistoryState(), 'The sync loads the events since the last page');
		self::assertNull($matrixRoom->getHistoryResumeToken());
	}

	public function testHistoryEndingBeforeTheCreationIsSearchedAgainLater(): void {
		$this->now = 1000;
		$matrixRoom = $this->loadingRoom(MatrixRoom::HISTORY_SEEK, 'b3', 1);
		$this->roomMapper->method('getLoadingHistory')->willReturn([$matrixRoom]);
		$this->manager->method('getRoomById')->with(23)->willReturn($this->room);
		// Homeservers also return no end when they could not fetch older events from other servers
		$this->client->expects(self::once())
			->method('getMessages')
			->with('!room:example.org', 'b3', RoomSyncService::HISTORY_PAGE_SIZE)
			->willReturn(['events' => [], 'end' => null]);
		$this->client->method('getHistoryVisibility')->with('!room:example.org')->willReturn('shared');
		$this->messageSyncService->expects(self::never())->method('apply');
		$this->roomService->expects(self::never())->method('setReadOnly');

		$this->service->loadHistory($this->account(), $this->client, 1010, RoomSyncService::IMPORT_STATES);

		self::assertSame([], $this->historyEvents, 'The same page is loaded again later');
		self::assertSame(MatrixRoom::HISTORY_SEEK, $matrixRoom->getHistoryState());
		self::assertSame('b3', $matrixRoom->getHistoryToken());
		self::assertSame(2, $matrixRoom->getHistoryAttempts());
		self::assertSame(1000 + RoomSyncService::HISTORY_RETRY_DELAY, $matrixRoom->getHistoryRetryAt());
	}

	public function testHistoryStartsWithoutTheCreationAfterTheLastRetry(): void {
		$matrixRoom = $this->loadingRoom(MatrixRoom::HISTORY_SEEK, 'b3', RoomSyncService::HISTORY_RETRIES, 's9');
		$this->roomMapper->method('getLoadingHistory')->willReturn([$matrixRoom]);
		$this->manager->method('getRoomById')->with(23)->willReturn($this->room);
		$this->client->expects(self::exactly(2))
			->method('getMessages')
			->willReturnMap([
				['!room:example.org', 'b3', RoomSyncService::HISTORY_PAGE_SIZE, false, ['events' => [self::message('$2'), self::message('$1')], 'start' => 'b3', 'end' => null]],
				['!room:example.org', 's9', RoomSyncService::HISTORY_PAGE_SIZE, true, ['events' => [self::message('$3')], 'start' => 's9', 'end' => null]],
			]);
		$this->client->expects(self::never())->method('getHistoryVisibility');
		// Failed assertions in the callback would otherwise only be logged
		$this->logger->expects(self::never())->method('error');
		$pages = [];
		$this->messageSyncService->method('apply')
			->willReturnCallback(static function (Room $room, MatrixRoom $matrixRoom, array $timeline, array $members, array $accounts, bool $silent, bool $skipFailingEvents) use (&$pages): int {
				// Waiting for the homeserver is no failure of the events
				self::assertFalse($skipFailingEvents);
				$pages[] = self::eventIds($timeline);
				return count($timeline);
			});

		$this->service->loadHistory($this->account(), $this->client, 10, RoomSyncService::IMPORT_STATES);

		self::assertSame([['$1', '$2'], ['$3']], $pages);
		self::assertSame(MatrixRoom::HISTORY_GAP, $matrixRoom->getHistoryState(), 'The sync loads the events since the last page');
	}

	public static function dataHistoryVisibleSinceJoining(): array {
		return [['joined'], ['invited']];
	}

	#[DataProvider('dataHistoryVisibleSinceJoining')]
	public function testHistoryVisibleSinceJoiningStartsWithoutTheCreation(string $visibility): void {
		$matrixRoom = $this->loadingRoom(MatrixRoom::HISTORY_SEEK, 'b3', 0, 's9');
		$this->roomMapper->method('getLoadingHistory')->willReturn([$matrixRoom]);
		$this->manager->method('getRoomById')->with(23)->willReturn($this->room);
		$this->client->expects(self::exactly(2))
			->method('getMessages')
			->willReturnMap([
				['!room:example.org', 'b3', RoomSyncService::HISTORY_PAGE_SIZE, false, ['events' => [], 'start' => 'b3', 'end' => null]],
				['!room:example.org', 's9', RoomSyncService::HISTORY_PAGE_SIZE, true, ['events' => [self::message('$4')], 'start' => 's9', 'end' => null]],
			]);
		$this->client->method('getHistoryVisibility')->with('!room:example.org')->willReturn($visibility);
		$pages = [];
		$this->messageSyncService->method('apply')
			->willReturnCallback(static function (Room $room, MatrixRoom $matrixRoom, array $timeline) use (&$pages): int {
				$pages[] = self::eventIds($timeline);
				return count($timeline);
			});

		$this->service->loadHistory($this->account(), $this->client, 10, RoomSyncService::IMPORT_STATES);

		self::assertSame([['$4']], $pages);
		self::assertSame(MatrixRoom::HISTORY_GAP, $matrixRoom->getHistoryState(), 'The sync loads the events since the last page');
	}

	public function testHistoryStartSearchContinuesInTheNextRun(): void {
		$matrixRoom = $this->loadingRoom(MatrixRoom::HISTORY_SEEK, 'b9', 2);
		$this->roomMapper->method('getLoadingHistory')->willReturn([$matrixRoom]);
		$this->manager->method('getRoomById')->willReturn($this->room);
		$this->client->expects(self::once())
			->method('getMessages')
			->with('!room:example.org', 'b9', RoomSyncService::HISTORY_PAGE_SIZE)
			->willReturnCallback(function (): array {
				$this->now = 10;
				return ['events' => [self::message('$8')], 'start' => 'b9', 'end' => 'b8'];
			});
		$this->messageSyncService->expects(self::never())->method('apply');

		$this->service->loadHistory($this->account(), $this->client, 10, RoomSyncService::IMPORT_STATES);

		self::assertSame(['$8'], $this->historyEventIds(), 'Found events are stored until the start is found');
		self::assertSame(MatrixRoom::HISTORY_SEEK, $matrixRoom->getHistoryState());
		self::assertSame('b8', $matrixRoom->getHistoryToken());
		self::assertSame(0, $matrixRoom->getHistoryAttempts());
	}

	public function testFoundHistoryIsMirroredWithoutTheHomeserver(): void {
		$matrixRoom = $this->loadingRoom(MatrixRoom::HISTORY_IMPORT, 's9', 2);
		$this->historyEventMapper->add('100', [self::message('$2'), self::message('$1')]);
		$this->historyEventMapper->add('101', [self::message('$other')]);
		$this->roomMapper->method('getLoadingHistory')->willReturn([$matrixRoom]);
		$this->manager->method('getRoomById')->willReturn($this->room);
		$this->client->expects(self::never())->method('getMessages');
		$participant = $this->createMock(Participant::class);
		$participant->method('getAttendee')->willReturn(Attendee::fromRow(['last_read_message' => 0]));
		$this->participantService->method('getParticipantByActor')->with($this->room, Attendee::ACTOR_USERS, 'alice')->willReturn($participant);
		$this->room->method('getLastMessageId')->willReturn(42);
		$this->participantService->expects(self::once())->method('updateLastReadMessage')->with($participant, 42);
		$pages = [];
		$this->messageSyncService->method('apply')
			->willReturnCallback(function (Room $room, MatrixRoom $matrixRoom, array $timeline, array $members, array $accounts, bool $silent) use (&$pages): int {
				self::assertTrue($silent);
				$pages[] = self::eventIds($timeline);
				$this->now = 10;
				return count($timeline);
			});

		$stats = $this->service->loadHistory($this->account(), $this->client, 10, RoomSyncService::IMPORT_STATES);

		self::assertSame(['rooms' => 1, 'messages' => 2, 'failed' => 0], $stats);
		self::assertSame([['$1', '$2']], $pages);
		self::assertSame(['$other'], $this->historyEventIds(), 'Events of other rooms are kept');
		self::assertSame(MatrixRoom::HISTORY_IMPORT, $matrixRoom->getHistoryState());
		self::assertSame('s9', $matrixRoom->getHistoryToken(), 'The import continues from where the search started');
		self::assertSame(0, $matrixRoom->getHistoryAttempts());
	}

	public function testHistoryContinuesInTheNextRun(): void {
		$matrixRoom = $this->loadingRoom(MatrixRoom::HISTORY_IMPORT, 't1');
		$this->roomMapper->method('getLoadingHistory')->willReturn([$matrixRoom]);
		$this->manager->method('getRoomById')->willReturn($this->room);
		$this->client->expects(self::once())
			->method('getMessages')
			->with('!room:example.org', 't1', RoomSyncService::HISTORY_PAGE_SIZE, true)
			->willReturnCallback(function (): array {
				$this->now = 10;
				return ['events' => [self::message('$1')], 'end' => 't2'];
			});
		$this->roomService->expects(self::never())->method('setReadOnly');

		$this->service->loadHistory($this->account(), $this->client, 10, RoomSyncService::IMPORT_STATES);

		self::assertSame(MatrixRoom::HISTORY_IMPORT, $matrixRoom->getHistoryState());
		self::assertSame('t2', $matrixRoom->getHistoryToken());
	}

	public function testFailingEventsOfTheHistoryAreSkippedAfterRepeatedFailures(): void {
		$this->roomMapper->method('getLoadingHistory')->willReturn([$this->loadingRoom(MatrixRoom::HISTORY_IMPORT, 't1', RoomSyncService::FAILED_ROOM_SKIP_EVENTS_AFTER)]);
		$this->manager->method('getRoomById')->willReturn($this->room);
		$this->client->method('getMessages')->willReturn(['events' => [], 'end' => null]);
		$this->messageSyncService->expects(self::once())->method('apply')->with(self::anything(), self::anything(), [], self::anything(), self::anything(), true, true);

		$this->service->loadHistory($this->account(), $this->client, 10, RoomSyncService::IMPORT_STATES);
	}

	public function testFailedHistoryImportIsRetriedAfterAFixedDelay(): void {
		$this->now = 1000;
		$matrixRoom = $this->loadingRoom(MatrixRoom::HISTORY_IMPORT, 't1', 3);
		$this->roomMapper->method('getLoadingHistory')->willReturn([$matrixRoom]);
		$this->manager->method('getRoomById')->willReturn($this->room);
		$this->client->method('getMessages')->willThrowException(new MatrixException('Forbidden', 403, 'M_FORBIDDEN'));

		self::assertSame(['rooms' => 0, 'messages' => 0, 'failed' => 1], $this->service->loadHistory($this->account(), $this->client, 1010, RoomSyncService::IMPORT_STATES));
		self::assertSame(4, $matrixRoom->getHistoryAttempts());
		self::assertSame(1000 + RoomSyncService::HISTORY_RETRY_DELAY, $matrixRoom->getHistoryRetryAt());
		self::assertSame('t1', $matrixRoom->getHistoryToken(), 'Loading continues where it failed');
	}

	public static function dataHistoryOfUnavailableHomeserver(): array {
		$unreachable = new TransportException('Homeserver unreachable');
		$rateLimited = new RateLimitedException('Too many requests', 429, 'M_LIMIT_EXCEEDED');
		return [
			'import counts outages, so it stops at some point' => [MatrixRoom::HISTORY_IMPORT, $unreachable, 3, RoomSyncService::HISTORY_RETRY_DELAY],
			'import waits for rate limits' => [MatrixRoom::HISTORY_IMPORT, $rateLimited, 2, RoomSyncService::HISTORY_RETRY_DELAY],
			'gap is retried until the homeserver is back' => [MatrixRoom::HISTORY_GAP, $unreachable, 2, RoomSyncService::getRetryDelay(2)],
		];
	}

	#[DataProvider('dataHistoryOfUnavailableHomeserver')]
	public function testUnavailableHomeserverStopsLoadingHistory(int $state, MatrixException $exception, int $expectedAttempts, int $expectedDelay): void {
		$this->now = 1000;
		$first = $this->loadingRoom($state, 't1', 2);
		$this->roomMapper->method('getLoadingHistory')->willReturn([$first, $this->loadingRoom()]);
		$this->manager->method('getRoomById')->willReturn($this->room);
		$this->client->expects(self::once())->method('getMessages')->willThrowException($exception);

		$this->service->loadHistory($this->account(), $this->client, 1010, [$state]);

		self::assertSame($expectedAttempts, $first->getHistoryAttempts());
		self::assertSame(1000 + $expectedDelay, $first->getHistoryRetryAt());
	}

	public function testHasHistoryToLoad(): void {
		$this->roomMapper->expects(self::once())
			->method('getLoadingHistory')
			->with('7', RoomSyncService::GAP_STATES, 0, 1)
			->willReturn([$this->loadingRoom(MatrixRoom::HISTORY_GAP, 't1')]);

		self::assertTrue($this->service->hasHistoryToLoad($this->account(), RoomSyncService::GAP_STATES));
	}

	public function testHandedOverHistoryIsFinishedByTheSync(): void {
		$matrixRoom = $this->loadingRoom(MatrixRoom::HISTORY_GAP, 't2');
		$this->roomMapper->expects(self::once())
			->method('getLoadingHistory')
			->with('7', RoomSyncService::GAP_STATES, 0, RoomSyncService::HISTORY_ROOMS_PER_RUN)
			->willReturn([$matrixRoom]);
		$this->manager->method('getRoomById')->with(23)->willReturn($this->room);
		// The events of the last page of the import are loaded again, they are already mirrored
		$this->client->expects(self::once())
			->method('getMessages')
			->with('!room:example.org', 't2', RoomSyncService::HISTORY_PAGE_SIZE, true)
			->willReturn(['events' => [self::message('$2'), self::message('$3')], 'end' => null]);
		$this->messageSyncService->expects(self::once())
			->method('apply')
			->with($this->room, $matrixRoom, self::anything(), self::anything(), self::anything(), false, false)
			->willReturn(1);
		$this->roomService->expects(self::once())->method('setReadOnly')->with($this->room, Room::READ_WRITE);

		$this->service->loadHistory($this->account(), $this->client, 10, RoomSyncService::GAP_STATES);

		self::assertSame(MatrixRoom::HISTORY_COMPLETE, $matrixRoom->getHistoryState());
		self::assertNull($matrixRoom->getHistoryToken());
	}

	public function testHistoryWaitsWhileTheKeysOfTheAccountAreInUse(): void {
		$this->now = 1000;
		$matrixRoom = $this->loadingRoom(MatrixRoom::HISTORY_IMPORT, 't1', 1);
		$this->roomMapper->method('getLoadingHistory')->willReturn([$matrixRoom]);
		$this->manager->method('getRoomById')->willReturn($this->room);
		$this->client->method('getMessages')->willReturn(['events' => [self::message('$1')], 'end' => 't2']);
		$this->messageSyncService->method('apply')->willThrowException(new LockedException('talk/matrix/crypto/7'));

		self::assertSame(['rooms' => 0, 'messages' => 0, 'failed' => 0], $this->service->loadHistory($this->account(), $this->client, 1010, RoomSyncService::IMPORT_STATES));
		self::assertSame(1, $matrixRoom->getHistoryAttempts(), 'No failure of the room, so its events are not skipped');
		self::assertSame(1000 + RoomSyncService::FAILED_ROOM_RETRY_DELAY, $matrixRoom->getHistoryRetryAt());
		self::assertSame('t1', $matrixRoom->getHistoryToken());
	}

	public function testHistoryOfDeletedConversationIsDropped(): void {
		$matrixRoom = $this->loadingRoom(MatrixRoom::HISTORY_IMPORT, 't1');
		$this->roomMapper->method('getLoadingHistory')->willReturn([$matrixRoom]);
		$this->manager->method('getRoomById')->willThrowException(new RoomNotFoundException());
		$this->client->expects(self::never())->method('getMessages');

		$this->service->loadHistory($this->account(), $this->client, 10, RoomSyncService::IMPORT_STATES);

		self::assertSame(MatrixRoom::HISTORY_COMPLETE, $matrixRoom->getHistoryState());
	}

	private function syncingAccount(): Account {
		return Account::fromRow(['id' => '7', 'user_id' => 'alice', 'mxid' => '@alice:example.org', 'next_batch' => 's1']);
	}

	public function testNoGapWithoutLimitedTimeline(): void {
		$this->existingRoom(null, ['@alice:example.org' => $this->member('@alice:example.org', 'join', '7')]);
		$this->client->expects(self::never())->method('getMessages');
		$this->messageSyncService->expects(self::once())->method('apply')->with($this->room, self::anything(), self::callback(static fn (array $timeline): bool => self::eventIds($timeline) === ['$4']));

		$this->service->process($this->syncingAccount(), $this->client, self::batch(['timeline' => ['events' => [self::messageEvent('$4')], 'limited' => false, 'prev_batch' => 't']]), false);
	}

	public function testGapIsLoadedFromTheSyncPosition(): void {
		$matrixRoom = $this->existingRoom(null, ['@alice:example.org' => $this->member('@alice:example.org', 'join', '7')]);
		$this->client->expects(self::exactly(2))
			->method('getMessages')
			->willReturnMap([
				['!room:example.org', 's1', RoomSyncService::HISTORY_PAGE_SIZE, true, ['events' => [self::message('$2'), self::message('$3'), self::message('$4')], 'end' => 't4']],
				['!room:example.org', 't4', RoomSyncService::HISTORY_PAGE_SIZE, true, ['events' => [], 'end' => null]],
			]);
		$pages = [];
		$this->messageSyncService->expects(self::exactly(2))
			->method('apply')
			->willReturnCallback(static function (Room $room, MatrixRoom $matrixRoom, array $timeline, array $members, array $accounts, bool $silent) use (&$pages): int {
				self::assertFalse($silent, 'Messages of a gap are new');
				$pages[] = self::eventIds($timeline);
				return count($timeline);
			});
		$this->participantService->expects(self::never())->method('updateLastReadMessage');
		$this->roomService->method('setReadOnly')->willReturnCallback(static function (Room $room, int $state): bool {
			self::assertSame(Room::READ_WRITE, $state, 'A small gap does not lock the conversation');
			return false;
		});

		$stats = $this->service->process($this->syncingAccount(), $this->client, self::batch([
			'timeline' => ['events' => [self::messageEvent('$4')], 'limited' => true, 'prev_batch' => 't3'],
		]), false);

		self::assertSame(3, $stats['messages']);
		self::assertSame([['$2', '$3', '$4'], []], $pages, 'The timeline is reached by loading the gap');
		self::assertSame(MatrixRoom::HISTORY_COMPLETE, $matrixRoom->getHistoryState());
	}

	public function testLargeGapLocksTheConversationUntilItIsLoaded(): void {
		$matrixRoom = $this->existingRoom(null, ['@alice:example.org' => $this->member('@alice:example.org', 'join', '7')]);
		$this->client->expects(self::once())
			->method('getMessages')
			->willReturnCallback(function (): array {
				$this->now = RoomSyncService::GAP_LOAD_SECONDS;
				return ['events' => [self::message('$2')], 'end' => 't2'];
			});
		$readOnly = [];
		$this->roomService->method('setReadOnly')->willReturnCallback(static function (Room $room, int $state) use (&$readOnly): bool {
			$readOnly[] = $state;
			return true;
		});

		$this->service->process($this->syncingAccount(), $this->client, self::batch([
			'timeline' => ['events' => [self::messageEvent('$4')], 'limited' => true, 'prev_batch' => 't3'],
		]), false);

		self::assertSame(MatrixRoom::HISTORY_GAP, $matrixRoom->getHistoryState());
		self::assertSame('t2', $matrixRoom->getHistoryToken());
		self::assertSame(Room::READ_ONLY, end($readOnly));
	}

	public function testFailedGapIsLoadedLater(): void {
		$matrixRoom = $this->existingRoom(null, ['@alice:example.org' => $this->member('@alice:example.org', 'join', '7')]);
		$this->client->method('getMessages')->willThrowException(new MatrixException('Forbidden', 403, 'M_FORBIDDEN'));
		$this->messageSyncService->expects(self::never())->method('apply');

		$stats = $this->service->process($this->syncingAccount(), $this->client, self::batch([
			'timeline' => ['events' => [self::messageEvent('$4')], 'limited' => true, 'prev_batch' => 't3'],
		]), false);

		self::assertSame(['rooms' => 1, 'messages' => 0, 'failed' => 0], $stats);
		self::assertSame(MatrixRoom::HISTORY_GAP, $matrixRoom->getHistoryState());
		self::assertSame('s1', $matrixRoom->getHistoryToken());
	}

	public function testGapWithoutSyncPositionStartsAfterTheNewestMirroredEvent(): void {
		$this->existingRoom(null, ['@alice:example.org' => $this->member('@alice:example.org', 'join', '7')]);
		$this->eventMapMapper->method('findNewest')->with('100')->willReturn(EventMap::fromRow(['id' => '1', 'event_id' => '$1']));
		$this->client->expects(self::once())->method('getTokenAfter')->with('!room:example.org', '$1')->willReturn('c1');
		$this->client->expects(self::once())
			->method('getMessages')
			->with('!room:example.org', 'c1', RoomSyncService::HISTORY_PAGE_SIZE, true)
			->willReturn(['events' => [], 'end' => null]);

		$this->service->process($this->account(), $this->client, self::batch([
			'timeline' => ['events' => [self::messageEvent('$4')], 'limited' => true, 'prev_batch' => 't3'],
		]), true);
	}

	public function testNoGapWithoutMirroredEvents(): void {
		$this->existingRoom(null, ['@alice:example.org' => $this->member('@alice:example.org', 'join', '7')]);
		$this->eventMapMapper->method('findNewest')->willReturn(null);
		$this->client->expects(self::never())->method('getMessages');
		$this->messageSyncService->expects(self::once())->method('apply')->with($this->room, self::anything(), self::callback(static fn (array $timeline): bool => self::eventIds($timeline) === ['$4']));

		$this->service->process($this->account(), $this->client, self::batch([
			'timeline' => ['events' => [self::messageEvent('$4')], 'limited' => true, 'prev_batch' => 't3'],
		]), true);
	}

	public static function dataGapPositionUnavailable(): array {
		return [
			'event not available anymore' => [new MatrixException('Event not found', 404, 'M_NOT_FOUND')],
			'no position after the event' => [null],
		];
	}

	#[DataProvider('dataGapPositionUnavailable')]
	public function testGapWithoutPositionMirrorsTheTimeline(?MatrixException $exception): void {
		$this->existingRoom(null, ['@alice:example.org' => $this->member('@alice:example.org', 'join', '7')]);
		$this->eventMapMapper->method('findNewest')->with('100')->willReturn(EventMap::fromRow(['id' => '1', 'event_id' => '$1']));
		if ($exception !== null) {
			$this->client->method('getTokenAfter')->willThrowException($exception);
		} else {
			$this->client->method('getTokenAfter')->willReturn(null);
		}
		$this->client->expects(self::never())->method('getMessages');
		$this->logger->expects(self::once())->method('warning');
		$this->messageSyncService->expects(self::once())->method('apply')->with($this->room, self::anything(), self::callback(static fn (array $timeline): bool => self::eventIds($timeline) === ['$4']));

		$stats = $this->service->process($this->account(), $this->client, self::batch([
			'timeline' => ['events' => [self::messageEvent('$4')], 'limited' => true, 'prev_batch' => 't3'],
		]), true);

		self::assertSame(0, $stats['failed']);
	}

	public function testGapFailsOnOtherErrors(): void {
		$this->existingRoom(null, ['@alice:example.org' => $this->member('@alice:example.org', 'join', '7')]);
		$this->eventMapMapper->method('findNewest')->willReturn(EventMap::fromRow(['id' => '1', 'event_id' => '$1']));
		$this->client->method('getTokenAfter')->willThrowException(new MatrixException('Unavailable', 503));
		$this->messageSyncService->expects(self::never())->method('apply');

		$stats = $this->service->process($this->account(), $this->client, self::batch([
			'timeline' => ['events' => [self::messageEvent('$4')], 'limited' => true, 'prev_batch' => 't3'],
		]), true);

		self::assertSame(1, $stats['failed']);
	}

	public function testReadReceipts(): void {
		$this->existingRoom(null, [
			'@alice:example.org' => $this->member('@alice:example.org', 'join', '7'),
			'@bob:example.org' => $this->member('@bob:example.org', 'join'),
		]);
		$this->eventMapMapper->method('findByEventId')->willReturnCallback(static fn (string $matrixRoomId, string $eventId): ?EventMap => match ($eventId) {
			'$read' => EventMap::fromRow(['id' => '1', 'comment_id' => 42]),
			'$state' => EventMap::fromRow(['id' => '2']),
			default => null,
		});
		$alice = $this->participant(Attendee::ACTOR_USERS, 'alice');
		$alice->getAttendee()->setLastReadMessage(50);
		$bob = $this->participant(Attendee::ACTOR_MATRIX, '@bob:example.org');
		$bob->getAttendee()->setLastReadMessage(10);
		$this->participantService->method('getParticipantByActor')->willReturnCallback(fn (Room $room, string $actorType, string $actorId): Participant => match ($actorId) {
			'alice' => $alice,
			'@bob:example.org' => $bob,
			default => throw new ParticipantNotFoundException(),
		});
		$this->participantService->expects(self::once())->method('updateLastReadMessage')->with($bob, 42);

		$this->service->process($this->account(), $this->client, self::batch([
			'ephemeral' => ['events' => [['type' => 'm.receipt', 'content' => [
				'$read' => ['m.read' => ['@alice:example.org' => ['ts' => 1], '@bob:example.org' => ['ts' => 1], '@dave:example.org' => ['ts' => 1]]],
				'$state' => ['m.read' => ['@bob:example.org' => ['ts' => 1]]],
				'$unknown' => ['m.read' => ['@bob:example.org' => ['ts' => 1]]],
			]]]],
		]), false);
	}

	public static function dataNotificationLevel(): array {
		$room = static fn (array $actions, bool $enabled = true): array => ['global' => ['room' => [['rule_id' => '!room:example.org', 'enabled' => $enabled, 'actions' => $actions]]]];
		return [
			'no rules' => [[], Participant::NOTIFY_DEFAULT],
			'all messages' => [$room(['notify', ['set_tweak' => 'sound', 'value' => 'default']]), Participant::NOTIFY_ALWAYS],
			'mentions' => [$room([]), Participant::NOTIFY_MENTION],
			'mentions with legacy action' => [$room(['dont_notify']), Participant::NOTIFY_MENTION],
			'disabled rule' => [$room([], false), Participant::NOTIFY_DEFAULT],
			'rule of other room' => [['global' => ['room' => [['rule_id' => '!other:example.org', 'actions' => []]]]], Participant::NOTIFY_DEFAULT],
			'muted' => [['global' => [
				'override' => [['rule_id' => '!room:example.org', 'actions' => [], 'conditions' => [['kind' => 'event_match', 'key' => 'room_id', 'pattern' => '!room:example.org']]]],
				'room' => [['rule_id' => '!room:example.org', 'actions' => ['notify']]],
			]], Participant::NOTIFY_NEVER],
		];
	}

	#[DataProvider('dataNotificationLevel')]
	public function testGetNotificationLevel(array $pushRules, int $expected): void {
		self::assertSame($expected, RoomSyncService::getNotificationLevel($pushRules, '!room:example.org'));
	}

	public function testPushRulesAreApplied(): void {
		$this->memberMapper->method('getForAccount')->with('7')->willReturn([
			$this->member('@alice:example.org', 'join', '7'),
			MatrixMember::fromRow(['id' => '2', 'matrix_room_id' => '101', 'mxid' => '@alice:example.org', 'membership' => 'invite', 'account_id' => '7']),
		]);
		$this->roomMapper->method('getById')->with('100')->willReturn(MatrixRoom::fromRow(['id' => '100', 'account_id' => '7', 'room_id' => 23, 'matrix_room_id' => '!room:example.org']));
		$this->manager->method('getRoomById')->with(23)->willReturn($this->room);
		$alice = $this->participant(Attendee::ACTOR_USERS, 'alice');
		$alice->getAttendee()->setNotificationLevel(Participant::NOTIFY_MENTION);
		$this->participantService->method('getParticipantByActor')->with($this->room, Attendee::ACTOR_USERS, 'alice')->willReturn($alice);
		$this->attendeeMapper->expects(self::once())
			->method('update')
			->with(self::callback(static fn (Attendee $attendee): bool => $attendee->getNotificationLevel() === Participant::NOTIFY_DEFAULT));

		$this->service->process($this->account(), $this->client, SyncBatch::fromArray([
			'next_batch' => 'next',
			'account_data' => ['events' => [['type' => 'm.push_rules', 'content' => ['global' => ['room' => []]]]]],
		]), false);
	}

	public function testEncryptedTimelineIsDecrypted(): void {
		$this->existingRoom(null, ['@alice:example.org' => $this->member('@alice:example.org', 'join', '7')]);
		$decrypted = self::message('$secret');
		$this->cryptoService->expects(self::once())
			->method('decryptRoomEvent')
			->with(self::anything(), self::anything(), '!room:example.org', self::callback(static fn (Event $event): bool => $event->eventId === '$secret'))
			->willReturn($decrypted);
		$this->messageSyncService->expects(self::once())
			->method('apply')
			->with($this->room, self::anything(), self::callback(static fn (array $timeline): bool => $timeline === [$decrypted]));

		$this->service->process($this->account(), $this->client, self::batch([
			'timeline' => ['events' => [['event_id' => '$secret', 'type' => 'm.room.encrypted', 'sender' => '@bob:example.org', 'content' => ['session_id' => 'session']]]],
		]), false);
	}

	public function testKeysOfUndecryptableEventsAreRequested(): void {
		$this->existingRoom(null, ['@alice:example.org' => $this->member('@alice:example.org', 'join', '7')]);
		$this->cryptoService->method('decryptRoomEvent')->willReturnCallback(static fn ($account, $client, string $roomId, Event $event): ?Event => $event->eventId === '$known' ? self::message('$known') : null);
		$this->cryptoService->expects(self::once())
			->method('requestRoomKeys')
			->with(self::anything(), $this->client, '!room:example.org', self::callback(static fn (array $events): bool => self::eventIds($events) === ['$unknown']));

		$this->service->process($this->account(), $this->client, self::batch([
			'timeline' => ['events' => [
				['event_id' => '$known', 'type' => 'm.room.encrypted', 'sender' => '@bob:example.org', 'content' => ['session_id' => 'known']],
				['event_id' => '$unknown', 'type' => 'm.room.encrypted', 'sender' => '@bob:example.org', 'content' => ['session_id' => 'unknown']],
			]],
		]), false);
	}

	public function testEventsAreDecryptedWithRoomKeysOfTheBackup(): void {
		$this->existingRoom(null, ['@alice:example.org' => $this->member('@alice:example.org', 'join', '7')]);
		$this->cryptoService->method('requestRoomKeys')->willReturn([['!room:example.org', 'session']]);
		$eventMap = EventMap::fromRow(['id' => '1', 'event_id' => '$secret', 'sender' => '@bob:example.org', 'megolm_session' => 'session', 'ciphertext' => '{"session_id":"session"}']);
		$this->eventMapMapper->method('findWaitingForKey')->with('100')->willReturn([$eventMap]);
		$decrypted = self::message('$secret');
		$this->cryptoService->method('decryptRoomEvent')->willReturnCallback(static fn ($account, $client, string $roomId, Event $event): ?Event => $event->content === ['session_id' => 'session'] ? $decrypted : null);
		$this->messageSyncService->expects(self::once())->method('applyDecrypted')->with($this->room, self::anything(), $eventMap, $decrypted);

		$this->service->process($this->account(), $this->client, self::batch([
			'timeline' => ['events' => [['event_id' => '$secret', 'type' => 'm.room.encrypted', 'sender' => '@bob:example.org', 'content' => ['session_id' => 'session']]]],
		]), false);
	}

	public function testWaitingEventsAreDecryptedWithNewRoomKey(): void {
		$this->existingRoom(null, ['@alice:example.org' => $this->member('@alice:example.org', 'join', '7')]);
		$this->roomKeys = [['!room:example.org', 'session']];
		$eventMap = EventMap::fromRow(['id' => '1', 'event_id' => '$secret', 'sender' => '@bob:example.org', 'megolm_session' => 'session', 'ciphertext' => '{"session_id":"session"}', 'origin_server_ts' => 1791460800000]);
		$otherSession = EventMap::fromRow(['id' => '2', 'event_id' => '$other', 'sender' => '@bob:example.org', 'megolm_session' => 'other', 'ciphertext' => '{"session_id":"other"}']);
		$this->eventMapMapper->method('findWaitingForKey')->with('100')->willReturn([$eventMap, $otherSession]);
		$decrypted = self::message('$secret');
		$this->cryptoService->expects(self::once())
			->method('decryptRoomEvent')
			->with(self::anything(), self::anything(), '!room:example.org', self::callback(static fn (Event $event): bool => $event->content === ['session_id' => 'session'] && $event->sender === '@bob:example.org' && $event->originServerTs === 1791460800000))
			->willReturn($decrypted);
		$this->messageSyncService->expects(self::once())->method('applyDecrypted')->with($this->room, self::anything(), $eventMap, $decrypted);

		$stats = $this->service->process($this->account(), $this->client, self::batch([]), false);

		self::assertSame(0, $stats['failed']);
	}

	public function testOnlyEventsOfTheSenderAreAuthenticated(): void {
		$this->existingRoom(null, ['@alice:example.org' => $this->member('@alice:example.org', 'join', '7')]);
		$this->roomKeys = [['!room:example.org', 'session']];
		$this->eventMapMapper->method('findWaitingForKey')->willReturn([]);
		$this->cryptoService->method('getAuthenticatedSenders')->with(self::anything(), '!room:example.org', 'session')->willReturn(['bobkey' => '@bob:example.org']);
		$this->eventMapMapper->expects(self::once())->method('markAuthenticated')->with('100', 'session', 'bobkey', '@bob:example.org');

		$this->service->process($this->account(), $this->client, self::batch([]), false);
	}
}
