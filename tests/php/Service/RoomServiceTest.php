<?php

declare(strict_types=1);
/**
 * SPDX-FileCopyrightText: 2020 Nextcloud GmbH and Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\Talk\Tests\php\Service;

use InvalidArgumentException;
use OC\EventDispatcher\EventDispatcher;
use OCA\Talk\Config;
use OCA\Talk\Events\RoomPasswordVerifyEvent;
use OCA\Talk\Exceptions\RoomNotFoundException;
use OCA\Talk\Exceptions\RoomProperty\CreationException;
use OCA\Talk\Exceptions\RoomProperty\ListableException;
use OCA\Talk\Exceptions\RoomProperty\PasswordException;
use OCA\Talk\Exceptions\RoomProperty\SipConfigurationException;
use OCA\Talk\Exceptions\RoomProperty\TypeException;
use OCA\Talk\Manager;
use OCA\Talk\Model\Attendee;
use OCA\Talk\Model\Ban;
use OCA\Talk\Model\BanMapper;
use OCA\Talk\Model\BotConversation;
use OCA\Talk\Model\BotConversationMapper;
use OCA\Talk\Model\BreakoutRoom;
use OCA\Talk\Participant;
use OCA\Talk\Room;
use OCA\Talk\RoomAttributes;
use OCA\Talk\Service\AvatarService;
use OCA\Talk\Service\EmojiService;
use OCA\Talk\Service\ParticipantService;
use OCA\Talk\Service\RecordingService;
use OCA\Talk\Service\RoomService;
use OCA\Talk\Webinary;
use OCP\AppFramework\Utility\ITimeFactory;
use OCP\Calendar\IManager;
use OCP\DB\QueryBuilder\IQueryBuilder;
use OCP\EventDispatcher\IEventDispatcher;
use OCP\IDBConnection;
use OCP\IL10N;
use OCP\ISession;
use OCP\IUser;
use OCP\IUserManager;
use OCP\Log\Audit\CriticalActionPerformedEvent;
use OCP\Security\IHasher;
use OCP\Server;
use OCP\Share\IManager as IShareManager;
use OCP\Share\IShare;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\MockObject\MockObject;
use Psr\Log\LoggerInterface;
use Test\TestCase;

#[Group('DB')]
class RoomServiceTest extends TestCase {
	protected Manager&MockObject $manager;
	protected ParticipantService&MockObject $participantService;
	protected ITimeFactory&MockObject $timeFactory;
	protected IShareManager&MockObject $shareManager;
	protected Config&MockObject $config;
	protected IHasher&MockObject $hasher;
	protected IEventDispatcher&MockObject $dispatcher;
	protected LoggerInterface&MockObject $logger;
	protected IL10N&MockObject $l10n;
	protected IManager $calendarManager;
	protected IUserManager&MockObject $userManager;
	protected ISession&MockObject $session;
	protected EmojiService $emojiService;
	protected ?RoomService $service = null;

	public function setUp(): void {
		parent::setUp();

		$this->manager = $this->createMock(Manager::class);
		$this->participantService = $this->createMock(ParticipantService::class);
		$this->timeFactory = $this->createMock(ITimeFactory::class);
		$this->shareManager = $this->createMock(IShareManager::class);
		$this->config = $this->createMock(Config::class);
		$this->hasher = $this->createMock(IHasher::class);
		$this->dispatcher = $this->createMock(IEventDispatcher::class);
		$this->logger = $this->createMock(LoggerInterface::class);
		$this->l10n = $this->createMock(IL10N::class);
		$this->emojiService = Server::get(EmojiService::class);
		$this->calendarManager = $this->createMock(IManager::class);
		$this->userManager = $this->createMock(IUserManager::class);
		$this->session = $this->createMock(ISession::class);
		$this->service = new RoomService(
			$this->manager,
			$this->participantService,
			\OCP\Server::get(IDBConnection::class),
			$this->timeFactory,
			$this->shareManager,
			$this->config,
			$this->hasher,
			$this->dispatcher,
			$this->emojiService,
			$this->logger,
			$this->l10n,
			$this->calendarManager,
			$this->userManager,
			$this->session,
		);
	}

	public function testCreateOneToOneConversationWithSameUser(): void {
		$user = $this->createMock(IUser::class);
		$user->method('getUID')
			->willReturn('uid');

		$this->expectException(InvalidArgumentException::class);
		$this->expectExceptionMessage('invite');
		$this->service->createOneToOneConversation($user, $user);
	}

	public function testCreateOneToOneConversationWithNotCurrentUserCanEnumerateTargetUser(): void {
		$user1 = $this->createMock(IUser::class);
		$user1->method('getUID')
			->willReturn('uid1');
		$user2 = $this->createMock(IUser::class);
		$user2->method('getUID')
			->willReturn('uid2');

		$this->expectException(RoomNotFoundException::class);
		$this->shareManager
			->expects($this->once())
			->method('currentUserCanEnumerateTargetUser')
			->willReturn(false);
		$this->manager
			->method('getOne2OneRoom')
			->willThrowException(new RoomNotFoundException());
		$this->service->createOneToOneConversation($user1, $user2);
	}

	public function testCreateOneToOneConversationAlreadyExists(): void {
		$user1 = $this->createMock(IUser::class);
		$user1->method('getUID')
			->willReturn('uid1');
		$user2 = $this->createMock(IUser::class);
		$user2->method('getUID')
			->willReturn('uid2');

		$room = $this->createStub(Room::class);
		$this->participantService->expects($this->once())
			->method('ensureOneToOneRoomIsFilled')
			->with($room);

		$this->manager->expects($this->once())
			->method('getOne2OneRoom')
			->with('uid1', 'uid2')
			->willReturn($room);

		$this->assertSame($room, $this->service->createOneToOneConversation($user1, $user2));
	}

	public function testCreateOneToOneConversationCreated(): void {
		$user1 = $this->createMock(IUser::class);
		$user1->method('getUID')
			->willReturn('uid1');
		$user1->method('getDisplayName')
			->willReturn('display-1');
		$user2 = $this->createMock(IUser::class);
		$user2->method('getUID')
			->willReturn('uid2');
		$user2->method('getDisplayName')
			->willReturn('display-2');

		$this->shareManager
			->expects($this->once())
			->method('currentUserCanEnumerateTargetUser')
			->willReturn(true);

		$room = $this->createStub(Room::class);
		$this->participantService->expects($this->once())
			->method('addUsers')
			->with($room, [[
				'actorType' => 'users',
				'actorId' => 'uid1',
				'displayName' => 'display-1',
				'participantType' => Participant::OWNER,
			]]);

		$this->participantService->expects($this->never())
			->method('ensureOneToOneRoomIsFilled')
			->with($room);

		$this->manager->expects($this->once())
			->method('getOne2OneRoom')
			->with('uid1', 'uid2')
			->willThrowException(new RoomNotFoundException());

		$this->manager->expects($this->once())
			->method('createRoom')
			->with(Room::TYPE_ONE_TO_ONE)
			->willReturn($room);

		$this->assertSame($room, $this->service->createOneToOneConversation($user1, $user2));
	}

	public static function dataCreateConversationInvalidNames(): array {
		return [
			[''],
			['        '],
			[str_repeat('a', 256)],
			// Isn't a multibyte emoji
			[str_repeat('😃', 256)],
			// This is a multibyte emoji and need 2 chars in database
			// 256 / 2 = 128
			[str_repeat('‍💻', 128)],
		];
	}

	#[DataProvider('dataCreateConversationInvalidNames')]
	public function testCreateConversationInvalidNames(string $name): void {
		$this->manager->expects($this->never())
			->method('createRoom');

		$this->expectException(InvalidArgumentException::class);
		$this->expectExceptionMessage('name');
		$this->service->createConversation(Room::TYPE_GROUP, $name);
	}

	public static function dataCreateConversationInvalidTypes(): array {
		return [
			[Room::TYPE_ONE_TO_ONE],
			[Room::TYPE_UNKNOWN],
			[Room::TYPE_ONE_TO_ONE_FORMER],
			[7],
		];
	}

	#[DataProvider('dataCreateConversationInvalidTypes')]
	public function testCreateConversationInvalidTypes(int $type): void {
		$this->manager->expects($this->never())
			->method('createRoom');

		$this->expectException(InvalidArgumentException::class);
		$this->expectExceptionMessage('type');
		$this->service->createConversation($type, 'abc');
	}

	public static function dataCreateConversationInvalidObjects(): array {
		return [
			[str_repeat('a', 65), 'a', 'object-type'],
			['a', str_repeat('a', 65), 'object-id'],
			['a', '', 'object'],
			['', 'b', 'object'],
		];
	}

	#[DataProvider('dataCreateConversationInvalidObjects')]
	public function testCreateConversationInvalidObjects(string $type, string $id, string $exception): void {
		$this->manager->expects($this->never())
			->method('createRoom');

		$this->expectException(InvalidArgumentException::class);
		$this->expectExceptionMessage($exception);
		$this->service->createConversation(Room::TYPE_PUBLIC, 'a', null, $type, $id);
	}

	public static function dataCreateConversationInvalidExternalCallObjectId(): array {
		return [
			['participant1'],
			['D4E5F6A7-B8C9-0123-DEFA-123456789012'],
			['d4e5f6a7b8c90123defa123456789012'],
			['d4e5f6a7-b8c9-0123-defa-12345678901'],
			['d4e5f6a7-b8c9-0123-defa-1234567890123'],
			['g4e5f6a7-b8c9-0123-defa-123456789012'],
		];
	}

	#[DataProvider('dataCreateConversationInvalidExternalCallObjectId')]
	public function testCreateConversationInvalidExternalCallObjectId(string $objectId): void {
		$this->config->method('getExternalCallService')
			->willReturn('https://external-service.example.tld/');
		$this->manager->expects($this->never())
			->method('createRoom');

		$this->expectException(InvalidArgumentException::class);
		$this->expectExceptionMessage('object-id');
		$this->service->createConversation(Room::TYPE_PUBLIC, 'a', null, Room::OBJECT_TYPE_EXTERNAL_CALL, $objectId);
	}

	public static function dataCreateConversation(): array {
		return [
			[Room::TYPE_GROUP, 'Group conversation', 'admin', '', '', ''],
			[Room::TYPE_PUBLIC, 'Public conversation', '', 'file', '123456', ''],
			[Room::TYPE_PUBLIC, 'Public conversation', '', 'file', '123456', 'AGoodPassword123?'],
			[Room::TYPE_CHANGELOG, 'Talk updates ✅', 'test1', '', '', ''],
			[Room::TYPE_GROUP, 'Let\'s get started!', 'test1', 'sample', 'test1', ''],
		];
	}

	#[DataProvider('dataCreateConversation')]
	public function testCreateConversation(int $type, string $name, string $ownerId, string $objectType, string $objectId, string $password): void {
		$room = $this->createStub(Room::class);

		if ($ownerId !== '') {
			$owner = $this->createMock(IUser::class);
			$owner->method('getUID')
				->willReturn($ownerId);
			$owner->method('getDisplayName')
				->willReturn($ownerId . '-display');

			$this->participantService->expects($this->once())
				->method('addUsers')
				->with($room, [[
					'actorType' => 'users',
					'actorId' => $ownerId,
					'displayName' => $ownerId . '-display',
					'participantType' => Participant::OWNER,
				]]);
		} else {
			$owner = null;
			$this->participantService->expects($this->never())
				->method('addUsers');
		}

		if ($password !== '') {
			$this->hasher->expects($this->once())
				->method('hash')
				->willReturn($password);
		}
		$this->manager->expects($this->once())
			->method('createRoom')
			->with($type, $name, $objectType, $objectId, $password)
			->willReturn($room);

		$this->assertSame($room, $this->service->createConversation($type, $name, $owner, $objectType, $objectId, $password));
	}

	public static function dataPrepareConversationName(): array {
		return [
			['', ''],
			['    ', ''],
			['A    ', 'A'],
			['    B', 'B'],
			['  C  ', 'C'],
			['A' . str_repeat(' ', 100) . 'B', 'A'],
			['A' . str_repeat(' ', 32) . 'B', 'A' . str_repeat(' ', 32) . 'B'],
			['Лорем ипсум долор сит амет, но антиопам алияуандо витуперата еам, мел те цонгуе хомеро адолесценс.', 'Лорем ипсум долор сит амет, но антиопам алияуандо витуперата еам'],
		];
	}

	#[DataProvider('dataPrepareConversationName')]
	public function testPrepareConversationName(string $input, string $expected): void {
		$this->assertSame($expected, $this->service->prepareConversationName($input));
	}

	public function testMakePublicWithPasswordUpdatesRoomPassword(): void {
		$room = $this->createMock(Room::class);
		$room->method('getId')->willReturn(23);
		$room->method('getType')->willReturn(Room::TYPE_GROUP);

		$this->hasher->method('hash')->with('secret')->willReturn('hash');
		$this->manager->expects($this->once())
			->method('setPublic')
			->with(23, 'hash');
		$room->expects($this->once())
			->method('setPassword')
			->with('hash');

		$this->service->makePublicWithPassword($room, 'secret');
	}

	public function testValidateLobbyTimerDoesNothingWithNullTimer(): void {
		$room = $this->createMock(Room::class);
		$room->method('getLobbyTimer')->willReturn(null);
		$room->expects($this->never())->method('setLobbyState');

		$this->service->validateLobbyTimer($room);
	}

	public function testValidateLobbyTimerDoesNothingWithFutureTimer(): void {
		$future = new \DateTime('+1 hour');
		$this->timeFactory->method('getDateTime')->willReturn(new \DateTime());

		$room = $this->createMock(Room::class);
		$room->method('getLobbyTimer')->willReturn($future);
		$room->expects($this->never())->method('setLobbyState');

		$this->service->validateLobbyTimer($room);
	}

	public function testValidateLobbyTimerResetsLobbyWhenExpired(): void {
		$past = new \DateTime('-1 hour');
		$this->timeFactory->method('getDateTime')->willReturn(new \DateTime());

		$room = $this->createMock(Room::class);
		$room->method('getLobbyTimer')->willReturn($past);
		$room->method('getLobbyState')->willReturn(Webinary::LOBBY_NON_MODERATORS);
		$room->method('getType')->willReturn(Room::TYPE_GROUP);
		$room->method('getObjectType')->willReturn('');
		$room->method('getId')->willReturn(0);
		$room->expects($this->once())->method('setLobbyState')->with(Webinary::LOBBY_NONE);
		$room->expects($this->once())->method('setLobbyTimer')->with(null);

		$this->service->validateLobbyTimer($room);
	}

	public function testVerifyPassword(): void {
		$dispatcher = new EventDispatcher(
			new \Symfony\Component\EventDispatcher\EventDispatcher(),
			\OC::$server,
			$this->createMock(LoggerInterface::class)
		);
		$dispatcher->addListener(RoomPasswordVerifyEvent::class, static function (RoomPasswordVerifyEvent $event): void {
			$password = $event->getPassword();

			if ($password === '1234') {
				$event->setIsPasswordValid(true);
				$event->setRedirectUrl('');
			} else {
				$event->setIsPasswordValid(false);
				$event->setRedirectUrl('https://test');
			}
		});

		$service = new RoomService(
			$this->manager,
			$this->participantService,
			\OCP\Server::get(IDBConnection::class),
			$this->timeFactory,
			$this->shareManager,
			$this->config,
			$this->hasher,
			$dispatcher,
			$this->emojiService,
			$this->logger,
			$this->l10n,
			$this->calendarManager,
			$this->userManager,
			$this->session,
		);

		$room = new Room(
			1,
			Room::TYPE_PUBLIC,
			Room::READ_WRITE,
			Room::LISTABLE_NONE,
			0,
			Webinary::LOBBY_NONE,
			Webinary::SIP_DISABLED,
			null,
			'foobar',
			'Test',
			'description',
			'passy',
			'',
			'',
			'',
			Attendee::PERMISSIONS_DEFAULT,
			Participant::FLAG_DISCONNECTED,
			null,
			null,
			0,
			null,
			null,
			'',
			'',
			BreakoutRoom::MODE_NOT_CONFIGURED,
			BreakoutRoom::STATUS_STOPPED,
			Room::RECORDING_NONE,
			RecordingService::CONSENT_REQUIRED_NO,
			Room::HAS_FEDERATION_NONE,
			Room::MENTION_PERMISSIONS_EVERYONE,
			'',
			0,
			0,
			0,
			'',
		);

		$verificationResult = $service->verifyPassword($room, '1234');
		$this->assertSame($verificationResult, ['result' => true, 'url' => '']);
		$verificationResult = $service->verifyPassword($room, '4321');
		$this->assertSame($verificationResult, ['result' => false, 'url' => 'https://test']);
		$this->assertSame('passy', $room->getPassword());
	}

	protected function createRoomWithAttributes(int $attributes, int $type = Room::TYPE_PUBLIC): Room {
		return new Room(
			0,
			$type,
			Room::READ_WRITE,
			Room::LISTABLE_NONE,
			0,
			Webinary::LOBBY_NONE,
			Webinary::SIP_DISABLED,
			null,
			'foobar',
			'Test',
			'description',
			'',
			'',
			'',
			'',
			Attendee::PERMISSIONS_DEFAULT,
			Participant::FLAG_DISCONNECTED,
			null,
			null,
			0,
			null,
			null,
			'',
			'',
			BreakoutRoom::MODE_NOT_CONFIGURED,
			BreakoutRoom::STATUS_STOPPED,
			Room::RECORDING_NONE,
			RecordingService::CONSENT_REQUIRED_NO,
			Room::HAS_FEDERATION_NONE,
			Room::MENTION_PERMISSIONS_EVERYONE,
			'',
			0,
			$attributes,
			0,
			'',
		);
	}

	public function testSetPreserveConversationEnables(): void {
		$room = $this->createRoomWithAttributes(RoomAttributes::NONE->value);
		$this->assertFalse($room->isPreserved());

		$this->dispatcher->expects($this->exactly(2))
			->method('dispatchTyped');

		$this->service->setPreserveConversation($room, true);

		$this->assertTrue($room->isPreserved());
		$this->assertSame(RoomAttributes::PRESERVE_CONVERSATION->value, $room->getAttributes() & RoomAttributes::PRESERVE_CONVERSATION->value);
	}

	public function testSetPreserveConversationDisables(): void {
		$room = $this->createRoomWithAttributes(RoomAttributes::PRESERVE_CONVERSATION->value);
		$this->assertTrue($room->isPreserved());

		$this->dispatcher->expects($this->exactly(2))
			->method('dispatchTyped');

		$this->service->setPreserveConversation($room, false);

		$this->assertFalse($room->isPreserved());
		$this->assertSame(0, $room->getAttributes() & RoomAttributes::PRESERVE_CONVERSATION->value);
	}

	public function testSetPreserveConversationKeepsOtherAttributes(): void {
		$room = $this->createRoomWithAttributes(RoomAttributes::VOICE_ROOM->value);

		$this->service->setPreserveConversation($room, true);

		$this->assertTrue($room->isPreserved());
		$this->assertSame(RoomAttributes::VOICE_ROOM->value, $room->getAttributes() & RoomAttributes::VOICE_ROOM->value, 'Voice room attribute must be kept');
	}

	public function testSetPreserveConversationIsNoopWhenUnchanged(): void {
		$room = $this->createRoomWithAttributes(RoomAttributes::PRESERVE_CONVERSATION->value);

		$this->dispatcher->expects($this->never())
			->method('dispatchTyped');

		$this->service->setPreserveConversation($room, true);

		$this->assertTrue($room->isPreserved());
	}

	public function testSetSIPEnabledThrowsForClassifiedRoom(): void {
		$room = $this->createRoomWithAttributes(RoomAttributes::CLASSIFIED->value);
		$this->assertTrue($room->isClassified());

		$this->expectException(SipConfigurationException::class);
		$this->expectExceptionMessage(SipConfigurationException::REASON_CLASSIFIED);

		$this->service->setSIPEnabled($room, Webinary::SIP_ENABLED);
	}

	public function testSetListableThrowsForClassifiedRoom(): void {
		$room = $this->createRoomWithAttributes(RoomAttributes::CLASSIFIED->value);

		$this->expectException(ListableException::class);
		$this->expectExceptionMessage(ListableException::REASON_CLASSIFIED);

		$this->service->setListable($room, Room::LISTABLE_USERS);
	}

	public function testSetTypeToPublicThrowsForClassifiedRoom(): void {
		$room = $this->createRoomWithAttributes(RoomAttributes::CLASSIFIED->value, Room::TYPE_GROUP);

		$this->expectException(TypeException::class);
		$this->expectExceptionMessage(TypeException::REASON_CLASSIFIED);

		$this->service->setType($room, Room::TYPE_PUBLIC);
	}

	public function testMakePublicWithPasswordThrowsForClassifiedRoom(): void {
		$room = $this->createRoomWithAttributes(RoomAttributes::CLASSIFIED->value, Room::TYPE_GROUP);

		$this->manager->expects($this->never())
			->method('setPublic');

		$this->expectException(TypeException::class);
		$this->expectExceptionMessage(TypeException::REASON_CLASSIFIED);

		$this->service->makePublicWithPassword($room, 'secret');
	}

	/**
	 * Adds a share to the conversation with the token "foobar" of {@see createRoomWithAttributes()}
	 */
	protected function addRoomShare(): int {
		$db = Server::get(IDBConnection::class);
		$insert = $db->getQueryBuilder();
		$insert->insert('share')
			->values([
				'share_type' => $insert->createNamedParameter(IShare::TYPE_ROOM, IQueryBuilder::PARAM_INT),
				'share_with' => $insert->createNamedParameter('foobar'),
				'uid_owner' => $insert->createNamedParameter('owner'),
				'uid_initiator' => $insert->createNamedParameter('owner'),
				'item_type' => $insert->createNamedParameter('file'),
				'item_source' => $insert->createNamedParameter('4242'),
				'file_source' => $insert->createNamedParameter(4242, IQueryBuilder::PARAM_INT),
				'file_target' => $insert->createNamedParameter('/file.txt'),
				'permissions' => $insert->createNamedParameter(1, IQueryBuilder::PARAM_INT),
				'stime' => $insert->createNamedParameter(time(), IQueryBuilder::PARAM_INT),
			])
			->executeStatement();
		return $insert->getLastInsertId();
	}

	protected function deleteShare(int $shareId): void {
		$delete = Server::get(IDBConnection::class)->getQueryBuilder();
		$delete->delete('share')
			->where($delete->expr()->eq('id', $delete->createNamedParameter($shareId, IQueryBuilder::PARAM_INT)))
			->executeStatement();
	}

	public static function dataSharePasswordEnforced(): array {
		return [
			'enforced, with shares' => [true, true, false],
			'enforced, without shares' => [true, false, true],
			'not enforced, with shares' => [false, true, true],
		];
	}

	#[DataProvider('dataSharePasswordEnforced')]
	public function testSetTypeToPublicWithoutPasswordWhenSharePasswordsAreEnforced(bool $enforced, bool $hasShares, bool $allowed): void {
		$this->config->method('isSharePasswordEnforced')->willReturn($enforced);
		$room = $this->createRoomWithAttributes(RoomAttributes::NONE->value, Room::TYPE_GROUP);
		$shareId = $hasShares ? $this->addRoomShare() : null;

		try {
			if (!$allowed) {
				$this->expectException(PasswordException::class);
				$this->expectExceptionMessage(PasswordException::REASON_VALUE);
			}
			$this->service->setType($room, Room::TYPE_PUBLIC);
			$this->assertSame(Room::TYPE_PUBLIC, $room->getType());
		} finally {
			if ($shareId !== null) {
				$this->deleteShare($shareId);
			}
		}
	}

	#[DataProvider('dataSharePasswordEnforced')]
	public function testRemovePasswordWhenSharePasswordsAreEnforced(bool $enforced, bool $hasShares, bool $allowed): void {
		$this->config->method('isSharePasswordEnforced')->willReturn($enforced);
		$room = $this->createRoomWithAttributes(RoomAttributes::NONE->value);
		$shareId = $hasShares ? $this->addRoomShare() : null;

		try {
			if (!$allowed) {
				$this->expectException(PasswordException::class);
				$this->expectExceptionMessage(PasswordException::REASON_VALUE);
			}
			$this->service->setPassword($room, '');
			$this->assertSame('', $room->getPassword());
		} finally {
			if ($shareId !== null) {
				$this->deleteShare($shareId);
			}
		}
	}

	public function testSetPasswordWhenSharePasswordsAreEnforced(): void {
		$this->config->method('isSharePasswordEnforced')->willReturn(true);
		$this->hasher->method('hash')->with('secret')->willReturn('hash');
		$room = $this->createRoomWithAttributes(RoomAttributes::NONE->value);
		$shareId = $this->addRoomShare();

		try {
			$this->service->setPassword($room, 'secret');
			$this->assertSame('hash', $room->getPassword());
		} finally {
			$this->deleteShare($shareId);
		}
	}

	public function testSetTypeAllowsSwitchingOneToOneToFormer(): void {
		$room = $this->createRoomWithAttributes(RoomAttributes::NONE->value, Room::TYPE_ONE_TO_ONE);

		$this->service->setType($room, Room::TYPE_ONE_TO_ONE_FORMER, true);

		$this->assertSame(Room::TYPE_ONE_TO_ONE_FORMER, $room->getType());
	}

	public static function dataCreateConversationClassifiedWithObject(): array {
		return [
			'Object type and id' => [Room::OBJECT_TYPE_EVENT, '1234#5678'],
			'Object type only' => [Room::OBJECT_TYPE_EVENT, ''],
			'Object id only' => ['', '1234'],
			// Would exclude the conversation from the retention job forever
			'Persisted phone object' => [Room::OBJECT_TYPE_PHONE_PERSIST, Room::OBJECT_ID_PHONE_OUTGOING],
			// Binding the classified object directly would fake an already
			// queued deletion instead of one triggered by a call
			'Classified object' => [Room::OBJECT_TYPE_CLASSIFIED, '1234567890'],
		];
	}

	#[DataProvider('dataCreateConversationClassifiedWithObject')]
	public function testCreateConversationThrowsForClassifiedRoomWithObject(string $objectType, string $objectId): void {
		$this->expectException(CreationException::class);
		$this->expectExceptionMessage(CreationException::REASON_CLASSIFIED);

		$this->service->createConversation(
			Room::TYPE_GROUP,
			'classified',
			null,
			$objectType,
			$objectId,
			attributes: RoomAttributes::CLASSIFIED->value,
		);
	}

	public function testDeleteRoomLogsCriticalAction(): void {
		$room = $this->createMock(Room::class);
		$room->method('getId')->willReturn(-1);
		$room->method('getName')->willReturn('Room name');
		$room->method('getToken')->willReturn('abcdef');
		$room->method('getObjectType')->willReturn('file');
		$room->method('getObjectId')->willReturn('42');
		$room->method('getBreakoutRoomMode')->willReturn(BreakoutRoom::MODE_NOT_CONFIGURED);
		$room->method('isFederatedConversation')->willReturn(false);
		$this->participantService->method('getParticipantUserIds')->willReturn([]);

		$auditEvents = [];
		$this->dispatcher->method('dispatchTyped')
			->willReturnCallback(function (object $event) use (&$auditEvents): void {
				if ($event instanceof CriticalActionPerformedEvent) {
					$auditEvents[] = $event;
				}
			});

		$this->service->deleteRoom($room);

		$this->assertCount(1, $auditEvents);
		$this->assertSame('spreed.conversation.deleted', $auditEvents[0]->getOperation());
		$this->assertSame('Conversation "{name}" ({token}) deleted', $auditEvents[0]->getLogMessage());
		$this->assertSame([
			'name' => 'Room name',
			'token' => 'abcdef',
			'objectType' => 'file',
			'objectId' => '42',
		], $auditEvents[0]->getParameters());
	}

	public function testDeleteRoomDeletesRoomData(): void {
		$banMapper = new BanMapper(Server::get(IDBConnection::class));
		$botConversationMapper = new BotConversationMapper(Server::get(IDBConnection::class));
		$roomId = random_int(1_000_000, 9_000_000);
		$otherRoomId = $roomId + 1;
		foreach ([$roomId, $otherRoomId] as $banRoomId) {
			$ban = new Ban();
			$ban->setRoomId($banRoomId);
			$ban->setModeratorActorType(Attendee::ACTOR_USERS);
			$ban->setModeratorActorId('moderator');
			$ban->setBannedActorType(Attendee::ACTOR_USERS);
			$ban->setBannedActorId('banned');
			$ban->setBannedTime(new \DateTime());
			$banMapper->insert($ban);

			$bot = new BotConversation();
			$bot->setBotId(1);
			$bot->setToken('t' . $banRoomId);
			$botConversationMapper->insert($bot);
		}

		$room = $this->createMock(Room::class);
		$room->method('getId')->willReturn($roomId);
		$room->method('getToken')->willReturn('t' . $roomId);
		$room->method('getBreakoutRoomMode')->willReturn(BreakoutRoom::MODE_NOT_CONFIGURED);
		$room->method('isFederatedConversation')->willReturn(false);
		$this->participantService->method('getParticipantUserIds')->willReturn([]);

		$avatarService = $this->createMock(AvatarService::class);
		$avatarService->expects($this->once())->method('deleteAvatarFolder')->with($room);
		$this->overwriteService(AvatarService::class, $avatarService);

		try {
			$this->service->deleteRoom($room);
		} finally {
			$this->restoreService(AvatarService::class);
		}

		$this->assertSame([], $banMapper->findByRoomId($roomId));
		$this->assertSame([], $botConversationMapper->findForToken('t' . $roomId));

		$otherBans = $banMapper->findByRoomId($otherRoomId);
		$this->assertCount(1, $otherBans);
		$banMapper->delete($otherBans[0]);
		$otherBots = $botConversationMapper->findForToken('t' . $otherRoomId);
		$this->assertCount(1, $otherBots);
		$botConversationMapper->delete($otherBots[0]);
	}

	private function createTeamRoom(): Room&MockObject {
		$room = $this->createMock(Room::class);
		$room->method('getType')->willReturn(Room::TYPE_GROUP);
		$room->method('getObjectType')->willReturn(Room::OBJECT_TYPE_TEAM);
		$room->method('getListable')->willReturn(Room::LISTABLE_NONE);
		$room->method('getSIPEnabled')->willReturn(Webinary::SIP_DISABLED);
		return $room;
	}

	public function testCreateTeamConversationMustBeAGroupConversation(): void {
		$this->manager->expects($this->never())->method('createRoom');

		$this->expectException(CreationException::class);
		$this->expectExceptionMessage(CreationException::REASON_TYPE);

		$this->service->createConversation(Room::TYPE_PUBLIC, 'Team', null, Room::OBJECT_TYPE_TEAM, 'team1');
	}

	public function testCreateTeamConversationIsNeverListedOrReachableByPhone(): void {
		$room = $this->createMock(Room::class);
		$this->manager->expects($this->once())
			->method('createRoom')
			->willReturnCallback(function (int $type, string $name, string $objectType, string $objectId, string $password, ?int $readOnly, ?int $listable, ?int $messageExpiration, ?int $lobbyState, ?\DateTime $lobbyTimer, ?int $sipEnabled) use ($room): Room {
				$this->assertSame(Room::OBJECT_TYPE_TEAM, $objectType);
				$this->assertSame(Room::LISTABLE_NONE, $listable);
				$this->assertSame(Webinary::SIP_DISABLED, $sipEnabled);
				return $room;
			});

		$this->service->createConversation(Room::TYPE_GROUP, 'Team', null, Room::OBJECT_TYPE_TEAM, 'team1', listable: Room::LISTABLE_ALL, sipEnabled: Webinary::SIP_ENABLED);
	}

	public function testSetTypeToPublicThrowsForTeamConversation(): void {
		$this->expectException(TypeException::class);
		$this->expectExceptionMessage(TypeException::REASON_TYPE);

		$this->service->setType($this->createTeamRoom(), Room::TYPE_PUBLIC);
	}

	public function testSetListableThrowsForTeamConversation(): void {
		$this->expectException(ListableException::class);
		$this->expectExceptionMessage(ListableException::REASON_TYPE);

		$this->service->setListable($this->createTeamRoom(), Room::LISTABLE_USERS);
	}

	public function testSetSIPEnabledThrowsForTeamConversation(): void {
		$this->expectException(SipConfigurationException::class);
		$this->expectExceptionMessage(SipConfigurationException::REASON_TYPE);

		$this->service->setSIPEnabled($this->createTeamRoom(), Webinary::SIP_ENABLED);
	}

	public function testSetActiveSinceNoOpWhenFlagsUnchanged(): void {
		$since = new \DateTime();
		$room = $this->createMock(Room::class);
		$room->method('getActiveSince')->willReturn($since);
		$room->method('getCallFlag')->willReturn(Participant::FLAG_WITH_VIDEO);
		$room->expects($this->never())->method('setActiveSince');
		$room->expects($this->never())->method('setCallFlag');

		$result = $this->service->setActiveSince($room, null, $since, Participant::FLAG_WITH_VIDEO, false);

		$this->assertFalse($result);
	}

	public function testSetActiveSinceUpgradesCallFlagOnly(): void {
		$since = new \DateTime();
		$room = $this->createMock(Room::class);
		$room->method('getActiveSince')->willReturn($since);
		$room->method('getCallFlag')->willReturn(Participant::FLAG_IN_CALL);
		$room->method('getId')->willReturn(0);
		$room->expects($this->never())->method('setActiveSince');
		$room->expects($this->once())->method('setCallFlag')
			->with(Participant::FLAG_IN_CALL | Participant::FLAG_WITH_VIDEO);

		$result = $this->service->setActiveSince($room, null, $since, Participant::FLAG_WITH_VIDEO, false);

		$this->assertFalse($result);
	}

	public function testSetActiveSinceSetsActiveSinceAndCallFlagOnFreshCall(): void {
		$since = new \DateTime();
		$room = $this->createMock(Room::class);
		$room->method('getActiveSince')->willReturn(null);
		$room->method('getCallFlag')->willReturn(Participant::FLAG_DISCONNECTED);
		$room->method('getId')->willReturn(0);
		$room->expects($this->once())->method('setActiveSince')->with($since);
		$room->expects($this->once())->method('setCallFlag')->with(Participant::FLAG_WITH_VIDEO);

		$this->service->setActiveSince($room, null, $since, Participant::FLAG_WITH_VIDEO, false);
	}

	public function testSetActiveSinceMergesExistingFlagOnFreshCall(): void {
		// Verifies that flag merging (previously $this->callFlag |= $callFlag in Room)
		// is preserved after moving to $callFlag |= $oldCallFlag in RoomService.
		$since = new \DateTime();
		$room = $this->createMock(Room::class);
		$room->method('getActiveSince')->willReturn(null);
		$room->method('getCallFlag')->willReturn(Participant::FLAG_IN_CALL);
		$room->method('getId')->willReturn(0);
		$room->expects($this->once())->method('setActiveSince')->with($since);
		$room->expects($this->once())->method('setCallFlag')
			->with(Participant::FLAG_IN_CALL | Participant::FLAG_WITH_VIDEO);

		$this->service->setActiveSince($room, null, $since, Participant::FLAG_WITH_VIDEO, false);
	}
}
