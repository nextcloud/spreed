<?php

declare(strict_types=1);
/**
 * SPDX-FileCopyrightText: 2017 Nextcloud GmbH and Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\Talk\Tests\php\Chat;

use OC\Memcache\ArrayCache;
use OCA\Talk\CachePrefix;
use OCA\Talk\Chat\ChatManager;
use OCA\Talk\Chat\CommentsManager;
use OCA\Talk\Chat\Notifier;
use OCA\Talk\Model\Attendee;
use OCA\Talk\Model\AttendeeMapper;
use OCA\Talk\Model\Invitation;
use OCA\Talk\Model\Message;
use OCA\Talk\Model\Poll;
use OCA\Talk\Participant;
use OCA\Talk\Room;
use OCA\Talk\Service\AttachmentService;
use OCA\Talk\Service\ConversationFolderService;
use OCA\Talk\Service\ParticipantService;
use OCA\Talk\Service\PollService;
use OCA\Talk\Service\RoomService;
use OCA\Talk\Service\ThreadService;
use OCA\Talk\Share\RoomShareProvider;
use OCP\AppFramework\Utility\ITimeFactory;
use OCP\BackgroundJob\IJobList;
use OCP\Collaboration\Reference\IReferenceManager;
use OCP\Comments\IComment;
use OCP\Comments\ICommentsManager;
use OCP\DB\Exception as DBException;
use OCP\EventDispatcher\IEventDispatcher;
use OCP\ICache;
use OCP\ICacheFactory;
use OCP\IDBConnection;
use OCP\IL10N;
use OCP\IRequest;
use OCP\IUser;
use OCP\Log\Audit\CriticalActionPerformedEvent;
use OCP\Notification\IManager as INotificationManager;
use OCP\Security\RateLimiting\ILimiter;
use OCP\Share\Exceptions\ShareNotFound;
use OCP\Share\IManager;
use OCP\Share\IShare;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\MockObject\MockObject;
use Psr\Log\LoggerInterface;
use Test\TestCase;

#[Group('DB')]
class ChatManagerTest extends TestCase {
	protected CommentsManager|ICommentsManager|MockObject $commentsManager;
	protected IEventDispatcher&MockObject $dispatcher;
	protected INotificationManager&MockObject $notificationManager;
	protected IManager&MockObject $shareManager;
	protected RoomShareProvider&MockObject $shareProvider;
	protected ParticipantService&MockObject $participantService;
	protected RoomService&MockObject $roomService;
	protected PollService&MockObject $pollService;
	protected ThreadService&MockObject $threadService;
	protected Notifier&MockObject $notifier;
	protected ITimeFactory&MockObject $timeFactory;
	protected AttachmentService&MockObject $attachmentService;
	protected ConversationFolderService&MockObject $conversationFolderService;
	protected IReferenceManager&MockObject $referenceManager;
	protected ILimiter&MockObject $rateLimiter;
	protected IRequest&MockObject $request;
	protected IJobList&MockObject $jobList;
	protected LoggerInterface&MockObject $logger;
	protected IL10N&MockObject $l;
	protected ArrayCache $unreadCountCache;
	protected ?ChatManager $chatManager = null;

	public function setUp(): void {
		parent::setUp();

		$this->commentsManager = $this->createMock(CommentsManager::class);
		$this->dispatcher = $this->createMock(IEventDispatcher::class);
		$this->notificationManager = $this->createMock(INotificationManager::class);
		$this->shareManager = $this->createMock(IManager::class);
		$this->shareProvider = $this->createMock(RoomShareProvider::class);
		$this->participantService = $this->createMock(ParticipantService::class);
		$this->roomService = $this->createMock(RoomService::class);
		$this->pollService = $this->createMock(PollService::class);
		$this->threadService = $this->createMock(ThreadService::class);
		$this->notifier = $this->createMock(Notifier::class);
		$this->timeFactory = $this->createMock(ITimeFactory::class);
		$this->attachmentService = $this->createMock(AttachmentService::class);
		$this->conversationFolderService = $this->createMock(ConversationFolderService::class);
		$this->referenceManager = $this->createMock(IReferenceManager::class);
		$this->rateLimiter = $this->createMock(ILimiter::class);
		$this->jobList = $this->createMock(IJobList::class);
		$this->request = $this->createMock(IRequest::class);
		$this->l = $this->createMock(IL10N::class);
		$this->logger = $this->createMock(LoggerInterface::class);
		$this->unreadCountCache = new ArrayCache();

		$this->l->method('n')
			->willReturnCallback(function (string $singular, string $plural, int $count, array $parameters = []) {
				$text = $count === 1 ? $singular : $plural;
				return vsprintf(str_replace('%n', (string)$count, $text), $parameters);
			});

		$this->chatManager = $this->getManager();
	}

	/**
	 * @param string[] $methods
	 * @return ChatManager|MockObject
	 */
	protected function getManager(array $methods = []): ChatManager {
		$cacheFactory = $this->createMock(ICacheFactory::class);
		$cacheFactory->method('createDistributed')
			->willReturnCallback(fn (string $prefix): ICache => $prefix === CachePrefix::CHAT_UNREAD_COUNT
				? $this->unreadCountCache
				: $this->createMock(ICache::class));

		if (!empty($methods)) {
			return $this->getMockBuilder(ChatManager::class)
				->setConstructorArgs([
					$this->commentsManager,
					$this->dispatcher,
					\OCP\Server::get(IDBConnection::class),
					$this->notificationManager,
					$this->shareManager,
					$this->shareProvider,
					$this->participantService,
					$this->roomService,
					$this->pollService,
					$this->threadService,
					$this->notifier,
					$cacheFactory,
					$this->timeFactory,
					$this->attachmentService,
					$this->conversationFolderService,
					$this->referenceManager,
					$this->rateLimiter,
					$this->request,
					$this->jobList,
					$this->l,
					$this->logger,
				])
				->onlyMethods($methods)
				->getMock();
		}

		return new ChatManager(
			$this->commentsManager,
			$this->dispatcher,
			\OCP\Server::get(IDBConnection::class),
			$this->notificationManager,
			$this->shareManager,
			$this->shareProvider,
			$this->participantService,
			$this->roomService,
			$this->pollService,
			$this->threadService,
			$this->notifier,
			$cacheFactory,
			$this->timeFactory,
			$this->attachmentService,
			$this->conversationFolderService,
			$this->referenceManager,
			$this->rateLimiter,
			$this->request,
			$this->jobList,
			$this->l,
			$this->logger,
		);
	}

	private function newComment($id, string $actorType, string $actorId, \DateTime $creationDateTime, string $message): IComment {
		$comment = $this->createMock(IComment::class);

		$id = (string)$id;

		$comment->method('getId')->willReturn($id);
		$comment->method('getActorType')->willReturn($actorType);
		$comment->method('getActorId')->willReturn($actorId);
		$comment->method('getCreationDateTime')->willReturn($creationDateTime);
		$comment->method('getMessage')->willReturn($message);

		return $comment;
	}

	/**
	 * @param array $data
	 * @return IComment|MockObject
	 */
	private function newCommentFromArray(array $data): IComment {
		$comment = $this->createMock(IComment::class);

		foreach ($data as $key => $value) {
			if ($key === 'id') {
				$value = (string)$value;
			}
			$comment->method('get' . ucfirst((string)$key))->willReturn($value);
		}

		return $comment;
	}

	protected function assertCommentEquals(array $data, IComment $comment): void {
		if (isset($data['id'])) {
			$id = $data['id'];
			unset($data['id']);
			$this->assertEquals($id, $comment->getId());
		}

		$this->assertEquals($data, [
			'actorType' => $comment->getActorType(),
			'actorId' => $comment->getActorId(),
			'creationDateTime' => $comment->getCreationDateTime(),
			'message' => $comment->getMessage(),
			'referenceId' => $comment->getReferenceId(),
			'parentId' => $comment->getParentId(),
		]);
	}

	public static function dataSendMessage(): array {
		return [
			'simple message' => ['testUser1', 'testMessage1', '', '0'],
			'reference id' => ['testUser2', 'testMessage2', 'referenceId2', '0'],
			'as a reply' => ['testUser3', 'testMessage3', '', '23'],
			'reply w/ ref' => ['testUser4', 'testMessage4', 'referenceId4', '23'],
		];
	}

	#[DataProvider('dataSendMessage')]
	public function testSendMessage(string $userId, string $message, string $referenceId, string $parentId): void {
		$creationDateTime = new \DateTime();

		$commentExpected = [
			'actorType' => 'users',
			'actorId' => $userId,
			'creationDateTime' => $creationDateTime,
			'message' => $message,
			'referenceId' => $referenceId,
			'parentId' => $parentId,
		];

		$comment = $this->newCommentFromArray($commentExpected);

		if ($parentId !== '0') {
			$replyTo = $this->newCommentFromArray([
				'id' => $parentId,
			]);

			$comment->expects($this->once())
				->method('setParentId')
				->with($parentId);
		} else {
			$replyTo = null;
		}

		$this->commentsManager->expects($this->once())
			->method('create')
			->with('users', $userId, 'chat', 1234)
			->willReturn($comment);

		$comment->expects($this->once())
			->method('setMessage')
			->with($message);

		$comment->expects($this->once())
			->method('setCreationDateTime')
			->with($creationDateTime);

		$comment->expects($referenceId === '' ? $this->never() : $this->once())
			->method('setReferenceId')
			->with($referenceId);

		$comment->expects($this->once())
			->method('setVerb')
			->with('comment');

		$this->commentsManager->expects($this->once())
			->method('save')
			->with($comment);

		$chat = $this->createMock(Room::class);
		$chat->expects($this->any())
			->method('getId')
			->willReturn(1234);

		$this->notifier->expects($this->once())
			->method('notifyMentionedUsers')
			->with($chat, $comment);

		$participant = $this->createStub(Participant::class);

		$return = $this->chatManager->sendMessage($chat, $participant, 'users', $userId, $message, $creationDateTime, $replyTo, $referenceId, false);

		$this->assertCommentEquals($commentExpected, $return);
	}

	public function testSendMessageAsFlowBotUpdatesLastMessage(): void {
		$creationDateTime = new \DateTime();
		$comment = $this->newCommentFromArray([
			'actorType' => Attendee::ACTOR_BOTS,
			'actorId' => 'participant1',
			'creationDateTime' => $creationDateTime,
			'message' => 'message',
		]);
		$this->commentsManager->method('create')->willReturn($comment);

		$chat = $this->createMock(Room::class);
		$chat->method('getId')->willReturn(1234);

		$this->roomService->expects($this->once())
			->method('setLastMessage')
			->with($chat, $comment);

		$this->chatManager->sendMessage($chat, null, Attendee::ACTOR_BOTS, 'participant1', 'message', $creationDateTime);
	}

	public function testGetHistory(): void {
		$offset = 1;
		$limit = 42;
		$expected = [
			$this->newComment(110, 'users', 'testUnknownUser', new \DateTime('@' . 1000000042), 'testMessage3'),
			$this->newComment(109, 'guests', 'testSpreedSession', new \DateTime('@' . 1000000023), 'testMessage2'),
			$this->newComment(108, 'users', 'testUser', new \DateTime('@' . 1000000016), 'testMessage1')
		];

		$chat = $this->createMock(Room::class);
		$chat->expects($this->any())
			->method('getId')
			->willReturn(1234);

		$this->commentsManager->expects($this->once())
			->method('getCommentsWithVerbForObjectSinceComment')
			->with('chat', 1234, [], $offset, 'desc', $limit)
			->willReturn($expected);

		$comments = $this->chatManager->getHistory($chat, $offset, $limit, false);

		$this->assertEquals($expected, $comments);
	}

	public function testWaitForNewMessages(): void {
		$offset = 1;
		$limit = 42;
		$timeout = 23;
		$expected = [
			$this->newComment(108, 'users', 'testUser', new \DateTime('@' . 1000000016), 'testMessage1'),
			$this->newComment(109, 'guests', 'testSpreedSession', new \DateTime('@' . 1000000023), 'testMessage2'),
			$this->newComment(110, 'users', 'testUnknownUser', new \DateTime('@' . 1000000042), 'testMessage3'),
		];

		$chat = $this->createMock(Room::class);
		$chat->expects($this->any())
			->method('getId')
			->willReturn(1234);

		$this->commentsManager->expects($this->once())
			->method('getCommentsWithVerbForObjectSinceComment')
			->with('chat', 1234, [], $offset, 'asc', $limit)
			->willReturn($expected);

		$this->notifier->expects($this->once())
			->method('markMentionNotificationsRead')
			->with($chat, 'userId');

		/** @var IUser&MockObject $user */
		$user = $this->createMock(IUser::class);
		$user->expects($this->any())
			->method('getUID')
			->willReturn('userId');

		$comments = $this->chatManager->waitForNewMessages($chat, $offset, $limit, $timeout, $user, false, true);

		$this->assertEquals($expected, $comments);
	}

	public function testWaitForNewMessagesWithWaiting(): void {
		$offset = 1;
		$limit = 42;
		$timeout = 23;
		$expected = [
			$this->newComment(108, 'users', 'testUser', new \DateTime('@' . 1000000016), 'testMessage1'),
			$this->newComment(109, 'guests', 'testSpreedSession', new \DateTime('@' . 1000000023), 'testMessage2'),
			$this->newComment(110, 'users', 'testUnknownUser', new \DateTime('@' . 1000000042), 'testMessage3'),
		];

		$chat = $this->createMock(Room::class);
		$chat->expects($this->any())
			->method('getId')
			->willReturn(1234);

		$this->commentsManager->expects($this->exactly(2))
			->method('getCommentsWithVerbForObjectSinceComment')
			->with('chat', 1234, [], $offset, 'asc', $limit)
			->willReturnOnConsecutiveCalls(
				[],
				$expected
			);

		$this->notifier->expects($this->once())
			->method('markMentionNotificationsRead')
			->with($chat, 'userId');

		/** @var IUser&MockObject $user */
		$user = $this->createMock(IUser::class);
		$user->expects($this->any())
			->method('getUID')
			->willReturn('userId');

		$comments = $this->chatManager->waitForNewMessages($chat, $offset, $limit, $timeout, $user, false, true);

		$this->assertEquals($expected, $comments);
	}

	public function testGetUnreadCount(): void {
		/** @var Room&MockObject $chat */
		$chat = $this->createMock(Room::class);
		$chat->expects($this->atLeastOnce())
			->method('getId')
			->willReturn(23);

		$this->commentsManager->expects($this->once())
			->method('getNumberOfCommentsWithVerbsForObjectSinceComment')
			->with('chat', 23, 42, ['comment', 'object_shared']);

		$this->chatManager->getUnreadCount($chat, 42);
	}

	public function testGetUnreadCountIsCachedUntilLastMessageChanges(): void {
		/** @var Room&MockObject $chat */
		$chat = $this->createMock(Room::class);
		$chat->method('getId')
			->willReturn(23);
		$chat->method('getLastMessageId')
			->willReturnOnConsecutiveCalls(100, 100, 101);

		$this->commentsManager->expects($this->exactly(2))
			->method('getNumberOfCommentsWithVerbsForObjectSinceComment')
			->with('chat', 23, 42, ['comment', 'object_shared'])
			->willReturnOnConsecutiveCalls(3, 4);

		$this->assertSame(3, $this->chatManager->getUnreadCount($chat, 42));
		$this->assertSame(3, $this->chatManager->getUnreadCount($chat, 42));
		$this->assertSame(4, $this->chatManager->getUnreadCount($chat, 42));
	}

	public function testDeleteMessages(): void {
		$chat = $this->createMock(Room::class);
		$chat->expects($this->any())
			->method('getId')
			->willReturn(1234);

		$this->commentsManager->expects($this->once())
			->method('deleteCommentsAtObject')
			->with('chat', 1234);

		$this->notifier->expects($this->once())
			->method('removePendingNotificationsForRoom')
			->with($chat);

		$this->chatManager->deleteMessages($chat);
	}

	public static function dataDeleteMessage(): array {
		return [
			'own message' => ['user', false],
			'message of another participant' => ['other', true],
		];
	}

	#[DataProvider('dataDeleteMessage')]
	public function testDeleteMessage(string $messageActorId, bool $expectAuditEvent): void {
		$mapper = new AttendeeMapper(\OCP\Server::get(IDBConnection::class));
		$attendee = $mapper->createAttendeeFromRow([
			'a_id' => 1,
			'room_id' => 123,
			'actor_type' => Attendee::ACTOR_USERS,
			'actor_id' => 'user',
			'display_name' => 'user-display',
			'pin' => '',
			'participant_type' => Participant::USER,
			'favorite' => true,
			'notification_level' => Participant::NOTIFY_MENTION,
			'notification_calls' => Participant::NOTIFY_CALLS_ON,
			'last_joined_call' => 0,
			'last_read_message' => 0,
			'last_mention_message' => 0,
			'last_mention_direct' => 0,
			'read_privacy' => Participant::PRIVACY_PUBLIC,
			'permissions' => Attendee::PERMISSIONS_DEFAULT,
			'access_token' => '',
			'remote_id' => '',
			'phone_number' => '',
			'call_id' => '',
			'invited_cloud_id' => '',
			'state' => Invitation::STATE_ACCEPTED,
			'unread_messages' => 0,
			'last_attendee_activity' => 0,
			'archived' => 0,
			'important' => 0,
			'sensitive' => 0,
			'tag_ids' => null,
			'has_unread_threads' => false,
			'has_unread_thread_mentions' => false,
			'has_unread_thread_directs' => false,
			'hidden_pinned_id' => 0,
			'has_scheduled_messages' => 0,
			'mute_until' => 0,
		]);
		$chat = $this->createMock(Room::class);
		$chat->expects($this->any())
			->method('getId')
			->willReturn(1234);
		$participant = new Participant($chat, $attendee, null);

		$date = new \DateTime();

		$comment = $this->createMock(IComment::class);
		$comment->method('getId')
			->willReturn('123456');
		$comment->method('getVerb')
			->willReturn('comment');
		$comment->method('getActorType')
			->willReturn(Attendee::ACTOR_USERS);
		$comment->method('getActorId')
			->willReturn($messageActorId);
		$comment->expects($this->once())
			->method('setMessage');
		$comment->expects($this->once())
			->method('setVerb')
			->with('comment_deleted');
		$chat->method('getToken')
			->willReturn('t0k3n');

		$this->dispatcher->expects($expectAuditEvent ? $this->once() : $this->never())
			->method('dispatchTyped')
			->with($this->callback(fn (CriticalActionPerformedEvent $event): bool => $event->getOperation() === 'spreed.message.deleted'
				&& $event->getLogMessage() === 'Message #{messageId} of {messageActorType} "{messageActorId}" in conversation "{token}" was deleted by a moderator'
				&& $event->getParameters() === ['messageId' => '123456', 'messageActorType' => 'users', 'messageActorId' => 'other', 'token' => 't0k3n']));

		$this->commentsManager->expects($this->once())
			->method('save')
			->with($comment);

		$systemMessage = $this->createStub(IComment::class);

		$chatManager = $this->getManager(['addSystemMessage']);
		$chatManager->expects($this->once())
			->method('addSystemMessage')
			->with($chat, $participant, Attendee::ACTOR_USERS, 'user', $this->anything(), $this->anything(), false, null, $comment)
			->willReturn($systemMessage);

		$this->assertSame($systemMessage, $chatManager->deleteMessage($chat, $comment, $participant, $date));
	}

	public static function dataSystemMessageTime(): array {
		return [
			'time of the change' => [null, '@1700000000'],
			'given time' => ['@1800000000', '@1800000000'],
		];
	}

	#[DataProvider('dataSystemMessageTime')]
	public function testDeleteMessageSystemMessageTime(?string $systemMessageTime, string $expected): void {
		$chat = $this->createMock(Room::class);
		$attendee = new Attendee();
		$attendee->setActorType(Attendee::ACTOR_USERS);
		$attendee->setActorId('author');
		$participant = new Participant($chat, $attendee, null);
		$comment = $this->createMock(IComment::class);
		$comment->method('getId')->willReturn('123456');
		$comment->method('getVerb')->willReturn('comment');
		$comment->method('getActorType')->willReturn(Attendee::ACTOR_USERS);
		$comment->method('getActorId')->willReturn('author');

		$chatManager = $this->getManager(['addSystemMessage']);
		// Paging through the chat goes by time, a deletion imported from the history must not be dated now
		$chatManager->expects($this->once())
			->method('addSystemMessage')
			->with($chat, $participant, Attendee::ACTOR_USERS, 'author', $this->anything(), $this->equalTo(new \DateTime($expected)))
			->willReturn($this->createStub(IComment::class));

		$chatManager->deleteMessage($chat, $comment, $participant, new \DateTime('@1700000000'), $systemMessageTime !== null ? new \DateTime($systemMessageTime) : null);
	}

	public function testDeleteMessageFileShare(): void {
		$mapper = new AttendeeMapper(\OCP\Server::get(IDBConnection::class));
		$attendee = $mapper->createAttendeeFromRow([
			'a_id' => 1,
			'room_id' => 123,
			'actor_type' => Attendee::ACTOR_USERS,
			'actor_id' => 'user',
			'display_name' => 'user-display',
			'pin' => '',
			'participant_type' => Participant::USER,
			'favorite' => true,
			'notification_level' => Participant::NOTIFY_MENTION,
			'notification_calls' => Participant::NOTIFY_CALLS_ON,
			'last_joined_call' => 0,
			'last_read_message' => 0,
			'last_mention_message' => 0,
			'last_mention_direct' => 0,
			'read_privacy' => Participant::PRIVACY_PUBLIC,
			'permissions' => Attendee::PERMISSIONS_DEFAULT,
			'access_token' => '',
			'remote_id' => '',
			'phone_number' => '',
			'call_id' => '',
			'invited_cloud_id' => '',
			'state' => Invitation::STATE_ACCEPTED,
			'unread_messages' => 0,
			'last_attendee_activity' => 0,
			'archived' => 0,
			'important' => 0,
			'sensitive' => 0,
			'tag_ids' => null,
			'has_unread_threads' => false,
			'has_unread_thread_mentions' => false,
			'has_unread_thread_directs' => false,
			'hidden_pinned_id' => 0,
			'has_scheduled_messages' => 0,
			'mute_until' => 0,
		]);
		$chat = $this->createMock(Room::class);
		$chat->expects($this->any())
			->method('getId')
			->willReturn(1234);
		$chat->expects($this->any())
			->method('getToken')
			->willReturn('T0k3N');
		$participant = new Participant($chat, $attendee, null);

		$date = new \DateTime();

		$comment = $this->createMock(IComment::class);
		$comment->method('getId')
			->willReturn('123456');
		$comment->method('getVerb')
			->willReturn('object_shared');
		$comment->expects($this->once())
			->method('getMessage')
			->willReturn(json_encode(['message' => 'file_shared', 'parameters' => ['share' => '42']]));
		$comment->expects($this->once())
			->method('setMessage');
		$comment->expects($this->once())
			->method('setVerb')
			->with('comment_deleted');

		$share = $this->createMock(IShare::class);
		$share->method('getShareType')
			->willReturn(IShare::TYPE_ROOM);
		$share->method('getSharedWith')
			->willReturn('T0k3N');
		$share->method('getShareOwner')
			->willReturn('user');

		$this->shareManager->method('getShareById')
			->with('ocRoomShare:42')
			->willReturn($share);

		$this->shareManager->expects($this->once())
			->method('deleteShare')
			->with($share);

		$this->commentsManager->expects($this->once())
			->method('save')
			->with($comment);

		$systemMessage = $this->createStub(IComment::class);

		$chatManager = $this->getManager(['addSystemMessage']);
		$chatManager->expects($this->once())
			->method('addSystemMessage')
			->with($chat, $participant, Attendee::ACTOR_USERS, 'user', $this->anything(), $this->anything(), false, null, $comment)
			->willReturn($systemMessage);

		$this->assertSame($systemMessage, $chatManager->deleteMessage($chat, $comment, $participant, $date));
	}

	public static function dataDeleteMessageConversationFolderFile(): array {
		return [
			'user' => [Attendee::ACTOR_USERS, 'user', null, [['user', 'T0k3N', 42]]],
			'guest uploading into the Guests folder' => [Attendee::ACTOR_GUESTS, 'guest', 'alice', [['alice', 'T0k3N', 42]]],
			'user with a quota of 0' => [Attendee::ACTOR_USERS, 'user', 'alice', [['alice', 'T0k3N', 42]]],
			'guest without owner' => [Attendee::ACTOR_GUESTS, 'guest', null, []],
		];
	}

	#[DataProvider('dataDeleteMessageConversationFolderFile')]
	public function testDeleteMessageConversationFolderFile(string $actorType, string $actorId, ?string $owner, array $moves): void {
		$mapper = new AttendeeMapper(\OCP\Server::get(IDBConnection::class));
		$attendee = $mapper->createAttendeeFromRow([
			'a_id' => 1,
			'room_id' => 123,
			'actor_type' => Attendee::ACTOR_USERS,
			'actor_id' => 'user',
			'display_name' => 'user-display',
			'pin' => '',
			'participant_type' => Participant::USER,
			'favorite' => true,
			'notification_level' => Participant::NOTIFY_MENTION,
			'notification_calls' => Participant::NOTIFY_CALLS_ON,
			'last_joined_call' => 0,
			'last_read_message' => 0,
			'last_mention_message' => 0,
			'last_mention_direct' => 0,
			'read_privacy' => Participant::PRIVACY_PUBLIC,
			'permissions' => Attendee::PERMISSIONS_DEFAULT,
			'access_token' => '',
			'remote_id' => '',
			'phone_number' => '',
			'call_id' => '',
			'invited_cloud_id' => '',
			'state' => Invitation::STATE_ACCEPTED,
			'unread_messages' => 0,
			'last_attendee_activity' => 0,
			'archived' => 0,
			'important' => 0,
			'sensitive' => 0,
			'tag_ids' => null,
			'has_unread_threads' => false,
			'has_unread_thread_mentions' => false,
			'has_unread_thread_directs' => false,
			'hidden_pinned_id' => 0,
			'has_scheduled_messages' => 0,
			'mute_until' => 0,
		]);
		$chat = $this->createMock(Room::class);
		$chat->expects($this->any())
			->method('getId')
			->willReturn(1234);
		$chat->expects($this->any())
			->method('getToken')
			->willReturn('T0k3N');
		$participant = new Participant($chat, $attendee, null);

		$date = new \DateTime();

		$comment = $this->createMock(IComment::class);
		$comment->method('getId')
			->willReturn('123456');
		$comment->method('getVerb')
			->willReturn('object_shared');
		$comment->expects($this->once())
			->method('getMessage')
			->willReturn(json_encode(['message' => 'file_shared', 'parameters' => array_filter(['fileId' => '42', 'owner' => $owner])]));
		$comment->expects($this->once())
			->method('setMessage');
		$comment->expects($this->once())
			->method('setVerb')
			->with('comment_deleted');

		$comment->method('getActorType')
			->willReturn($actorType);
		$comment->method('getActorId')
			->willReturn($actorId);

		$this->shareManager->expects($this->never())
			->method('deleteShare');

		$calls = [];
		$this->conversationFolderService->expects($this->exactly(count($moves)))
			->method('moveToDeletedFolder')
			->willReturnCallback(function (string $ownerId, string $token, int $fileId) use (&$calls): void {
				$calls[] = [$ownerId, $token, $fileId];
			});

		$this->commentsManager->expects($this->once())
			->method('save')
			->with($comment);

		$systemMessage = $this->createStub(IComment::class);

		$chatManager = $this->getManager(['addSystemMessage']);
		$chatManager->expects($this->once())
			->method('addSystemMessage')
			->with($chat, $participant, Attendee::ACTOR_USERS, 'user', $this->anything(), $this->anything(), false, null, $comment)
			->willReturn($systemMessage);

		$this->assertSame($systemMessage, $chatManager->deleteMessage($chat, $comment, $participant, $date));
		$this->assertSame($moves, $calls);
	}

	public function testDeleteExpiredMessagesMovesConversationFolderAttachments(): void {
		$folderAttachment = $this->createMock(IComment::class);
		$folderAttachment->method('getActorType')->willReturn(Attendee::ACTOR_USERS);
		$folderAttachment->method('getActorId')->willReturn('user');
		$folderAttachment->method('getMessage')
			->willReturn(json_encode(['message' => 'file_shared', 'parameters' => ['fileId' => '42']]));

		$guestAttachment = $this->createMock(IComment::class);
		$guestAttachment->method('getActorType')->willReturn(Attendee::ACTOR_GUESTS);
		$guestAttachment->method('getActorId')->willReturn('guest');
		$guestAttachment->method('getMessage')
			->willReturn(json_encode(['message' => 'file_shared', 'parameters' => ['fileId' => '43', 'owner' => 'alice']]));

		$fileShare = $this->createMock(IComment::class);
		$fileShare->method('getActorType')->willReturn(Attendee::ACTOR_USERS);
		$fileShare->method('getActorId')->willReturn('user');
		$fileShare->method('getMessage')
			->willReturn(json_encode(['message' => 'file_shared', 'parameters' => ['share' => '23']]));

		$this->commentsManager->method('getExpiredObjectSharedMessages')
			->willReturn([
				['token' => 'T0k3N', 'comment' => $folderAttachment],
				['token' => 'T0k3N', 'comment' => $guestAttachment],
				['token' => 'T0k3N', 'comment' => $fileShare],
			]);

		$calls = [];
		$this->conversationFolderService->expects($this->exactly(2))
			->method('moveToDeletedFolder')
			->willReturnCallback(function (string $ownerId, string $token, int $fileId) use (&$calls): void {
				$calls[] = [$ownerId, $token, $fileId];
			});

		$this->commentsManager->expects($this->once())
			->method('deleteCommentsExpiredAtObject')
			->with('chat', '');

		$this->chatManager->deleteExpiredMessages();
		$this->assertSame([['user', 'T0k3N', 42], ['alice', 'T0k3N', 43]], $calls);
	}

	public function testDeleteExpiredMessagesContinuesAfterShareDeletionFailure(): void {
		$now = new \DateTime();
		$this->timeFactory->method('getDateTime')
			->willReturn($now);

		$fileShare = $this->createMock(IComment::class);
		$fileShare->method('getActorType')->willReturn(Attendee::ACTOR_USERS);
		$fileShare->method('getActorId')->willReturn('user');
		$fileShare->method('getMessage')
			->willReturn(json_encode(['message' => 'file_shared', 'parameters' => ['share' => '23']]));

		$this->commentsManager->method('getExpiredObjectSharedMessages')
			->willReturn([['token' => 'T0k3N', 'comment' => $fileShare]]);

		$share = $this->createMock(IShare::class);
		$share->method('getExpirationDate')
			->willReturn((clone $now)->sub(new \DateInterval('PT1S')));
		$this->shareProvider->method('getShareById')
			->with('23')
			->willReturn($share);
		$exception = new DBException('Deadlock');
		$this->shareProvider->expects($this->once())
			->method('delete')
			->with($share)
			->willThrowException($exception);

		$this->logger->expects($this->once())
			->method('error')
			->with('Failed to delete share {shareId} of expired message', ['shareId' => '23', 'exception' => $exception]);

		$this->commentsManager->expects($this->once())
			->method('deleteCommentsExpiredAtObject')
			->with('chat', '');
		$this->attachmentService->expects($this->once())
			->method('deleteExpired')
			->with($now);
		$this->pollService->expects($this->once())
			->method('deleteExpired')
			->with($now);

		$this->chatManager->deleteExpiredMessages();
	}

	public function testDeleteMessageFileShareNotFound(): void {
		$mapper = new AttendeeMapper(\OCP\Server::get(IDBConnection::class));
		$attendee = $mapper->createAttendeeFromRow([
			'a_id' => 1,
			'room_id' => 123,
			'actor_type' => Attendee::ACTOR_USERS,
			'actor_id' => 'user',
			'display_name' => 'user-display',
			'pin' => '',
			'participant_type' => Participant::USER,
			'favorite' => true,
			'notification_level' => Participant::NOTIFY_MENTION,
			'notification_calls' => Participant::NOTIFY_CALLS_ON,
			'last_joined_call' => 0,
			'last_read_message' => 0,
			'last_mention_message' => 0,
			'last_mention_direct' => 0,
			'read_privacy' => Participant::PRIVACY_PUBLIC,
			'permissions' => Attendee::PERMISSIONS_DEFAULT,
			'access_token' => '',
			'remote_id' => '',
			'phone_number' => '',
			'call_id' => '',
			'invited_cloud_id' => '',
			'state' => Invitation::STATE_ACCEPTED,
			'unread_messages' => 0,
			'last_attendee_activity' => 0,
			'archived' => 0,
			'important' => 0,
			'sensitive' => 0,
			'tag_ids' => null,
			'has_unread_threads' => false,
			'has_unread_thread_mentions' => false,
			'has_unread_thread_directs' => false,
			'hidden_pinned_id' => 0,
			'has_scheduled_messages' => 0,
			'mute_until' => 0,
		]);
		$chat = $this->createMock(Room::class);
		$chat->expects($this->any())
			->method('getId')
			->willReturn(1234);
		$participant = new Participant($chat, $attendee, null);

		$date = new \DateTime();

		$comment = $this->createMock(IComment::class);
		$comment->method('getId')
			->willReturn('123456');
		$comment->method('getVerb')
			->willReturn('object_shared');
		$comment->expects($this->once())
			->method('getMessage')
			->willReturn(json_encode(['message' => 'file_shared', 'parameters' => ['share' => '42']]));

		$this->shareManager->method('getShareById')
			->with('ocRoomShare:42')
			->willThrowException(new ShareNotFound());

		$this->commentsManager->expects($this->never())
			->method('save');

		$systemMessage = $this->createStub(IComment::class);

		$chatManager = $this->getManager(['addSystemMessage']);
		$chatManager->expects($this->never())
			->method('addSystemMessage');

		$this->expectException(ShareNotFound::class);
		$this->assertSame($systemMessage, $chatManager->deleteMessage($chat, $comment, $participant, $date));
	}

	public static function dataRemovePollOnMessageDelete(): array {
		return [
			'other user' => [false, 'other', false],
			'poll creator' => [false, 'creator', true],
			'moderator' => [true, 'other', true],
		];
	}

	#[DataProvider('dataRemovePollOnMessageDelete')]
	public function testRemovePollOnMessageDelete(bool $isModerator, string $actorId, bool $expectDeletion): void {
		$chat = $this->createMock(Room::class);
		$chat->method('getId')
			->willReturn(1234);

		$attendee = new Attendee();
		$attendee->setActorType(Attendee::ACTOR_USERS);
		$attendee->setActorId($actorId);
		$participant = $this->createMock(Participant::class);
		$participant->method('hasModeratorPermissions')
			->willReturn($isModerator);
		$participant->method('getAttendee')
			->willReturn($attendee);

		$poll = new Poll();
		$poll->setId(42);
		$poll->setActorType(Attendee::ACTOR_USERS);
		$poll->setActorId('creator');
		$poll->setStatus(Poll::STATUS_CLOSED);
		$this->pollService->method('getPoll')
			->with(1234, 42)
			->willReturn($poll);

		$this->commentsManager->expects($expectDeletion ? $this->once() : $this->never())
			->method('searchForObjects')
			->willReturn([]);
		$this->pollService->expects($expectDeletion ? $this->once() : $this->never())
			->method('deleteByPollId')
			->with(42);

		$this->getManager()->removePollOnMessageDelete($chat, $participant, [
			'message' => 'object_shared',
			'parameters' => ['objectType' => 'talk-poll', 'objectId' => '42'],
		], new \DateTime());
	}

	public function testClearHistory(): void {
		$chat = $this->createMock(Room::class);
		$chat->expects($this->any())
			->method('getId')
			->willReturn(1234);
		$chat->expects($this->any())
			->method('getToken')
			->willReturn('t0k3n');

		$this->commentsManager->expects($this->once())
			->method('deleteCommentsAtObject')
			->with('chat', 1234);

		$this->shareProvider->expects($this->once())
			->method('deleteInRoom')
			->with('t0k3n');

		$this->notifier->expects($this->once())
			->method('removePendingNotificationsForRoom')
			->with($chat, true);

		$this->participantService->expects($this->once())
			->method('resetChatDetails')
			->with($chat);

		$date = new \DateTime();
		$this->timeFactory->method('getDateTime')
			->willReturn($date);

		$this->dispatcher->expects($this->once())
			->method('dispatchTyped')
			->with($this->callback(fn (CriticalActionPerformedEvent $event): bool => $event->getOperation() === 'spreed.chat_history.cleared'
				&& $event->getParameters() === ['token' => 't0k3n']));

		$manager = $this->getManager(['addSystemMessage']);
		$manager->expects($this->once())
			->method('addSystemMessage')
			->with(
				$chat,
				null,
				'users',
				'admin',
				json_encode(['message' => 'history_cleared', 'parameters' => []]),
				$date,
				false
			);
		$manager->clearHistory($chat, 'users', 'admin');
	}

	public function testEditMessageOfAnotherParticipantLogsCriticalAction(): void {
		$chat = $this->createMock(Room::class);
		$chat->method('getToken')->willReturn('t0k3n');
		$attendee = new Attendee();
		$attendee->setActorType(Attendee::ACTOR_USERS);
		$attendee->setActorId('moderator');
		$participant = new Participant($chat, $attendee, null);

		$comment = $this->createMock(IComment::class);
		$comment->method('getId')->willReturn('123456');
		$comment->method('getVerb')->willReturn('comment');
		$comment->method('getActorType')->willReturn(Attendee::ACTOR_USERS);
		$comment->method('getActorId')->willReturn('author');
		$comment->method('getMetaData')->willReturn([Message::METADATA_SILENT => true]);
		$comment->method('getMessage')->willReturn('Original message');

		$this->dispatcher->expects($this->once())
			->method('dispatchTyped')
			->with($this->callback(fn (CriticalActionPerformedEvent $event): bool => $event->getOperation() === 'spreed.message.edited'
				&& $event->getLogMessage() === 'Message #{messageId} of {messageActorType} "{messageActorId}" in conversation "{token}" was edited by a moderator'
				&& $event->getParameters() === ['messageId' => '123456', 'messageActorType' => 'users', 'messageActorId' => 'author', 'token' => 't0k3n']));

		$chatManager = $this->getManager(['addSystemMessage']);
		$chatManager->method('addSystemMessage')->willReturn($this->createStub(IComment::class));

		$chatManager->editMessage($chat, $comment, $participant, new \DateTime(), 'Edited message');
	}

	#[DataProvider('dataSystemMessageTime')]
	public function testEditMessageSystemMessageTime(?string $systemMessageTime, string $expected): void {
		$chat = $this->createMock(Room::class);
		$attendee = new Attendee();
		$attendee->setActorType(Attendee::ACTOR_USERS);
		$attendee->setActorId('author');
		$participant = new Participant($chat, $attendee, null);
		$comment = $this->createMock(IComment::class);
		$comment->method('getId')->willReturn('123456');
		$comment->method('getVerb')->willReturn('comment');
		$comment->method('getActorType')->willReturn(Attendee::ACTOR_USERS);
		$comment->method('getActorId')->willReturn('author');
		$comment->method('getMetaData')->willReturn([Message::METADATA_SILENT => true]);
		$comment->method('getMessage')->willReturn('Original message');

		$chatManager = $this->getManager(['addSystemMessage']);
		// Paging through the chat goes by time, an edit imported from the history must not be dated now
		$chatManager->expects($this->once())
			->method('addSystemMessage')
			->with($chat, $participant, Attendee::ACTOR_USERS, 'author', $this->anything(), $this->equalTo(new \DateTime($expected)))
			->willReturn($this->createStub(IComment::class));

		$chatManager->editMessage($chat, $comment, $participant, new \DateTime('@1700000000'), 'Edited message', $systemMessageTime !== null ? new \DateTime($systemMessageTime) : null);
	}

	public static function dataSearchIsPartOfConversationNameOrAtAll(): array {
		return [
			'found a in all' => [
				'a', 'room', true
			],
			'found h in here' => [
				'h', 'room', true
			],
			'case sensitive, not found A in all' => [
				'A', 'room', false
			],
			'case sensitive, not found H in here' => [
				'H', 'room', false
			],
			'non case sensitive, found r in room' => [
				'R', 'room', true
			],
			'found r in begin of room' => [
				'r', 'room', true
			],
			'found o in middle of room' => [
				'o', 'room', true
			],
			'not found all in middle of text' => [
				'notbeginingall', 'room', false
			],
			'not found here in middle of text' => [
				'notbegininghere', 'room', false
			],
			'not found room in middle of text' => [
				'notbeginingroom', 'room', false
			],
		];
	}

	#[DataProvider('dataSearchIsPartOfConversationNameOrAtAll')]
	public function testSearchIsPartOfConversationNameOrAtAll(string $search, string $roomDisplayName, bool $expected): void {
		$actual = self::invokePrivate($this->chatManager, 'searchIsPartOfConversationNameOrAtAll', [$search, $roomDisplayName]);
		$this->assertEquals($expected, $actual);
	}

	public static function dataGetActorParticipantTypeMetaData(): array {
		return [
			'owner' => [Participant::OWNER, 'alice', [Message::METADATA_ACTOR_PARTICIPANT_TYPE => Participant::OWNER]],
			'user' => [Participant::USER, 'alice', [Message::METADATA_ACTOR_PARTICIPANT_TYPE => Participant::USER]],
			'no participant' => [null, 'alice', []],
			'participant is not the actor' => [Participant::OWNER, 'bob', []],
		];
	}

	#[DataProvider('dataGetActorParticipantTypeMetaData')]
	public function testGetActorParticipantTypeMetaData(?int $participantType, string $actorId, array $expected): void {
		$participant = null;
		if ($participantType !== null) {
			$attendee = Attendee::fromRow([
				'actor_type' => Attendee::ACTOR_USERS,
				'actor_id' => 'alice',
				'participant_type' => $participantType,
			]);
			$participant = new Participant($this->createMock(Room::class), $attendee, null);
		}

		$actual = self::invokePrivate($this->chatManager, 'getActorParticipantTypeMetaData', [$participant, Attendee::ACTOR_USERS, $actorId]);
		$this->assertSame($expected, $actual);
	}

	public static function dataAddConversationNotify(): array {
		return [
			[
				'',
				['getType' => Room::TYPE_ONE_TO_ONE],
				[],
				null,
				[],
			],
			[
				'',
				['getDisplayName' => 'test', 'getMentionPermissions' => 0],
				['getAttendee' => Attendee::fromRow([
					'actor_type' => Attendee::ACTOR_USERS,
					'actor_id' => 'user',
				])],
				324,
				[['id' => 'all', 'label' => 'test', 'source' => 'calls', 'mentionId' => 'all', 'details' => 'All 324 participants']]
			],
			[
				'',
				['getMentionPermissions' => 1],
				['hasModeratorPermissions' => false],
				null,
				[],
			],
			[
				'all',
				['getDisplayName' => 'test', 'getMentionPermissions' => 0],
				['getAttendee' => Attendee::fromRow([
					'actor_type' => Attendee::ACTOR_USERS,
					'actor_id' => 'user',
				])],
				1,
				[['id' => 'all', 'label' => 'test', 'source' => 'calls', 'mentionId' => 'all']],
			],
			[
				'all',
				['getDisplayName' => 'test', 'getMentionPermissions' => 1],
				[
					'getAttendee' => Attendee::fromRow([
						'actor_type' => Attendee::ACTOR_USERS,
						'actor_id' => 'user',
					]),
					'hasModeratorPermissions' => true,
				],
				8,
				[['id' => 'all', 'label' => 'test', 'source' => 'calls', 'mentionId' => 'all', 'details' => 'All 8 participants']],
			],
			[
				'here',
				['getDisplayName' => 'test', 'getMentionPermissions' => 0],
				['getAttendee' => Attendee::fromRow([
					'actor_type' => Attendee::ACTOR_GUESTS,
					'actor_id' => 'guest',
				])],
				12,
				[['id' => 'all', 'label' => 'test', 'source' => 'calls', 'mentionId' => 'all', 'details' => 'All 12 participants']],
			],
		];
	}

	#[DataProvider('dataAddConversationNotify')]
	public function testAddConversationNotify(string $search, array $roomMocks, array $participantMocks, ?int $totalCount, array $expected): void {
		$room = $this->createMock(Room::class);
		foreach ($roomMocks as $method => $return) {
			$room->expects($this->once())
				->method($method)
				->willReturn($return);
		}

		$participant = $this->createMock(Participant::class);
		foreach ($participantMocks as $method => $return) {
			$participant->expects($this->once())
				->method($method)
				->willReturn($return);
		}

		if ($totalCount !== null) {
			$this->participantService->method('getNumberOfUsers')
				->willReturn($totalCount);
		}

		$actual = $this->chatManager->addConversationNotify([], $search, $room, $participant);
		$this->assertEquals($expected, $actual);
	}

	#[DataProvider('dataIsSharedFile')]
	public function testIsSharedFile(string $message, bool $expected): void {
		$actual = $this->chatManager->isSharedFile($message);
		$this->assertEquals($expected, $actual);
	}

	public static function dataIsSharedFile(): array {
		return [
			['', false],
			[json_encode([]), false],
			[json_encode(['parameters' => '']), false],
			[json_encode(['parameters' => []]), false],
			[json_encode(['parameters' => ['share' => null]]), false],
			[json_encode(['parameters' => ['share' => '']]), false],
			[json_encode(['parameters' => ['share' => []]]), false],
			[json_encode(['parameters' => ['share' => 0]]), false],
			[json_encode(['parameters' => ['share' => 1]]), true],
		];
	}

	#[DataProvider('dataFilterCommentsWithNonExistingFiles')]
	public function testFilterCommentsWithNonExistingFiles(array $list, int $expectedCount): void {
		// Transform text messages in instance of comment and mock with the message
		foreach ($list as $key => $message) {
			$list[$key] = $this->createMock(IComment::class);
			$list[$key]->method('getMessage')
				->willReturn($message);
			$messageDecoded = json_decode((string)$message, true);
			if (isset($messageDecoded['parameters']['share']) && $messageDecoded['parameters']['share'] === 'notExists') {
				$this->shareProvider->expects($this->once())
					->method('getShareById')
					->with('notExists')
					->willThrowException(new ShareNotFound());
			}
		}
		if (count($list) !== $expectedCount) {
		}
		$result = $this->chatManager->filterCommentsWithNonExistingFiles($list);
		$this->assertCount($expectedCount, $result);
	}

	public static function dataFilterCommentsWithNonExistingFiles(): array {
		return [
			[[], 0],
			[[json_encode(['parameters' => ['not a shared file']])], 1],
			[[json_encode(['parameters' => ['share' => 'notExists']])], 0],
			[[json_encode(['parameters' => ['share' => 1]])], 1],
		];
	}

	public function testDeleteExpiredMessages(): void {
		$now = new \DateTime();
		$this->timeFactory->method('getDateTime')
			->willReturn($now);

		$this->commentsManager->expects($this->once())
			->method('deleteCommentsExpiredAtObject')
			->with('chat', '');
		$this->attachmentService->expects($this->once())
			->method('deleteExpired')
			->with($now);
		$this->pollService->expects($this->once())
			->method('deleteExpired')
			->with($now);

		$this->chatManager->deleteExpiredMessages();
	}
}
