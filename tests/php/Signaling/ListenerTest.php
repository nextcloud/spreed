<?php

declare(strict_types=1);
/**
 * SPDX-FileCopyrightText: 2018 Nextcloud GmbH and Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\Talk\Tests\php\Signaling;

use OCA\Talk\Chat\ChatManager;
use OCA\Talk\Chat\MessageParser;
use OCA\Talk\Config;
use OCA\Talk\Events\ARoomModifiedEvent;
use OCA\Talk\Events\AttendeesAddedEvent;
use OCA\Talk\Events\BeforeRoomDeletedEvent;
use OCA\Talk\Events\ChatMessageSentEvent;
use OCA\Talk\Events\GuestsCleanedUpEvent;
use OCA\Talk\Events\LobbyModifiedEvent;
use OCA\Talk\Events\ReactionAddedEvent;
use OCA\Talk\Events\ReactionRemovedEvent;
use OCA\Talk\Events\RoomModifiedEvent;
use OCA\Talk\Events\SystemMessageSentEvent;
use OCA\Talk\Events\SystemMessagesMultipleSentEvent;
use OCA\Talk\Manager;
use OCA\Talk\Model\Attendee;
use OCA\Talk\Model\Message;
use OCA\Talk\Model\Poll;
use OCA\Talk\Model\PollMapper;
use OCA\Talk\Model\Thread;
use OCA\Talk\Model\Vote;
use OCA\Talk\Model\VoteMapper;
use OCA\Talk\Room;
use OCA\Talk\Service\ParticipantService;
use OCA\Talk\Service\PollService;
use OCA\Talk\Service\SessionService;
use OCA\Talk\Service\ThreadService;
use OCA\Talk\Signaling\BackendNotifier;
use OCA\Talk\Signaling\Listener;
use OCA\Talk\Signaling\Messages;
use OCA\Talk\Webinary;
use OCP\AppFramework\Db\DoesNotExistException;
use OCP\AppFramework\Utility\ITimeFactory;
use OCP\Comments\IComment;
use OCP\IDBConnection;
use OCP\IL10N;
use OCP\L10N\IFactory;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\MockObject\MockObject;
use Test\TestCase;

#[Group('DB')]
class ListenerTest extends TestCase {
	protected BackendNotifier&MockObject $backendNotifier;
	protected Manager&MockObject $manager;
	protected ParticipantService&MockObject $participantService;
	protected SessionService&MockObject $sessionService;
	protected ITimeFactory&MockObject $timeFactory;
	protected ?Listener $listener = null;
	protected MessageParser&MockObject $messageParser;
	protected ThreadService&MockObject $threadService;
	protected IFactory $l10nFactory;
	protected MockObject&PollService $pollService;

	public function setUp(): void {
		parent::setUp();

		$this->backendNotifier = $this->createMock(BackendNotifier::class);
		$this->manager = $this->createMock(Manager::class);
		$this->participantService = $this->createMock(ParticipantService::class);
		$this->sessionService = $this->createMock(SessionService::class);
		$this->timeFactory = $this->createMock(ITimeFactory::class);
		$this->messageParser = $this->createMock(MessageParser::class);
		$this->threadService = $this->createMock(ThreadService::class);
		$this->l10nFactory = $this->createMock(IFactory::class);
		$this->pollService = $this->createMock(PollService::class);

		$this->initializeListener();
	}

	private function initializeListener(): void {
		$this->listener = new Listener(
			$this->createMock(Config::class),
			$this->createMock(Messages::class),
			$this->backendNotifier,
			$this->manager,
			$this->participantService,
			$this->sessionService,
			$this->timeFactory,
			$this->messageParser,
			$this->threadService,
			$this->l10nFactory,
			$this->pollService,
		);
	}

	public static function dataRoomModified(): array {
		return [
			[
				ARoomModifiedEvent::PROPERTY_NAME,
				'Test room',
				'name',
			],
			[
				ARoomModifiedEvent::PROPERTY_DESCRIPTION,
				'The description',
				'',
			],
			[
				ARoomModifiedEvent::PROPERTY_PASSWORD,
				'password',
				null,
			],
			[
				ARoomModifiedEvent::PROPERTY_TYPE,
				Room::TYPE_PUBLIC,
				Room::TYPE_GROUP,
			],
			[
				ARoomModifiedEvent::PROPERTY_READ_ONLY,
				Room::READ_ONLY,
				Room::READ_WRITE,
			],
			[
				ARoomModifiedEvent::PROPERTY_LISTABLE,
				Room::LISTABLE_ALL,
				Room::LISTABLE_NONE,
			],
		];
	}

	#[DataProvider('dataRoomModified')]
	public function testRoomModified(string $property, mixed $newValue, mixed $oldValue): void {
		$room = $this->createStub(Room::class);

		$event = new RoomModifiedEvent(
			$room,
			$property,
			$newValue,
			$oldValue,
			null,
		);

		$this->backendNotifier->expects($this->once())
			->method('roomModified')
			->with($room);
		$this->listener->handle($event);
	}

	public function testRecordingStatusChanged(): void {
		$room = $this->createMock(Room::class);
		$room->method('getCallRecording')
			->willReturn(Room::RECORDING_VIDEO);

		$event = new RoomModifiedEvent(
			$room,
			ARoomModifiedEvent::PROPERTY_CALL_RECORDING,
			Room::RECORDING_VIDEO,
			Room::RECORDING_NONE,
			null,
		);

		$this->backendNotifier->expects($this->once())
			->method('sendRoomMessage')
			->with($room, [
				'type' => 'recording',
				'recording' => [
					'status' => Room::RECORDING_VIDEO,
				],
			]);
		$this->listener->handle($event);
	}

	public static function dataRoomLobbyModified(): array {
		return [
			[
				Webinary::LOBBY_NON_MODERATORS,
				Webinary::LOBBY_NONE,
				null,
				true,
			],
			[
				Webinary::LOBBY_NONE,
				Webinary::LOBBY_NON_MODERATORS,
				null,
				false,
			],
			[
				Webinary::LOBBY_NONE,
				Webinary::LOBBY_NON_MODERATORS,
				new \DateTime(),
				false,
			],
		];
	}

	#[DataProvider('dataRoomLobbyModified')]
	public function testRoomLobbyModified(int $newValue, int $oldValue, ?\DateTime $lobbyTimer, bool $timerReached): void {
		$room = $this->createStub(Room::class);

		$event = new LobbyModifiedEvent(
			$room,
			$newValue,
			$oldValue,
			$lobbyTimer,
			$timerReached,
		);

		$this->backendNotifier->expects($this->once())
			->method('roomModified')
			->with($room);
		$this->listener->handle($event);
	}

	public function testRoomLobbyRemoved(): void {
		$room = $this->createStub(Room::class);

		$event = new LobbyModifiedEvent(
			$room,
			Webinary::LOBBY_NONE,
			Webinary::LOBBY_NON_MODERATORS,
			null,
			true,
		);

		$this->backendNotifier->expects($this->once())
			->method('roomModified')
			->with($room);
		$this->listener->handle($event);
	}

	public function testRoomDelete(): void {
		$room = $this->createStub(Room::class);

		$event = new BeforeRoomDeletedEvent(
			$room
		);

		$this->backendNotifier->expects($this->once())
			->method('roomDeleted')
			->with($room);

		$this->listener->handle($event);
	}

	public function testGuestsCleanedUpEvent(): void {
		$room = $this->createStub(Room::class);

		$event = new GuestsCleanedUpEvent(
			$room
		);

		$this->backendNotifier->expects($this->once())
			->method('participantsModified')
			->with($room, []);

		$this->listener->handle($event);
	}

	public function testChatMessageInvisibleSentEvent(): void {
		$room = $this->createMock(Room::class);
		$room->method('getId')->willReturn(1);
		$comment = $this->createMock(IComment::class);
		$comment->method('getTopmostParentId')->willReturn(null);
		$comment->method('getVerb')->willReturn(ChatManager::VERB_MESSAGE);
		$comment->method('getId')->willReturn(1);

		$event = new ChatMessageSentEvent(
			$room,
			$comment,
		);

		$this->messageParser->expects($this->once())
			->method('createMessage');
		$this->messageParser->expects($this->once())
			->method('parseMessage');
		$this->l10nFactory->expects($this->once())
			->method('get')
			->willReturn($this->createMock(IL10N::class));

		$this->backendNotifier->expects($this->once())
			->method('sendRoomMessage')
			->with($room, [
				'type' => 'chat',
				'chat' => [
					'refresh' => true,
				],
			]);

		$this->listener->handle($event);
	}

	public function testChatMessageSentEvent(): void {
		$room = $this->createMock(Room::class);
		$room->method('getId')->willReturn(1);
		$comment = $this->createMock(IComment::class);
		$comment->method('getTopmostParentId')->willReturn(null);
		$comment->method('getVerb')->willReturn(ChatManager::VERB_MESSAGE);
		$comment->method('getId')->willReturn(1);
		$message = $this->createConfiguredMock(Message::class, [
			'getVisibility' => true,
			'toArray' => [
				'id' => 123,
			],
			'getMessageId' => 123,
		]);
		$l10n = $this->createStub(IL10N::class);

		$event = new ChatMessageSentEvent(
			$room,
			$comment,
		);

		$this->l10nFactory->expects($this->once())
			->method('get')
			->willReturn($l10n);
		$this->messageParser->expects($this->once())
			->method('createMessage')
			->with($room, null, $comment, $l10n)
			->willReturn($message);
		$this->messageParser->expects($this->once())
			->method('parseMessage')
			->with($message);

		$this->backendNotifier->expects($this->once())
			->method('sendRoomMessage')
			->with($room, [
				'type' => 'chat',
				'chat' => [
					'refresh' => true,
					'comment' => [
						'id' => 123,
						'lastCommonRead' => 0,
					],
				],
			]);

		$this->listener->handle($event);
	}

	public function testChatMessageSentEventWithLobby(): void {
		$room = $this->createMock(Room::class);
		$room->method('getLobbyState')->willReturn(Webinary::LOBBY_NON_MODERATORS);
		$comment = $this->createMock(IComment::class);
		$comment->method('getVerb')->willReturn(ChatManager::VERB_MESSAGE);

		$event = new ChatMessageSentEvent(
			$room,
			$comment,
		);

		$this->messageParser->expects($this->never())
			->method('createMessage');
		$this->backendNotifier->expects($this->once())
			->method('sendRoomMessage')
			->with($room, [
				'type' => 'chat',
				'chat' => [
					'refresh' => true,
				],
			]);

		$this->listener->handle($event);
	}

	public static function pollResultModes(): array {
		return array_map(static fn (int $mode) => [$mode], range(0, 15));
	}

	#[DataProvider('pollResultModes')]
	public function testClosedPollSignalingRespectsAnonymousFlag(int $mode): void {
		$room = $this->createMock(Room::class);
		$room->method('getId')->willReturn(1);
		$comment = $this->createMock(IComment::class);
		$comment->method('getVerb')->willReturn(ChatManager::VERB_SYSTEM);
		$comment->method('getMessage')->willReturn(json_encode(['message' => 'poll_closed', 'parameters' => ['poll' => ['id' => 1]]], JSON_THROW_ON_ERROR));
		$message = $this->createConfiguredMock(Message::class, ['getVisibility' => true, 'toArray' => ['id' => 123]]);
		$this->messageParser->method('createMessage')->willReturn($message);
		$this->l10nFactory->method('get')->willReturn($this->createMock(IL10N::class));
		$poll = new Poll();
		$poll->setId(1);
		$poll->setQuestion('Lunch?');
		$poll->setOptions(['A', 'B']);
		$poll->setVotes('{"0":1}');
		$poll->setStatus(Poll::STATUS_CLOSED);
		$poll->setResultMode($mode);
		$vote = new Vote();
		$vote->setActorType('users');
		$vote->setActorId('alice');
		$vote->setDisplayName('Alice');
		$vote->setOptionId(0);
		$anonymous = ($mode & Poll::MODE_HIDDEN) !== 0;
		$this->pollService = $this->getMockBuilder(PollService::class)->disableOriginalConstructor()->onlyMethods(['getPoll', 'getVotes'])->getMock();
		$this->listener = null;
		$this->pollService->method('getPoll')->willReturn($poll);
		$this->pollService->expects($anonymous ? $this->never() : $this->once())->method('getVotes')->willReturn([$vote]);
		$this->backendNotifier->expects($this->once())->method('sendRoomMessage')->with($room, $this->callback(function (array $data) use ($mode, $anonymous, $vote): bool {
			$this->assertSame($mode, $data['chat']['comment']['poll']['resultMode']);
			$this->assertSame(['option-0' => 1], $data['chat']['comment']['poll']['votes']);
			$this->assertSame(!$anonymous, isset($data['chat']['comment']['poll']['details']));
			if (!$anonymous) {
				$this->assertSame([$vote->asArray()], $data['chat']['comment']['poll']['details']);
			}
			return true;
		}));
		$this->initializeListener();
		$this->listener->handle(new SystemMessageSentEvent($room, $comment, skipLastActivityUpdate: false));
	}

	public static function dataSystemMessageSentEventWithLobby(): array {
		return [
			['message_edited', []],
			['poll_voted', ['poll' => ['id' => 1]]],
			['poll_closed', ['poll' => ['id' => 1]]],
		];
	}

	#[DataProvider('dataSystemMessageSentEventWithLobby')]
	public function testSystemMessageSentEventWithLobby(string $systemMessage, array $parameters): void {
		$room = $this->createMock(Room::class);
		$room->method('getLobbyState')->willReturn(Webinary::LOBBY_NON_MODERATORS);
		$comment = $this->createMock(IComment::class);
		$comment->method('getVerb')->willReturn(ChatManager::VERB_SYSTEM);
		$comment->method('getMessage')->willReturn(json_encode(['message' => $systemMessage, 'parameters' => $parameters]));

		$event = new SystemMessageSentEvent(
			$room,
			$comment,
			skipLastActivityUpdate: false
		);

		$this->messageParser->expects($this->never())
			->method('createMessage');
		$this->pollService->expects($this->never())
			->method('getPoll');
		$this->backendNotifier->expects($this->once())
			->method('sendRoomMessage')
			->with($room, [
				'type' => 'chat',
				'chat' => [
					'refresh' => true,
				],
			]);

		$this->listener->handle($event);
	}

	public static function dataReactionSentEventWithLobby(): array {
		return [
			[ReactionAddedEvent::class],
			[ReactionRemovedEvent::class],
		];
	}

	#[DataProvider('dataReactionSentEventWithLobby')]
	public function testReactionSentEventWithLobby(string $eventClass): void {
		$room = $this->createMock(Room::class);
		$room->method('getLobbyState')->willReturn(Webinary::LOBBY_NON_MODERATORS);
		$comment = $this->createMock(IComment::class);

		$event = new $eventClass(
			$room,
			$comment,
			Attendee::ACTOR_USERS,
			'participant1',
			'Participant 1',
			'👍',
		);

		$this->messageParser->expects($this->never())
			->method('createMessage');
		$this->backendNotifier->expects($this->once())
			->method('sendRoomMessage')
			->with($room, [
				'type' => 'chat',
				'chat' => [
					'refresh' => true,
				],
			]);

		$this->listener->handle($event);
	}

	public function testChatMessageSentWithThreadEvent(): void {
		$room = $this->createMock(Room::class);
		$room->method('getId')->willReturn(1);
		$comment = $this->createMock(IComment::class);
		$comment->method('getTopmostParentId')->willReturn(null);
		$comment->method('getVerb')->willReturn(ChatManager::VERB_MESSAGE);
		$comment->method('getId')->willReturn(1);
		$message = $this->createConfiguredMock(Message::class, [
			'getVisibility' => true,
			'toArray' => [
				'id' => 123,
			],
			'getMessageId' => 123,
		]);

		$l10n = $this->createStub(IL10N::class);
		$thread = $this->createStub(Thread::class);

		$event = new ChatMessageSentEvent(
			$room,
			$comment,
		);

		$this->l10nFactory->expects($this->once())
			->method('get')
			->willReturn($l10n);
		$this->messageParser->expects($this->once())
			->method('createMessage')
			->with($room, null, $comment, $l10n)
			->willReturn($message);
		$this->messageParser->expects($this->once())
			->method('parseMessage')
			->with($message);
		$this->threadService->expects($this->once())
			->method('findByThreadId')
			->willReturn($thread);

		$this->backendNotifier->expects($this->once())
			->method('sendRoomMessage')
			->with($room, [
				'type' => 'chat',
				'chat' => [
					'refresh' => true,
					'comment' => [
						'id' => 123,
						'lastCommonRead' => 0,
					],
				],
			]);

		$this->listener->handle($event);
	}

	public function testSystemMessageSentEvent(): void {
		$room = $this->createStub(Room::class);
		$comment = $this->createMock(IComment::class);
		$comment->method('getVerb')->willReturn(ChatManager::VERB_SYSTEM);
		$comment->method('getMessage')->willReturn(json_encode(['message' => 'test']));

		$event = new SystemMessageSentEvent(
			$room,
			$comment,
			skipLastActivityUpdate: false
		);

		$this->backendNotifier->expects($this->once())
			->method('sendRoomMessage')
			->with($room, [
				'type' => 'chat',
				'chat' => [
					'refresh' => true,
				],
			]);

		$this->listener->handle($event);
	}

	protected function createPollSystemMessageEvent(string $systemMessage, array $parameters, ?Room $room = null): SystemMessageSentEvent {
		if ($room === null) {
			$room = $this->createMock(Room::class);
			$room->method('getId')->willReturn(1);
			$room->method('getLobbyState')->willReturn(Webinary::LOBBY_NONE);
		}
		$comment = $this->createMock(IComment::class);
		$comment->method('getVerb')->willReturn(ChatManager::VERB_SYSTEM);
		$comment->method('getMessage')->willReturn(json_encode(['message' => $systemMessage, 'parameters' => $parameters]));
		$this->l10nFactory->method('get')
			->willReturn($this->createStub(IL10N::class));
		$this->messageParser->method('createMessage')
			->willReturn($this->createConfiguredMock(Message::class, ['getVisibility' => true, 'toArray' => ['id' => 123]]));

		return new SystemMessageSentEvent($room, $comment, skipLastActivityUpdate: false);
	}

	protected function createRealPoll(int $status, int $resultMode = Poll::MODE_PUBLIC, int $numVoters = 2): Poll {
		$poll = new Poll();
		$poll->setId(42);
		$poll->setRoomId(1);
		$poll->setQuestion('Q');
		$poll->setOptions(['A', 'B']);
		$poll->setVotes(json_encode($numVoters === 0 ? [] : [0 => 1, 1 => 1]));
		$poll->setNumVoters($numVoters);
		$poll->setActorType(Attendee::ACTOR_USERS);
		$poll->setActorId('author');
		$poll->setDisplayName('Author');
		$poll->setStatus($status);
		$poll->setResultMode($resultMode);
		$poll->setMaxVotes(0);
		return $poll;
	}

	public static function dataPollSystemMessageSentEvent(): array {
		$pollParameter = ['poll' => ['type' => 'talk-poll', 'id' => 42, 'name' => 'Q']];
		return [
			'closed' => ['poll_closed', $pollParameter, Poll::STATUS_CLOSED],
			'shared' => ['object_shared', ['objectType' => 'talk-poll', 'objectId' => 42], Poll::STATUS_OPEN],
		];
	}

	#[DataProvider('dataPollSystemMessageSentEvent')]
	public function testPollSystemMessageSentEvent(string $systemMessage, array $parameters, int $pollStatus): void {
		$event = $this->createPollSystemMessageEvent($systemMessage, $parameters);

		$poll = new Poll();
		$poll->setStatus($pollStatus);
		$this->pollService->expects($this->once())
			->method('getPoll')
			->with(1, 42)
			->willReturn($poll);
		$this->pollService->expects($this->once())
			->method('renderPoll')
			// Room-wide view: no participant
			->with($poll)
			->willReturn(['id' => 42, 'rendered' => true]);

		$expectedComment = [
			'id' => 123,
			'lastCommonRead' => 0,
			'poll' => ['id' => 42, 'rendered' => true],
		];

		$this->backendNotifier->expects($this->once())
			->method('sendRoomMessage')
			->with($event->getRoom(), [
				'type' => 'chat',
				'chat' => [
					'refresh' => true,
					'comment' => $expectedComment,
				],
			]);

		$this->listener->handle($event);
	}

	public static function dataPollSystemMessageWithoutPollData(): array {
		$pollParameter = ['poll' => ['type' => 'talk-poll', 'id' => 42, 'name' => 'Q']];
		return [
			'voted' => ['poll_voted', $pollParameter],
			'shared non-poll object' => ['object_shared', ['objectType' => 'geo-location', 'objectId' => 'geo:52.5,13.4']],
		];
	}

	#[DataProvider('dataPollSystemMessageWithoutPollData')]
	public function testPollSystemMessageSentEventWithoutPollData(string $systemMessage, array $parameters): void {
		$event = $this->createPollSystemMessageEvent($systemMessage, $parameters);

		$this->pollService->expects($this->never())
			->method('getPoll');
		$this->pollService->expects($this->never())
			->method('renderPoll');

		$this->backendNotifier->expects($this->once())
			->method('sendRoomMessage')
			->with($event->getRoom(), [
				'type' => 'chat',
				'chat' => [
					'refresh' => true,
					'comment' => ['id' => 123, 'lastCommonRead' => 0],
				],
			]);

		$this->listener->handle($event);
	}

	public static function dataPollSystemMessageWithRealPollService(): array {
		$pollParameter = ['poll' => ['type' => 'talk-poll', 'id' => 42, 'name' => 'Q']];
		$sharedParameter = ['objectType' => 'talk-poll', 'objectId' => 42, 'metaData' => ['type' => 'talk-poll', 'id' => 42, 'name' => 'Q']];
		return [
			'voted on open public poll' => ['poll_voted', $pollParameter, Poll::STATUS_OPEN, Poll::MODE_PUBLIC, null],
			'shared open poll with votes hides results' => ['object_shared', $sharedParameter, Poll::STATUS_OPEN, Poll::MODE_PUBLIC, [
				'votes' => [],
				'numVoters' => 0,
			]],
			'closed public poll' => ['poll_closed', $pollParameter, Poll::STATUS_CLOSED, Poll::MODE_PUBLIC, [
				'votes' => ['option-0' => 1, 'option-1' => 1],
				'numVoters' => 2,
				'details' => [
					['actorType' => 'users', 'actorId' => 'voter', 'actorDisplayName' => 'Voter', 'optionId' => 0],
				],
			]],
			'closed hidden poll' => ['poll_closed', $pollParameter, Poll::STATUS_CLOSED, Poll::MODE_HIDDEN, [
				'votes' => ['option-0' => 1, 'option-1' => 1],
				'numVoters' => 2,
			]],
		];
	}

	#[DataProvider('dataPollSystemMessageWithRealPollService')]
	public function testPollSystemMessageWithRealPollService(string $systemMessage, array $parameters, int $pollStatus, int $resultMode, ?array $expectedPollData): void {
		$event = $this->createPollSystemMessageEvent($systemMessage, $parameters);

		$poll = $this->createRealPoll($pollStatus, $resultMode);
		$pollMapper = $this->createMock(PollMapper::class);
		$pollMapper->method('getPollByRoomIdAndPollId')
			->with(1, 42)
			->willReturn($poll);
		$vote = new Vote();
		$vote->setActorType(Attendee::ACTOR_USERS);
		$vote->setActorId('voter');
		$vote->setDisplayName('Voter');
		$vote->setOptionId(0);
		$voteMapper = $this->createMock(VoteMapper::class);
		$voteMapper->method('findByPollId')
			->willReturn([$vote]);
		$voteMapper->method('findByPollIdForActor')
			->willReturn([]);

		$listener = new Listener(
			$this->createMock(Config::class),
			$this->createMock(Messages::class),
			$this->backendNotifier,
			$this->manager,
			$this->participantService,
			$this->sessionService,
			$this->timeFactory,
			$this->messageParser,
			$this->threadService,
			$this->l10nFactory,
			new PollService($this->createMock(IDBConnection::class), $pollMapper, $voteMapper),
		);

		$this->backendNotifier->expects($this->once())
			->method('sendRoomMessage')
			->willReturnCallback(function (Room $room, array $data) use ($expectedPollData): void {
				if ($expectedPollData === null) {
					$this->assertArrayNotHasKey('poll', $data['chat']['comment']);
					return;
				}

				$pollData = $data['chat']['comment']['poll'];
				$this->assertSame($expectedPollData['votes'], $pollData['votes']);
				$this->assertSame($expectedPollData['numVoters'], $pollData['numVoters']);
				if (isset($expectedPollData['details'])) {
					$this->assertSame($expectedPollData['details'], $pollData['details']);
				} else {
					$this->assertArrayNotHasKey('details', $pollData);
				}
				$this->assertArrayNotHasKey('votedSelf', $pollData);
			});

		$listener->handle($event);
	}

	public function testPollSystemMessageSentEventPollDeleted(): void {
		$room = $this->createMock(Room::class);
		$room->method('getId')->willReturn(1);
		$room->method('getLobbyState')->willReturn(Webinary::LOBBY_NONE);
		$comment = $this->createMock(IComment::class);
		$comment->method('getVerb')->willReturn(ChatManager::VERB_SYSTEM);
		$comment->method('getMessage')->willReturn(json_encode(['message' => 'poll_closed', 'parameters' => ['poll' => ['id' => 42]]]));
		$this->l10nFactory->method('get')
			->willReturn($this->createStub(IL10N::class));
		$this->messageParser->method('createMessage')
			->willReturn($this->createConfiguredMock(Message::class, ['getVisibility' => true, 'toArray' => ['id' => 123]]));

		$this->pollService->method('getPoll')
			->willThrowException(new DoesNotExistException(''));
		$this->pollService->expects($this->never())
			->method('renderPoll');

		$this->backendNotifier->expects($this->once())
			->method('sendRoomMessage')
			->with($room, [
				'type' => 'chat',
				'chat' => [
					'refresh' => true,
					'comment' => ['id' => 123, 'lastCommonRead' => 0],
				],
			]);

		$this->initializeListener();
		$this->listener->handle(new SystemMessageSentEvent($room, $comment, skipLastActivityUpdate: false));
	}

	public function testSystemMessageSentEventSkippingUpdate(): void {
		$room = $this->createStub(Room::class);
		$comment = $this->createMock(IComment::class);
		$comment->method('getMessage')->willReturn(json_encode(['message' => 'test']));

		$event = new SystemMessageSentEvent(
			$room,
			$comment,
			skipLastActivityUpdate: true
		);

		$this->backendNotifier->expects($this->never())
			->method('sendRoomMessage');

		$this->listener->handle($event);
	}

	public function testSystemMessagesMultipleSentEvent(): void {
		$room = $this->createStub(Room::class);
		$comment = $this->createMock(IComment::class);
		$comment->method('getVerb')->willReturn(ChatManager::VERB_SYSTEM);
		$comment->method('getMessage')->willReturn(json_encode(['message' => 'test']));

		$event = new SystemMessagesMultipleSentEvent(
			$room,
			$comment,
		);

		$this->backendNotifier->expects($this->once())
			->method('sendRoomMessage')
			->with($room, [
				'type' => 'chat',
				'chat' => [
					'refresh' => true,
				],
			]);

		$this->listener->handle($event);
	}

	public static function dataAttendeesAddedInternalSignaling(): array {
		return [
			'federated user' => [[Attendee::ACTOR_FEDERATED_USERS], 1],
			'two federated users' => [[Attendee::ACTOR_FEDERATED_USERS, Attendee::ACTOR_FEDERATED_USERS], 1],
			'local and federated user' => [[Attendee::ACTOR_USERS, Attendee::ACTOR_FEDERATED_USERS], 1],
			'local user' => [[Attendee::ACTOR_USERS], 0],
		];
	}

	#[DataProvider('dataAttendeesAddedInternalSignaling')]
	public function testAttendeesAddedInternalSignaling(array $actorTypes, int $expectedRefreshes): void {
		$room = $this->createStub(Room::class);

		$attendees = [];
		foreach ($actorTypes as $actorType) {
			$attendee = new Attendee();
			$attendee->setActorType($actorType);
			$attendees[] = $attendee;
		}

		$config = $this->createMock(Config::class);
		$config->method('getSignalingMode')->willReturn(Config::SIGNALING_INTERNAL);

		$messages = $this->createMock(Messages::class);
		$messages->expects($this->exactly($expectedRefreshes))
			->method('addMessageForAllParticipants')
			->with($room, 'refresh-participant-list');

		$listener = new Listener(
			$config,
			$messages,
			$this->backendNotifier,
			$this->manager,
			$this->participantService,
			$this->sessionService,
			$this->timeFactory,
			$this->messageParser,
			$this->threadService,
			$this->l10nFactory,
			$this->pollService,
		);

		$listener->handle(new AttendeesAddedEvent($room, $attendees));
	}
}
