<?php

declare(strict_types=1);
/**
 * SPDX-FileCopyrightText: 2020 Nextcloud GmbH and Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\Talk\Tests\php\Chat\SystemMessage;

use OCA\Talk\Chat\ChatManager;
use OCA\Talk\Chat\MessageParser;
use OCA\Talk\Chat\SystemMessage\Listener;
use OCA\Talk\Events\AAttendeeRemovedEvent;
use OCA\Talk\Events\AParticipantModifiedEvent;
use OCA\Talk\Events\ARoomModifiedEvent;
use OCA\Talk\Events\AttendeeRemovedEvent;
use OCA\Talk\Events\AttendeesAddedEvent;
use OCA\Talk\Events\AttendeesRemovedEvent;
use OCA\Talk\Events\BeforeDuplicateShareSentEvent;
use OCA\Talk\Events\ParticipantModifiedEvent;
use OCA\Talk\Events\RoomCreatedEvent;
use OCA\Talk\Events\RoomModifiedEvent;
use OCA\Talk\Import\ImportedShares;
use OCA\Talk\Manager;
use OCA\Talk\Model\Attendee;
use OCA\Talk\Participant;
use OCA\Talk\Room;
use OCA\Talk\Service\ParticipantService;
use OCA\Talk\Service\PrivateReplyService;
use OCA\Talk\Service\ThreadService;
use OCA\Talk\TalkSession;
use OCP\AppFramework\Utility\ITimeFactory;
use OCP\Comments\IComment;
use OCP\EventDispatcher\IEventDispatcher;
use OCP\Files\Node;
use OCP\IL10N;
use OCP\IRequest;
use OCP\ISession;
use OCP\IUser;
use OCP\IUserSession;
use OCP\Share\Events\ShareCreatedEvent;
use OCP\Share\IShare;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\MockObject\MockObject;
use Psr\Log\LoggerInterface;
use Test\TestCase;

#[Group('DB')]
class ListenerTest extends TestCase {
	public const DUMMY_REFERENCE_ID = 'DUMMY_REFERENCE_ID';

	protected IRequest&MockObject $request;
	protected ChatManager&MockObject $chatManager;
	protected IUserSession&MockObject $userSession;
	protected ISession&MockObject $session;
	protected TalkSession&MockObject $talkSession;
	protected ITimeFactory&MockObject $timeFactory;
	protected IEventDispatcher&MockObject $eventDispatcher;
	protected Manager&MockObject $manager;
	protected ParticipantService&MockObject $participantService;
	protected MessageParser&MockObject $messageParser;
	protected ThreadService&MockObject $threadService;
	protected PrivateReplyService&MockObject $privateReplyService;
	protected ImportedShares&MockObject $importedShares;
	protected LoggerInterface&MockObject $logger;
	protected ?array $handlers = null;
	protected ?\DateTime $dummyTime = null;
	protected ?Listener $listener = null;

	protected function setUp(): void {
		parent::setUp();

		$this->request = $this->createMock(IRequest::class);
		$this->request->expects($this->any())
			->method('getParam')
			->with('referenceId')
			->willReturn(self::DUMMY_REFERENCE_ID);

		$this->dummyTime = new \DateTime();

		$this->chatManager = $this->createMock(ChatManager::class);
		$this->session = $this->createMock(ISession::class);
		$this->userSession = $this->createMock(IUserSession::class);
		$this->talkSession = $this->createMock(TalkSession::class);
		$this->timeFactory = $this->createMock(ITimeFactory::class);
		$this->timeFactory->method('getDateTime')->willReturn($this->dummyTime);
		$this->eventDispatcher = $this->createMock(IEventDispatcher::class);
		$this->manager = $this->createMock(Manager::class);
		$this->participantService = $this->createMock(ParticipantService::class);
		$this->messageParser = $this->createMock(MessageParser::class);
		$this->threadService = $this->createMock(ThreadService::class);
		$this->privateReplyService = $this->createMock(PrivateReplyService::class);
		$this->importedShares = $this->createMock(ImportedShares::class);
		$this->logger = $this->createMock(LoggerInterface::class);
		$l = $this->createMock(IL10N::class);
		$l->expects($this->any())
			->method('t')
			->willReturnCallback(fn ($string, $args) => vsprintf($string, $args));

		$this->handlers = [];

		$this->eventDispatcher->method('addListener')
			->willReturnCallback(function ($eventName, $handler): void {
				$this->handlers[$eventName] ??= [];
				$this->handlers[$eventName][] = $handler;
			});

		$this->listener = new Listener(
			$this->request,
			$this->chatManager,
			$this->talkSession,
			$this->session,
			$this->userSession,
			$this->timeFactory,
			$this->manager,
			$this->participantService,
			$this->messageParser,
			$this->threadService,
			$this->privateReplyService,
			$this->importedShares,
			$l,
			$this->logger,
		);
	}

	private function dispatch(string $eventName, $event): void {
		$handlers = $this->handlers[$eventName];
		$this->assertCount(1, $handlers);

		$handlers[0]($event);
	}

	private function mockLoggedInUser($userId): IUser {
		$user = $this->createMock(IUser::class);
		$user->method('getUID')->willReturn($userId);
		$this->userSession
			->method('getUser')
			->willReturn($user);

		return $user;
	}

	public function testConversationCreated(): void {
		$room = $this->createMock(Room::class);
		$room->method('getType')->willReturn(Room::TYPE_GROUP);
		$this->chatManager->expects(self::once())
			->method('addSystemMessage')
			->with($room, null, self::anything(), self::anything(), json_encode(['message' => 'conversation_created', 'parameters' => []]));

		$this->listener->handle(new RoomCreatedEvent($room));
	}

	public static function dataMirroredRoomState(): array {
		return [
			'created' => ['created'],
			'users added' => ['added'],
			'user removed' => ['removed'],
			'users removed' => ['removedMany'],
			'avatar' => [ARoomModifiedEvent::PROPERTY_AVATAR],
			'description' => [ARoomModifiedEvent::PROPERTY_DESCRIPTION],
			'name' => [ARoomModifiedEvent::PROPERTY_NAME],
			'read-only' => [ARoomModifiedEvent::PROPERTY_READ_ONLY],
			'promoted' => ['promoted'],
		];
	}

	#[DataProvider('dataMirroredRoomState')]
	public function testMirroredMatrixRoomGetsNoRoomStateMessages(string $change): void {
		$room = $this->createMock(Room::class);
		$room->method('getType')->willReturn(Room::TYPE_GROUP);
		$room->method('getObjectType')->willReturn(Room::OBJECT_TYPE_MATRIX);
		$attendee = Attendee::fromParams(['actorType' => Attendee::ACTOR_USERS, 'actorId' => 'alice', 'participantType' => Participant::USER]);
		$participant = $this->createMock(Participant::class);
		$participant->method('getAttendee')->willReturn($attendee);
		$event = match ($change) {
			'created' => new RoomCreatedEvent($room),
			'added' => new AttendeesAddedEvent($room, [$attendee]),
			'removed' => new AttendeeRemovedEvent($room, $attendee, AAttendeeRemovedEvent::REASON_REMOVED, []),
			'removedMany' => new AttendeesRemovedEvent($room, [Attendee::fromParams(['actorType' => Attendee::ACTOR_GROUPS, 'actorId' => 'admin'])]),
			'promoted' => new ParticipantModifiedEvent($room, $participant, AParticipantModifiedEvent::PROPERTY_TYPE, Participant::MODERATOR, Participant::USER),
			default => new RoomModifiedEvent($room, $change, 'new', 'old'),
		};
		$this->chatManager->expects(self::never())->method('addSystemMessage');

		$this->listener->handle($event);
	}

	public function testMirroredMatrixRoomKeepsMessagesOfTalkSettings(): void {
		$room = $this->createMock(Room::class);
		$room->method('getType')->willReturn(Room::TYPE_GROUP);
		$room->method('getObjectType')->willReturn(Room::OBJECT_TYPE_MATRIX);
		$this->chatManager->expects(self::once())
			->method('addSystemMessage')
			->with($room, null, self::anything(), self::anything(), json_encode(['message' => 'listable_users', 'parameters' => []]));

		$this->listener->handle(new RoomModifiedEvent($room, ARoomModifiedEvent::PROPERTY_LISTABLE, Room::LISTABLE_USERS, Room::LISTABLE_NONE));
	}

	public function testAfterUsersAddOneToOne(): void {
		$room = $this->createMock(Room::class);
		$room->expects($this->any())
			->method('getType')
			->willReturn(Room::TYPE_ONE_TO_ONE);

		$participants = [[
			'actorType' => 'users',
			'actorId' => 'alice_actor',
			'participantType' => Participant::USER,
		]];
		$attendees = array_map(Attendee::fromParams(...), $participants);
		$event = new AttendeesAddedEvent($room, $attendees);

		$this->chatManager->expects($this->never())
			->method('addSystemMessage');

		self::invokePrivate($this->listener, 'handle', [$event]);
	}

	public static function dataRoomTypes(): array {
		$expectedMessages = [
			[
				'actorType' => 'users',
				'actorId' => 'alice_actor',
				'message' => ['message' => 'user_added', 'parameters' => ['user' => 'alice_actor']],
			],
			[
				'actorType' => 'users',
				'actorId' => 'alice_actor',
				'message' => ['message' => 'user_added', 'parameters' => ['user' => 'bob']],
			],
			[
				'actorType' => 'users',
				'actorId' => 'alice_actor',
				'message' => ['message' => 'user_added', 'parameters' => ['user' => 'carmen']],
			],
			[
				'actorType' => 'users',
				'actorId' => 'alice_actor',
				'message' => ['message' => 'user_added', 'parameters' => ['user' => 'delta']],
			],
		];

		$allParticipants = [
			// guest will be ignored
			[
				'actorType' => 'guests'
			],
			// alice_actor adding self to listed channel
			[
				'actorType' => 'users',
				'actorId' => 'alice_actor',
				'participantType' => Participant::USER,
			],
			// alice_actor added bob
			[
				'actorType' => 'users',
				'actorId' => 'bob',
				'participantType' => Participant::USER,
			],
			// empty participant type
			[
				'actorType' => 'users',
				'actorId' => 'carmen',
			],
			// alice_actor adding self-joined mode
			[
				'actorType' => 'users',
				'actorId' => 'delta',
				'participantType' => Participant::USER_SELF_JOINED,
			],
		];

		return [
			[Room::TYPE_GROUP, '', $allParticipants, $expectedMessages],
			[Room::TYPE_PUBLIC, '', $allParticipants, $expectedMessages],
			[Room::TYPE_ONE_TO_ONE, '', $allParticipants, []],
			[Room::TYPE_GROUP, 'file', $allParticipants, $expectedMessages],
			[Room::TYPE_PUBLIC, 'file', $allParticipants, $expectedMessages],
		];
	}

	#[DataProvider('dataRoomTypes')]
	public function testAfterUsersAdd(int $roomType, string $objectType, array $participants, array $expectedMessages): void {
		$this->mockLoggedInUser('alice_actor');

		$room = $this->createMock(Room::class);
		$room->method('getType')->willReturn($roomType);
		$room->method('getObjectType')->willReturn($objectType);

		$attendees = array_map(Attendee::fromParams(...), $participants);

		// TODO: add all cases
		$event = new AttendeesAddedEvent($room, $attendees);

		$consecutive = [];
		foreach ($expectedMessages as $expectedMessage) {
			$consecutive[] = [
				$room,
				null,
				$expectedMessage['actorType'],
				$expectedMessage['actorId'],
				json_encode($expectedMessage['message']),
				$this->dummyTime,
				false,
				self::DUMMY_REFERENCE_ID,
				null,
				false,
				false,
				0,
			];
		}
		if (!empty($consecutive)) {
			$i = 0;
			$this->chatManager->expects($this->exactly(count($consecutive)))
				->method('addSystemMessage')
				->willReturnCallback(function () use ($consecutive, &$i) {
					$this->assertArrayHasKey($i, $consecutive);
					$this->assertSame($consecutive[$i], func_get_args());
					$i++;
					return $this->createMock(IComment::class);
				});
		} else {
			$this->chatManager->expects($this->never())
				->method('addSystemMessage');
		}

		self::invokePrivate($this->listener, 'handle', [$event]);
	}

	public static function dataParticipantTypeChange(): array {
		return [
			[
				Attendee::ACTOR_GROUPS,
				Participant::USER,
				Participant::MODERATOR,
				[],
			],
			[
				Attendee::ACTOR_USERS,
				Participant::USER,
				Participant::MODERATOR,
				[['message' => 'moderator_promoted', 'parameters' => ['user' => 'bob_participant']]],
			],
			[
				Attendee::ACTOR_USERS,
				Participant::MODERATOR,
				Participant::USER,
				[['message' => 'moderator_demoted', 'parameters' => ['user' => 'bob_participant']]],
			],
			[
				Attendee::ACTOR_GUESTS,
				Participant::GUEST,
				Participant::GUEST_MODERATOR,
				[['message' => 'guest_moderator_promoted', 'parameters' => ['type' => 'guests', 'id' => 'bob_participant']]],
			],
			[
				Attendee::ACTOR_GUESTS,
				Participant::GUEST_MODERATOR,
				Participant::GUEST,
				[['message' => 'guest_moderator_demoted', 'parameters' => ['type' => 'guests', 'id' => 'bob_participant']]],
			],
			[
				Attendee::ACTOR_EMAILS,
				Participant::GUEST,
				Participant::GUEST_MODERATOR,
				[['message' => 'guest_moderator_promoted', 'parameters' => ['type' => 'emails', 'id' => 'bob_participant']]],
			],
			[
				Attendee::ACTOR_EMAILS,
				Participant::GUEST_MODERATOR,
				Participant::GUEST,
				[['message' => 'guest_moderator_demoted', 'parameters' => ['type' => 'emails', 'id' => 'bob_participant']]],
			],
			[
				Attendee::ACTOR_USERS,
				Participant::USER_SELF_JOINED,
				Participant::USER,
				[['message' => 'user_added', 'parameters' => ['user' => 'bob_participant']]],
			],
			[
				Attendee::ACTOR_USERS,
				Participant::USER,
				Participant::OWNER,
				[['message' => 'owner_promoted', 'parameters' => ['user' => 'bob_participant']]],
			],
			[
				Attendee::ACTOR_USERS,
				Participant::MODERATOR,
				Participant::OWNER,
				[['message' => 'owner_promoted', 'parameters' => ['user' => 'bob_participant']]],
			],
			[
				Attendee::ACTOR_USERS,
				Participant::OWNER,
				Participant::MODERATOR,
				[['message' => 'owner_demoted', 'parameters' => ['user' => 'bob_participant']]],
			],
			[
				Attendee::ACTOR_USERS,
				Participant::OWNER,
				Participant::USER,
				[['message' => 'owner_demoted', 'parameters' => ['user' => 'bob_participant']]],
			],
		];
	}

	#[DataProvider('dataParticipantTypeChange')]
	public function testAfterParticipantTypeSet(string $actorType, int $oldParticipantType, int $newParticipantType, array $expectedMessages): void {
		$this->mockLoggedInUser('alice_actor');

		$room = $this->createMock(Room::class);
		$room->method('getType')->willReturn(Room::TYPE_GROUP);

		$attendee = new Attendee();
		$attendee->setActorId('bob_participant');
		$attendee->setActorType($actorType);

		$participant = $this->createMock(Participant::class);
		$participant->method('getAttendee')->willReturn($attendee);

		$event = new ParticipantModifiedEvent($room, $participant, AParticipantModifiedEvent::PROPERTY_TYPE, $newParticipantType, $oldParticipantType);

		foreach ($expectedMessages as $expectedMessage) {
			$consecutive[] = [
				$room,
				null,
				Attendee::ACTOR_USERS,
				'alice_actor',
				json_encode($expectedMessage),
				$this->dummyTime,
				false,
				self::DUMMY_REFERENCE_ID,
				null,
				false,
				false,
				0,
			];
		}
		if (isset($consecutive)) {
			$i = 0;
			$this->chatManager->expects($this->exactly(count($consecutive)))
				->method('addSystemMessage')
				->willReturnCallback(function () use ($consecutive, &$i) {
					$this->assertArrayHasKey($i, $consecutive);
					$this->assertSame($consecutive[$i], func_get_args());
					$i++;
					return $this->createMock(IComment::class);
				});
		} else {
			$this->chatManager->expects($this->never())
				->method('addSystemMessage');
		}

		self::invokePrivate($this->listener, 'handle', [$event]);
	}

	public static function dataCallRecordingChange(): array {
		return [
			[
				Room::RECORDING_VIDEO_STARTING,
				Room::RECORDING_NONE,
				null,
				null,
				null,
			],
			[
				Room::RECORDING_VIDEO_STARTING,
				Room::RECORDING_NONE,
				Attendee::ACTOR_USERS,
				'alice',
				null,
			],
			[
				Room::RECORDING_VIDEO,
				Room::RECORDING_VIDEO_STARTING,
				null,
				null,
				['message' => 'recording_started', 'parameters' => []],
			],
			[
				Room::RECORDING_VIDEO,
				Room::RECORDING_VIDEO_STARTING,
				Attendee::ACTOR_USERS,
				'alice',
				['message' => 'recording_started', 'parameters' => []],
			],
			[
				Room::RECORDING_VIDEO,
				Room::RECORDING_NONE,
				null,
				null,
				['message' => 'recording_started', 'parameters' => []],
			],
			[
				Room::RECORDING_VIDEO,
				Room::RECORDING_NONE,
				Attendee::ACTOR_USERS,
				'alice',
				['message' => 'recording_started', 'parameters' => []],
			],
			[
				Room::RECORDING_AUDIO_STARTING,
				Room::RECORDING_NONE,
				null,
				null,
				null,
			],
			[
				Room::RECORDING_AUDIO_STARTING,
				Room::RECORDING_NONE,
				Attendee::ACTOR_USERS,
				'alice',
				null,
			],
			[
				Room::RECORDING_AUDIO,
				Room::RECORDING_AUDIO_STARTING,
				null,
				null,
				['message' => 'audio_recording_started', 'parameters' => []],
			],
			[
				Room::RECORDING_AUDIO,
				Room::RECORDING_AUDIO_STARTING,
				Attendee::ACTOR_USERS,
				'alice',
				['message' => 'audio_recording_started', 'parameters' => []],
			],
			[
				Room::RECORDING_AUDIO,
				Room::RECORDING_NONE,
				null,
				null,
				['message' => 'audio_recording_started', 'parameters' => []],
			],
			[
				Room::RECORDING_AUDIO,
				Room::RECORDING_NONE,
				Attendee::ACTOR_USERS,
				'alice',
				['message' => 'audio_recording_started', 'parameters' => []],
			],
			[
				Room::RECORDING_NONE,
				Room::RECORDING_VIDEO_STARTING,
				null,
				null,
				null,
			],
			[
				Room::RECORDING_NONE,
				Room::RECORDING_VIDEO_STARTING,
				Attendee::ACTOR_USERS,
				'bob',
				null,
			],
			[
				Room::RECORDING_NONE,
				Room::RECORDING_VIDEO,
				null,
				null,
				null,
			],
			[
				Room::RECORDING_NONE,
				Room::RECORDING_VIDEO,
				Attendee::ACTOR_USERS,
				'bob',
				['message' => 'recording_stopped', 'parameters' => []],
			],
			[
				Room::RECORDING_NONE,
				Room::RECORDING_AUDIO_STARTING,
				null,
				null,
				null,
			],
			[
				Room::RECORDING_NONE,
				Room::RECORDING_AUDIO_STARTING,
				Attendee::ACTOR_USERS,
				'bob',
				null,
			],
			[
				Room::RECORDING_NONE,
				Room::RECORDING_AUDIO,
				null,
				null,
				null,
			],
			[
				Room::RECORDING_NONE,
				Room::RECORDING_AUDIO,
				Attendee::ACTOR_USERS,
				'bob',
				['message' => 'audio_recording_stopped', 'parameters' => []],
			],
			[
				Room::RECORDING_FAILED,
				Room::RECORDING_VIDEO_STARTING,
				null,
				null,
				null,
			],
			[
				Room::RECORDING_FAILED,
				Room::RECORDING_AUDIO_STARTING,
				null,
				null,
				null,
			],
			[
				Room::RECORDING_FAILED,
				Room::RECORDING_VIDEO,
				null,
				null,
				['message' => 'recording_failed', 'parameters' => []],
			],
			[
				Room::RECORDING_FAILED,
				Room::RECORDING_AUDIO,
				null,
				null,
				['message' => 'recording_failed', 'parameters' => []],
			],
			[
				Room::RECORDING_VIDEO_STARTING,
				Room::RECORDING_FAILED,
				null,
				null,
				null,
			],
			[
				Room::RECORDING_VIDEO_STARTING,
				Room::RECORDING_FAILED,
				Attendee::ACTOR_USERS,
				'alice',
				null,
			],
			[
				Room::RECORDING_VIDEO,
				Room::RECORDING_FAILED,
				null,
				null,
				['message' => 'recording_started', 'parameters' => []],
			],
			[
				Room::RECORDING_VIDEO,
				Room::RECORDING_FAILED,
				Attendee::ACTOR_USERS,
				'alice',
				['message' => 'recording_started', 'parameters' => []],
			],
			[
				Room::RECORDING_AUDIO_STARTING,
				Room::RECORDING_FAILED,
				null,
				null,
				null,
			],
			[
				Room::RECORDING_AUDIO_STARTING,
				Room::RECORDING_FAILED,
				Attendee::ACTOR_USERS,
				'alice',
				null,
			],
			[
				Room::RECORDING_AUDIO,
				Room::RECORDING_FAILED,
				null,
				null,
				['message' => 'audio_recording_started', 'parameters' => []],
			],
			[
				Room::RECORDING_AUDIO,
				Room::RECORDING_FAILED,
				Attendee::ACTOR_USERS,
				'alice',
				['message' => 'audio_recording_started', 'parameters' => []],
			],
		];
	}

	#[DataProvider('dataCallRecordingChange')]
	public function testAfterCallRecordingSet(int $newStatus, int $oldStatus, ?string $actorType, ?string $actorId, ?array $expectedMessage): void {
		$this->mockLoggedInUser('logged_in_user');

		$room = $this->createMock(Room::class);
		$room->expects($this->any())
			->method('getType')
			->willReturn(Room::TYPE_PUBLIC);

		if ($actorType !== null && $actorId !== null) {
			$attendee = new Attendee();
			$attendee->setActorType($actorType);
			$attendee->setActorId($actorId);

			$participant = $this->createMock(Participant::class);
			$participant->method('getAttendee')->willReturn($attendee);

			$expectedActorType = $actorType;
			$expectedActorId = $actorId;
		} else {
			$participant = null;

			$expectedActorType = Attendee::ACTOR_USERS;
			$expectedActorId = 'logged_in_user';
		}

		$event = new RoomModifiedEvent($room, ARoomModifiedEvent::PROPERTY_CALL_RECORDING, $newStatus, $oldStatus, $participant);

		if ($expectedMessage !== null) {
			$this->chatManager->expects($this->once())
				->method('addSystemMessage')
				->with(
					$room,
					$participant,
					$expectedActorType,
					$expectedActorId,
					json_encode($expectedMessage),
					$this->dummyTime,
					false,
					self::DUMMY_REFERENCE_ID,
					null,
					false
				);
		} else {
			$this->chatManager->expects($this->never())
				->method('addSystemMessage');
		}

		self::invokePrivate($this->listener, 'handle', [$event]);
	}

	// -------------------------------------------------------------------------
	// handle() — file share notification routing (ShareCreatedEvent path)
	// -------------------------------------------------------------------------

	/**
	 * Build a Listener whose request mock returns the given route for _route
	 * and DUMMY_REFERENCE_ID for referenceId (matching setUp behaviour).
	 */
	private function makeListenerWithRoute(string $route, string $talkMetaData = ''): Listener {
		$request = $this->createMock(IRequest::class);
		$request->method('getParam')->willReturnMap([
			['_route', null, $route],
			['referenceId', null, self::DUMMY_REFERENCE_ID],
			['talkMetaData', null, $talkMetaData],
		]);

		$l = $this->createMock(IL10N::class);
		$l->method('t')->willReturnCallback(fn ($s, $a) => vsprintf($s, $a));

		return new Listener(
			$request,
			$this->chatManager,
			$this->talkSession,
			$this->session,
			$this->userSession,
			$this->timeFactory,
			$this->manager,
			$this->participantService,
			$this->messageParser,
			$this->threadService,
			$this->privateReplyService,
			$this->importedShares,
			$l,
			$this->logger,
		);
	}

	private function makeShareMock(int $shareType, string $sharedWith, string $mimeType = 'image/png'): IShare&MockObject {
		$node = $this->createMock(Node::class);
		$node->method('getMimeType')->willReturn($mimeType);

		$share = $this->createMock(IShare::class);
		$share->method('getShareType')->willReturn($shareType);
		$share->method('getSharedWith')->willReturn($sharedWith);
		$share->method('getNode')->willReturn($node);
		$share->method('getId')->willReturn('42');
		return $share;
	}

	public function testFixMimeTypeSkippedForAttachmentRoute(): void {
		$share = $this->makeShareMock(IShare::TYPE_ROOM, 'roomtoken');
		$room = $this->createStub(Room::class);
		$this->manager->method('getRoomByToken')->with('roomtoken')->willReturn($room);

		// ensureOneToOneRoomIsFilled runs for post (attendees must be persisted),
		// but not for probe (the actual message post will do it later).
		$this->participantService->expects($this->once())->method('ensureOneToOneRoomIsFilled')->with($room);
		$this->chatManager->expects($this->never())->method('addSystemMessage');

		$listener = $this->makeListenerWithRoute('ocs.spreed.chat.postattachmenttoroom');
		self::invokePrivate($listener, 'handle', [new ShareCreatedEvent($share)]);
	}

	public function testFixMimeTypeSkippedForProbeRoute(): void {
		$share = $this->makeShareMock(IShare::TYPE_ROOM, 'roomtoken');

		// Probe returns before getRoomByToken — ensureOneToOneRoomIsFilled must NOT run.
		$this->manager->expects($this->never())->method('getRoomByToken');
		$this->participantService->expects($this->never())->method('ensureOneToOneRoomIsFilled');
		$this->chatManager->expects($this->never())->method('addSystemMessage');

		$listener = $this->makeListenerWithRoute('ocs.spreed.chat.probeattachmentfolder');
		self::invokePrivate($listener, 'handle', [new ShareCreatedEvent($share)]);
	}

	public function testFixMimeTypeSkippedForShareToChatRoute(): void {
		$share = $this->makeShareMock(IShare::TYPE_ROOM, 'roomtoken');

		// sharetochat returns before getRoomByToken is reached
		$this->manager->expects($this->never())->method('getRoomByToken');
		$this->chatManager->expects($this->never())->method('addSystemMessage');

		$listener = $this->makeListenerWithRoute('ocs.spreed.recording.sharetochat');
		self::invokePrivate($listener, 'handle', [new ShareCreatedEvent($share)]);
	}

	public function testFixMimeTypeSkippedForNonRoomShare(): void {
		$share = $this->makeShareMock(IShare::TYPE_USER, 'alice');

		$this->chatManager->expects($this->never())->method('addSystemMessage');

		$listener = $this->makeListenerWithRoute('');
		self::invokePrivate($listener, 'handle', [new ShareCreatedEvent($share)]);
	}

	public function testFixMimeTypeTriggersForRegularFileShare(): void {
		$share = $this->makeShareMock(IShare::TYPE_ROOM, 'roomtoken', 'image/png');
		$room = $this->createStub(Room::class);
		$this->manager->method('getRoomByToken')->with('roomtoken')->willReturn($room);
		$this->mockLoggedInUser('alice');
		$participant = new Participant($room, Attendee::fromRow(['actor_type' => Attendee::ACTOR_USERS, 'actor_id' => 'alice']), null);
		$this->participantService->method('getParticipant')->with($room, 'alice')->willReturn($participant);

		$this->chatManager->expects($this->once())->method('addSystemMessage')->with($room, $participant, Attendee::ACTOR_USERS, 'alice');

		$listener = $this->makeListenerWithRoute('ocs.spreed.filesintegration.getroombyfileid');
		self::invokePrivate($listener, 'handle', [new ShareCreatedEvent($share)]);
	}

	/**
	 * Regression: before the fix, folder shares via any route were silenced.
	 * Now only the attachment-endpoint route is silenced; regular folder shares
	 * (e.g. a user sharing their Documents folder to a room) must still post a
	 * file_shared system message.
	 */
	public function testFixMimeTypeTriggersForRegularFolderShare(): void {
		$share = $this->makeShareMock(IShare::TYPE_ROOM, 'roomtoken', 'httpd/unix-directory');
		$room = $this->createStub(Room::class);
		$this->manager->method('getRoomByToken')->with('roomtoken')->willReturn($room);
		$this->mockLoggedInUser('alice');
		$participant = new Participant($room, Attendee::fromRow(['actor_type' => Attendee::ACTOR_USERS, 'actor_id' => 'alice']), null);
		$this->participantService->method('getParticipant')->with($room, 'alice')->willReturn($participant);

		$this->chatManager->expects($this->once())->method('addSystemMessage')->with($room, $participant, Attendee::ACTOR_USERS, 'alice');

		$listener = $this->makeListenerWithRoute('ocs.spreed.filesintegration.getroombyfileid');
		self::invokePrivate($listener, 'handle', [new ShareCreatedEvent($share)]);
	}

	public function testFixMimeTypeSkippedForAttachmentRouteWithDuplicateEvent(): void {
		$share = $this->makeShareMock(IShare::TYPE_ROOM, 'roomtoken');
		$room = $this->createStub(Room::class);
		$this->manager->method('getRoomByToken')->with('roomtoken')->willReturn($room);

		$this->participantService->expects($this->once())->method('ensureOneToOneRoomIsFilled')->with($room);
		$this->chatManager->expects($this->never())->method('addSystemMessage');

		$listener = $this->makeListenerWithRoute('ocs.spreed.chat.postattachmenttoroom');
		self::invokePrivate($listener, 'handle', [new BeforeDuplicateShareSentEvent($share)]);
	}

	public function testFileShareWithPrivateReply(): void {
		$share = $this->makeShareMock(IShare::TYPE_ROOM, 'roomtoken', 'audio/mpeg');
		$room = $this->createStub(Room::class);
		$this->manager->method('getRoomByToken')->with('roomtoken')->willReturn($room);
		$this->mockLoggedInUser('alice');
		$participant = new Participant($room, Attendee::fromRow(['actor_type' => Attendee::ACTOR_USERS, 'actor_id' => 'alice']), null);
		$this->participantService->method('getParticipant')->with($room, 'alice')->willReturn($participant);

		$parent = $this->createMock(IComment::class);
		$this->privateReplyService->expects($this->once())
			->method('createParent')
			->with($room, $participant, 23, 'sourcetoken', Attendee::ACTOR_USERS, 'alice')
			->willReturn($parent);
		$this->chatManager->expects($this->never())->method('getParentComment');

		$this->chatManager->expects($this->once())
			->method('addSystemMessage')
			->with(
				$room, $participant, Attendee::ACTOR_USERS, 'alice',
				json_encode(['message' => 'file_shared', 'parameters' => ['share' => '42', 'metaData' => ['messageType' => 'voice-message', 'mimeType' => 'audio/mpeg']]]),
				$this->dummyTime, true, self::DUMMY_REFERENCE_ID, $parent,
			)
			->willReturn($this->createMock(IComment::class));

		$listener = $this->makeListenerWithRoute('', json_encode(['messageType' => 'voice-message', 'replyTo' => 23, 'replyToToken' => 'sourcetoken']));
		self::invokePrivate($listener, 'handle', [new ShareCreatedEvent($share)]);
	}

	public function testFileShareWithInvalidPrivateReply(): void {
		$share = $this->makeShareMock(IShare::TYPE_ROOM, 'roomtoken');
		$room = $this->createStub(Room::class);
		$this->manager->method('getRoomByToken')->with('roomtoken')->willReturn($room);
		$this->mockLoggedInUser('alice');
		$participant = new Participant($room, Attendee::fromRow(['actor_type' => Attendee::ACTOR_USERS, 'actor_id' => 'alice']), null);
		$this->participantService->method('getParticipant')->with($room, 'alice')->willReturn($participant);

		$this->privateReplyService->method('createParent')
			->willThrowException(new \DomainException('reply-to'));
		$this->chatManager->expects($this->never())->method('getParentComment');

		$this->chatManager->expects($this->once())
			->method('addSystemMessage')
			->with(
				$room, $participant, Attendee::ACTOR_USERS, 'alice',
				json_encode(['message' => 'file_shared', 'parameters' => ['share' => '42', 'metaData' => ['mimeType' => 'image/png']]]),
				$this->dummyTime, true, self::DUMMY_REFERENCE_ID, null,
			)
			->willReturn($this->createMock(IComment::class));

		$listener = $this->makeListenerWithRoute('', json_encode(['replyTo' => 23, 'replyToToken' => 'sourcetoken']));
		self::invokePrivate($listener, 'handle', [new ShareCreatedEvent($share)]);
	}
}
