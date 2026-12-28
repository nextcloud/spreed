<?php

declare(strict_types=1);
/**
 * SPDX-FileCopyrightText: 2026 Nextcloud GmbH and Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\Talk\Tests\php\Matrix\Service;

use GuzzleHttp\Psr7\HttpFactory;
use GuzzleHttp\Psr7\Response;
use OC\Memcache\ArrayCache;
use OCA\Talk\Chat\ChatManager;
use OCA\Talk\Chat\CommentsManager;
use OCA\Talk\Chat\ReactionManager;
use OCA\Talk\Exceptions\ReactionAlreadyExistsException;
use OCA\Talk\Exceptions\ReactionNotSupportedException;
use OCA\Talk\Exceptions\ReactionOutOfContextException;
use OCA\Talk\Matrix\Client\Client;
use OCA\Talk\Matrix\Client\Crypto\Attachment;
use OCA\Talk\Matrix\Client\Crypto\CryptoException;
use OCA\Talk\Matrix\Client\Transport;
use OCA\Talk\Matrix\Model\Account;
use OCA\Talk\Matrix\Model\AccountMapper;
use OCA\Talk\Matrix\Model\EventMap;
use OCA\Talk\Matrix\Model\EventMapMapper;
use OCA\Talk\Matrix\Model\MatrixMember;
use OCA\Talk\Matrix\Model\MatrixMemberMapper;
use OCA\Talk\Matrix\Model\MatrixRoom;
use OCA\Talk\Matrix\Model\MatrixRoomMapper;
use OCA\Talk\Matrix\Service\AccountService;
use OCA\Talk\Matrix\Service\CryptoService;
use OCA\Talk\Matrix\Service\SendException;
use OCA\Talk\Matrix\Service\SendService;
use OCA\Talk\Matrix\Sync\RoomSyncService;
use OCA\Talk\Model\Attendee;
use OCA\Talk\Model\Thread;
use OCA\Talk\Participant;
use OCA\Talk\Room;
use OCA\Talk\Service\ThreadService;
use OCP\AppFramework\Db\DoesNotExistException;
use OCP\AppFramework\Utility\ITimeFactory;
use OCP\Comments\IComment;
use OCP\Comments\NotFoundException;
use OCP\Files\File;
use OCP\ICacheFactory;
use OCP\IEmojiHelper;
use OCP\IUserManager;
use OCP\Security\ISecureRandom;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\MockObject\MockObject;
use Psr\Http\Client\ClientInterface;
use Psr\Http\Message\RequestInterface;
use Psr\Http\Message\ResponseInterface;
use Test\TestCase;

class SendServiceTest extends TestCase {
	private AccountService&MockObject $accountService;
	private MatrixRoomMapper&MockObject $roomMapper;
	private MatrixMemberMapper&MockObject $memberMapper;
	private ChatManager&MockObject $chatManager;
	private RoomSyncService&MockObject $roomSyncService;
	private CryptoService&MockObject $cryptoService;
	private ReactionManager&MockObject $reactionManager;
	private CommentsManager&MockObject $commentsManager;
	private Room&MockObject $room;
	private Participant&MockObject $participant;
	private ?Account $account;
	private bool $encrypted = false;
	private bool $membersOutdated = true;
	private string $encryptionAlgorithm = 'm.megolm.v1.aes-sha2';
	private array $powerLevels = [];
	/** @var array<string, EventMap> */
	private array $eventMaps = [];
	/** @var list<ResponseInterface> Answers of the homeserver in order */
	private array $responses = [];
	/** @var list<RequestInterface> */
	private array $requests = [];
	/** @var list<int> */
	private array $sleeps = [];
	/** @var list<int> */
	private array $timeouts = [];
	private ThreadService&MockObject $threadService;
	private SendService $service;

	protected function setUp(): void {
		parent::setUp();
		$this->account = Account::fromRow(['id' => '7', 'user_id' => 'alice', 'mxid' => '@alice:example.org', 'status' => Account::STATUS_ACTIVE]);
		$this->accountService = $this->createMock(AccountService::class);
		$this->accountService->method('getForUser')->willReturnCallback(fn (string $userId): ?Account => match ($userId) {
			'alice' => $this->account,
			'bob' => Account::fromRow(['id' => '8', 'user_id' => 'bob', 'mxid' => '@bob:example.org', 'status' => Account::STATUS_ACTIVE]),
			default => null,
		});

		$http = new class($this) implements ClientInterface {
			public function __construct(
				private readonly SendServiceTest $test,
			) {
			}

			public function sendRequest(RequestInterface $request): ResponseInterface {
				return $this->test->respond($request);
			}
		};
		$this->accountService->method('getClient')->willReturnCallback(function (Account $account, int $timeout = 30) use ($http): Client {
			$this->timeouts[] = $timeout;
			$factory = new HttpFactory();
			$transport = new Transport('https://matrix.example.org', $http, $factory, $factory);
			$transport->setSleep(function (int $milliseconds): void {
				$this->sleeps[] = $milliseconds;
			});
			return (new Client($transport))->withAccessToken('syt_token');
		});

		$accountMapper = $this->createMock(AccountMapper::class);
		$accountMapper->method('getByUserId')->willReturnCallback(static fn (string $userId): Account => match ($userId) {
			'bob' => Account::fromRow(['id' => '8', 'user_id' => 'bob', 'mxid' => '@bob:example.org']),
			default => throw new DoesNotExistException(''),
		});

		$this->roomMapper = $this->createMock(MatrixRoomMapper::class);
		$this->roomMapper->method('getById')->with('100')->willReturnCallback(fn (): MatrixRoom => MatrixRoom::fromRow([
			'id' => '100',
			'account_id' => '7',
			'room_id' => 23,
			'matrix_room_id' => '!room:example.org',
			'encrypted' => $this->encrypted,
			'members_outdated' => $this->membersOutdated,
			'encryption_algorithm' => $this->encrypted ? $this->encryptionAlgorithm : null,
			'power_levels' => $this->powerLevels !== [] ? json_encode($this->powerLevels) : null,
			'creator' => '@carol:example.org',
		]));

		$this->memberMapper = $this->createMock(MatrixMemberMapper::class);

		$eventMapMapper = $this->createMock(EventMapMapper::class);
		$eventMapMapper->method('insertIfNew')->willReturnCallback(function (EventMap $eventMap): bool {
			if (isset($this->eventMaps[$eventMap->getEventId()])) {
				return false;
			}
			$this->eventMaps[$eventMap->getEventId()] = $eventMap;
			return true;
		});
		$eventMapMapper->method('findByEventId')->willReturnCallback(fn (string $matrixRoomId, string $eventId): ?EventMap => $this->eventMaps[$eventId] ?? null);
		$eventMapMapper->method('findByCommentId')->willReturnCallback(function (string $matrixRoomId, int $commentId): ?EventMap {
			foreach ($this->eventMaps as $eventMap) {
				if ($eventMap->getCommentId() === $commentId) {
					return $eventMap;
				}
			}
			return null;
		});

		$this->chatManager = $this->createMock(ChatManager::class);
		$this->roomSyncService = $this->createMock(RoomSyncService::class);
		$this->cryptoService = $this->createMock(CryptoService::class);
		$this->reactionManager = $this->createMock(ReactionManager::class);
		$this->commentsManager = $this->createMock(CommentsManager::class);
		$this->threadService = $this->createMock(ThreadService::class);
		$userManager = $this->createMock(IUserManager::class);
		$userManager->method('getDisplayName')->willReturnMap([['bob', 'Bob']]);
		$secureRandom = $this->createMock(ISecureRandom::class);
		$secureRandom->method('generate')->willReturn('transaction');
		$timeFactory = $this->createMock(ITimeFactory::class);
		$timeFactory->method('getDateTime')->willReturn(new \DateTime('2026-10-09 12:00:00'));
		$emojiHelper = $this->createMock(IEmojiHelper::class);
		$emojiHelper->method('isValidSingleEmoji')->willReturnCallback(static fn (string $emoji): bool => $emoji === '👍');
		$cacheFactory = $this->createMock(ICacheFactory::class);
		$cacheFactory->method('createDistributed')->willReturn(new ArrayCache(''));

		$this->room = $this->createMock(Room::class);
		$this->room->method('getObjectId')->willReturn('100');
		$this->participant = $this->createMock(Participant::class);
		$this->participant->method('getAttendee')->willReturn(Attendee::fromRow([
			'actor_type' => Attendee::ACTOR_USERS,
			'actor_id' => 'alice',
			'display_name' => 'Alice',
		]));

		$this->service = new SendService(
			$this->accountService,
			$accountMapper,
			$this->roomMapper,
			$this->memberMapper,
			$eventMapMapper,
			$this->roomSyncService,
			$this->cryptoService,
			$this->chatManager,
			$this->reactionManager,
			$this->commentsManager,
			$this->threadService,
			$userManager,
			$secureRandom,
			$timeFactory,
			$emojiHelper,
			$cacheFactory,
		);
	}

	public function respond(RequestInterface $request): ResponseInterface {
		$this->requests[] = $request;
		return array_shift($this->responses) ?? new Response(404);
	}

	private function json(int $status, array $body): Response {
		return new Response($status, ['Content-Type' => 'application/json'], json_encode($body, JSON_THROW_ON_ERROR));
	}

	/** Members of the room as the homeserver lists them, Alice joined and Bob invited */
	private function members(): Response {
		$member = static fn (string $mxid, string $membership): array => ['type' => 'm.room.member', 'state_key' => $mxid, 'content' => ['membership' => $membership]];
		return $this->json(200, ['chunk' => [
			$member('@alice:example.org', 'join'),
			$member('@bob:example.org', 'invite'),
			$member('@carol:example.org', 'ban'),
			$member('@dave:example.org', 'knock'),
		]]);
	}

	private function mapped(string $eventId, int $commentId, string $sender, string $type = 'm.room.message'): void {
		$this->eventMaps[$eventId] = EventMap::fromRow([
			'id' => '1' . $commentId,
			'matrix_room_id' => '100',
			'event_id' => $eventId,
			'event_type' => $type,
			'sender' => $sender,
			'comment_id' => $commentId,
		]);
	}

	private function comment(int $id, int $parentId = 0): IComment&MockObject {
		$comment = $this->createMock(IComment::class);
		$comment->method('getId')->willReturn((string)$id);
		$comment->method('getParentId')->willReturn((string)$parentId);
		$comment->method('getTopmostParentId')->willReturn((string)$parentId);
		return $comment;
	}

	private function requestBody(int $index): array {
		return json_decode((string)$this->requests[$index]->getBody(), true);
	}

	public function testSendMessage(): void {
		$parent = $this->comment(11);
		$this->mapped('$parent', 11, '@bob:example.org');
		$this->responses[] = $this->json(200, ['event_id' => '$sent']);
		$comment = $this->comment(12);
		$this->chatManager->expects(self::once())
			->method('sendMessage')
			->with($this->room, $this->participant, Attendee::ACTOR_USERS, 'alice', 'Hi @"bob", **welcome**', self::anything(), $parent, 'ref', true)
			->willReturn($comment);

		self::assertSame($comment, $this->service->sendMessage($this->room, $this->participant, 'Hi @"bob", **welcome**', $parent, 'ref', true));

		self::assertSame('PUT', $this->requests[0]->getMethod());
		self::assertSame('/_matrix/client/v3/rooms/%21room%3Aexample.org/send/m.room.message/nctransaction', $this->requests[0]->getUri()->getPath());
		self::assertSame([
			'msgtype' => 'm.text',
			'body' => 'Hi Bob, **welcome**',
			'format' => 'org.matrix.custom.html',
			'formatted_body' => 'Hi <a href="https://matrix.to/#/%40bob%3Aexample.org">Bob</a>, <strong>welcome</strong>',
			'm.mentions' => ['user_ids' => ['@bob:example.org']],
			'm.relates_to' => ['m.in_reply_to' => ['event_id' => '$parent']],
		], $this->requestBody(0));
		self::assertSame(12, $this->eventMaps['$sent']->getCommentId());
		self::assertSame('@alice:example.org', $this->eventMaps['$sent']->getSender());
	}

	public function testSendMessageToThread(): void {
		$this->mapped('$root', 11, '@bob:example.org');
		$this->threadService->method('validateThread')->with(23, 11)->willReturn(true);
		$this->room->method('getId')->willReturn(23);
		$this->responses[] = $this->json(200, ['event_id' => '$sent']);
		$this->chatManager->expects(self::once())
			->method('sendMessage')
			->with(self::anything(), self::anything(), self::anything(), self::anything(), 'Hi', self::anything(), null, '', false, true, 11, '')
			->willReturn($this->comment(12, 11));

		$this->service->sendMessage($this->room, $this->participant, 'Hi', null, '', false, 11);

		self::assertSame(['rel_type' => 'm.thread', 'event_id' => '$root', 'is_falling_back' => true, 'm.in_reply_to' => ['event_id' => '$root']], $this->requestBody(0)['m.relates_to']);
	}

	public function testReplyInsideOfThread(): void {
		$this->mapped('$root', 11, '@bob:example.org');
		$this->mapped('$parent', 12, '@bob:example.org');
		$this->threadService->method('validateThread')->willReturn(true);
		$this->responses[] = $this->json(200, ['event_id' => '$sent']);
		$this->chatManager->method('sendMessage')->willReturn($this->comment(13, 11));

		$this->service->sendMessage($this->room, $this->participant, 'Hi', $this->comment(12, 11), '', false);

		self::assertSame(['rel_type' => 'm.thread', 'event_id' => '$root', 'is_falling_back' => false, 'm.in_reply_to' => ['event_id' => '$parent']], $this->requestBody(0)['m.relates_to']);
	}

	public function testStartThread(): void {
		$this->responses[] = $this->json(200, ['event_id' => '$sent']);
		$this->threadService->expects(self::never())->method('validateThread');
		$this->chatManager->expects(self::once())
			->method('sendMessage')
			->with(self::anything(), self::anything(), self::anything(), self::anything(), 'Hi', self::anything(), null, '', false, true, Thread::THREAD_CREATE, 'Plans')
			->willReturn($this->comment(12));

		$this->service->sendMessage($this->room, $this->participant, 'Hi', null, '', false, Thread::THREAD_CREATE, 'Plans');

		self::assertArrayNotHasKey('m.relates_to', $this->requestBody(0));
	}

	public function testSendMessageAlreadyMirroredBySync(): void {
		$this->mapped('$sent', 12, '@alice:example.org');
		$comment = $this->comment(12);
		$this->commentsManager->method('get')->with('12')->willReturn($comment);
		$this->responses[] = $this->json(200, ['event_id' => '$sent']);
		$this->chatManager->expects(self::never())->method('sendMessage');

		self::assertSame($comment, $this->service->sendMessage($this->room, $this->participant, 'Hi', null, '', false));
	}

	public static function dataTextContent(): array {
		return [
			'plain text' => ['Hello', ['msgtype' => 'm.text', 'body' => 'Hello', 'm.mentions' => []]],
			'mention all' => ['Hello @all', ['msgtype' => 'm.text', 'body' => 'Hello @room', 'format' => 'org.matrix.custom.html', 'formatted_body' => 'Hello @room', 'm.mentions' => ['room' => true]]],
			'unknown user' => ['Hello @"carol"', ['msgtype' => 'm.text', 'body' => 'Hello @"carol"', 'm.mentions' => []]],
			'matrix user' => ['Hello @"matrix/@dave:example.org"', ['msgtype' => 'm.text', 'body' => 'Hello @dave:example.org', 'format' => 'org.matrix.custom.html', 'formatted_body' => 'Hello <a href="https://matrix.to/#/%40dave%3Aexample.org">@dave:example.org</a>', 'm.mentions' => ['user_ids' => ['@dave:example.org']]]],
		];
	}

	#[DataProvider('dataTextContent')]
	public function testGetTextContent(string $message, array $expected): void {
		self::assertSame($expected, json_decode(json_encode($this->service->getTextContent($message), JSON_THROW_ON_ERROR), true));
	}

	public function testEmptyMentionsAreSentAsObject(): void {
		self::assertStringContainsString('"m.mentions":{}', json_encode($this->service->getTextContent('Hello'), JSON_THROW_ON_ERROR));
	}

	public function testEncryptedRoomWithoutEncryptionIsRefused(): void {
		$this->encrypted = true;
		$this->cryptoService->method('isAvailable')->willReturn(false);

		$this->expectExceptionObject(new SendException('encrypted', 400));
		$this->service->sendMessage($this->room, $this->participant, 'Hi', null, '', false);
	}

	public function testEncryptedRoomWithUnknownAlgorithmIsRefused(): void {
		$this->encrypted = true;
		$this->encryptionAlgorithm = 'm.megolm.v2.unknown';
		$this->cryptoService->method('isAvailable')->willReturn(true);
		$this->cryptoService->expects(self::never())->method('encryptRoomEvent');
		$this->chatManager->expects(self::never())->method('sendMessage');

		$this->expectExceptionObject(new SendException('encrypted', 400));
		$this->service->sendMessage($this->room, $this->participant, 'Hi', null, '', false);
	}

	public function testMessageToEncryptedRoom(): void {
		$this->encrypted = true;
		$this->cryptoService->method('isAvailable')->willReturn(true);
		$this->cryptoService->expects(self::once())
			->method('encryptRoomEvent')
			->with($this->account, self::anything(), '!room:example.org', ['@alice:example.org', '@bob:example.org'], 'm.room.message', self::callback(static fn (array $content): bool => $content['body'] === 'Hi'))
			->willReturn(['algorithm' => 'm.megolm.v1.aes-sha2', 'ciphertext' => 'secret']);
		$this->responses[] = $this->members();
		$this->responses[] = $this->json(200, ['event_id' => '$sent']);
		$this->chatManager->expects(self::once())->method('sendMessage')->willReturn($this->comment(12));

		$this->service->sendMessage($this->room, $this->participant, 'Hi', null, '', false);

		self::assertSame('/_matrix/client/v3/rooms/%21room%3Aexample.org/members', $this->requests[0]->getUri()->getPath());
		self::assertSame('not_membership=leave', $this->requests[0]->getUri()->getQuery());
		self::assertSame('/_matrix/client/v3/rooms/%21room%3Aexample.org/send/m.room.encrypted/nctransaction', $this->requests[1]->getUri()->getPath());
		self::assertSame(['algorithm' => 'm.megolm.v1.aes-sha2', 'ciphertext' => 'secret'], $this->requestBody(1));
		self::assertSame('m.room.message', $this->eventMaps['$sent']->getEventType());
	}

	public function testMessageToEncryptedRoomUsesStoredMembers(): void {
		$this->encrypted = true;
		$this->membersOutdated = false;
		$member = static fn (string $mxid, string $membership): MatrixMember => MatrixMember::fromRow(['matrix_room_id' => '100', 'mxid' => $mxid, 'membership' => $membership]);
		$this->memberMapper->method('getForRoom')->with('100')->willReturn([
			'@alice:example.org' => $member('@alice:example.org', 'join'),
			'@bob:example.org' => $member('@bob:example.org', 'invite'),
			'@carol:example.org' => $member('@carol:example.org', 'ban'),
			'@erin:example.org' => $member('@erin:example.org', 'leave'),
		]);
		$this->cryptoService->method('isAvailable')->willReturn(true);
		$this->cryptoService->expects(self::once())
			->method('encryptRoomEvent')
			->with($this->account, self::anything(), '!room:example.org', ['@alice:example.org', '@bob:example.org'], 'm.room.message', self::anything())
			->willReturn(['algorithm' => 'm.megolm.v1.aes-sha2', 'ciphertext' => 'secret']);
		$this->responses[] = $this->json(200, ['event_id' => '$sent']);
		$this->chatManager->expects(self::once())->method('sendMessage')->willReturn($this->comment(12));

		$this->service->sendMessage($this->room, $this->participant, 'Hi', null, '', false);

		self::assertCount(1, $this->requests, 'The members are not fetched from the homeserver');
		self::assertSame('/_matrix/client/v3/rooms/%21room%3Aexample.org/send/m.room.encrypted/nctransaction', $this->requests[0]->getUri()->getPath());
	}

	public function testDeviceWithoutKeysCanNotSendToEncryptedRoom(): void {
		$this->encrypted = true;
		$this->cryptoService->method('isAvailable')->willReturn(true);
		$this->cryptoService->method('encryptRoomEvent')->willThrowException(new CryptoException('The device has no keys yet'));
		$this->responses[] = $this->members();
		$this->chatManager->expects(self::never())->method('sendMessage');

		$this->expectExceptionObject(new SendException('encrypted', 400));
		$this->service->sendMessage($this->room, $this->participant, 'Hi', null, '', false);
	}

	public function testDeleteMessageInEncryptedRoomIsNotEncrypted(): void {
		$this->encrypted = true;
		$this->cryptoService->method('isAvailable')->willReturn(false);
		$comment = $this->comment(11);
		$this->mapped('$original', 11, '@alice:example.org');
		$this->responses[] = $this->json(200, ['event_id' => '$redaction']);
		$this->cryptoService->expects(self::never())->method('encryptRoomEvent');
		$this->chatManager->expects(self::once())->method('deleteMessage')->willReturn($this->comment(12));

		$this->service->deleteMessage($this->room, $this->participant, $comment);

		self::assertStringContainsString('/redact/', $this->requests[0]->getUri()->getPath());
	}

	public function testRejectedTokenMarksAccount(): void {
		$this->responses[] = $this->json(401, ['errcode' => 'M_UNKNOWN_TOKEN', 'error' => 'Token expired']);
		$this->accountService->expects(self::once())->method('markTokenInvalid')->with($this->account, 'Token expired');
		$this->chatManager->expects(self::never())->method('sendMessage');

		$this->expectExceptionObject(new SendException('account', 403));
		$this->service->sendMessage($this->room, $this->participant, 'Hi', null, '', false);
	}

	public function testInactiveAccountIsRefused(): void {
		$this->account->setStatus(Account::STATUS_TOKEN_INVALID);

		$this->expectExceptionObject(new SendException('account', 403));
		$this->service->sendMessage($this->room, $this->participant, 'Hi', null, '', false);
	}

	public function testOtherAccountIsRefused(): void {
		$bob = $this->createMock(Participant::class);
		$bob->method('getAttendee')->willReturn(Attendee::fromRow(['actor_type' => Attendee::ACTOR_USERS, 'actor_id' => 'bob']));
		$this->chatManager->expects(self::never())->method('sendMessage');

		// Bob's account did not join the Matrix room of this conversation
		$this->expectExceptionObject(new SendException('account', 403));
		$this->service->sendMessage($this->room, $bob, 'Hi', null, '', false);
	}

	public function testServerErrorsAreRetried(): void {
		$this->responses = [
			$this->json(429, ['errcode' => 'M_LIMIT_EXCEEDED', 'error' => 'Slow down', 'retry_after_ms' => 300]),
			$this->json(502, ['errcode' => 'M_UNKNOWN', 'error' => 'Bad gateway']),
			$this->json(502, ['errcode' => 'M_UNKNOWN', 'error' => 'Bad gateway']),
		];
		$this->chatManager->expects(self::never())->method('sendMessage');

		try {
			$this->service->sendMessage($this->room, $this->participant, 'Hi', null, '', false);
			self::fail('Expected exception');
		} catch (SendException $e) {
			self::assertSame('matrix', $e->getMessage());
			self::assertSame(502, $e->getStatus());
		}
		self::assertCount(3, $this->requests);
		self::assertSame([300, 500], $this->sleeps);
		self::assertSame([], $this->eventMaps);
	}

	public function testEditMessage(): void {
		$comment = $this->comment(11);
		$this->mapped('$original', 11, '@alice:example.org');
		$this->responses[] = $this->json(200, ['event_id' => '$edit']);
		$systemMessage = $this->comment(12);
		$this->chatManager->expects(self::once())
			->method('editMessage')
			->with($this->room, $comment, $this->participant, self::anything(), 'Fixed')
			->willReturn($systemMessage);

		self::assertSame($systemMessage, $this->service->editMessage($this->room, $this->participant, $comment, 'Fixed'));
		self::assertSame([
			'msgtype' => 'm.text',
			'body' => '* Fixed',
			'm.mentions' => [],
			'm.new_content' => ['msgtype' => 'm.text', 'body' => 'Fixed', 'm.mentions' => []],
			'm.relates_to' => ['rel_type' => 'm.replace', 'event_id' => '$original'],
		], $this->requestBody(0));
		self::assertArrayHasKey('$edit', $this->eventMaps);
	}

	public function testEditMessageOfOtherSender(): void {
		$comment = $this->comment(11);
		$this->mapped('$original', 11, '@bob:example.org');
		$this->chatManager->expects(self::never())->method('editMessage');

		$this->expectExceptionObject(new SendException('permission', 403));
		$this->service->editMessage($this->room, $this->participant, $comment, 'Fixed');
	}

	public function testDeleteMessageOfOtherSenderRequiresPowerLevel(): void {
		$comment = $this->comment(11);
		$this->mapped('$original', 11, '@bob:example.org');
		$this->chatManager->expects(self::never())->method('deleteMessage');

		$this->expectExceptionObject(new SendException('permission', 403));
		$this->service->deleteMessage($this->room, $this->participant, $comment);
	}

	public function testDeleteMessageAsModerator(): void {
		$this->powerLevels = ['users' => ['@alice:example.org' => 50]];
		$comment = $this->comment(11);
		$this->mapped('$original', 11, '@bob:example.org');
		$this->responses[] = $this->json(200, ['event_id' => '$redaction']);
		$systemMessage = $this->comment(12);
		$this->chatManager->expects(self::once())->method('deleteMessage')->with($this->room, $comment, $this->participant)->willReturn($systemMessage);

		self::assertSame($systemMessage, $this->service->deleteMessage($this->room, $this->participant, $comment));
		self::assertSame('/_matrix/client/v3/rooms/%21room%3Aexample.org/redact/%24original/nctransaction', $this->requests[0]->getUri()->getPath());
		self::assertArrayHasKey('$redaction', $this->eventMaps);
	}

	public function testAddReaction(): void {
		$this->mapped('$original', 11, '@bob:example.org');
		$this->commentsManager->method('getReactionComment')->willThrowException(new NotFoundException());
		$this->responses[] = $this->json(200, ['event_id' => '$reaction']);
		$reaction = $this->comment(12);
		$this->reactionManager->expects(self::once())
			->method('addReactionMessage')
			->with($this->room, Attendee::ACTOR_USERS, 'alice', 'Alice', 11, '👍')
			->willReturn($reaction);

		self::assertSame($reaction, $this->service->addReaction($this->room, $this->participant, 11, '👍'));
		self::assertSame(['m.relates_to' => ['rel_type' => 'm.annotation', 'event_id' => '$original', 'key' => '👍']], $this->requestBody(0));
		self::assertSame(12, $this->eventMaps['$reaction']->getCommentId());
	}

	public function testAddExistingReactionIsNotSent(): void {
		$this->mapped('$original', 11, '@bob:example.org');
		$this->commentsManager->method('getReactionComment')->with(11, Attendee::ACTOR_USERS, 'alice', '👍')->willReturn($this->comment(12));

		$this->expectException(ReactionAlreadyExistsException::class);
		$this->service->addReaction($this->room, $this->participant, 11, '👍');
	}

	private function assertReactionIsNotSent(string $reaction, string $exception): void {
		$this->mapped('$original', 11, '@bob:example.org');
		$this->commentsManager->method('getReactionComment')->willThrowException(new NotFoundException());
		$this->reactionManager->expects(self::never())->method('addReactionMessage');

		try {
			$this->service->addReaction($this->room, $this->participant, 11, $reaction);
			self::fail('The reaction was accepted');
		} catch (ReactionNotSupportedException|ReactionOutOfContextException $e) {
			self::assertInstanceOf($exception, $e);
		}
		self::assertSame([], $this->requests);
	}

	public function testTextReactionIsNotSent(): void {
		$this->assertReactionIsNotSent('agreed', ReactionNotSupportedException::class);
	}

	public function testReactionToDeletedMessageIsNotSent(): void {
		$this->reactionManager->method('getCommentToReact')->with($this->room, '11')->willThrowException(new ReactionOutOfContextException());
		$this->assertReactionIsNotSent('👍', ReactionOutOfContextException::class);
	}

	public function testRemoveReaction(): void {
		$this->mapped('$original', 11, '@bob:example.org');
		$this->mapped('$reaction', 12, '@alice:example.org', 'm.reaction');
		$this->commentsManager->method('getReactionComment')->with(11, Attendee::ACTOR_USERS, 'alice', '👍')->willReturn($this->comment(12));
		$this->responses[] = $this->json(200, ['event_id' => '$redaction']);
		$this->reactionManager->expects(self::once())
			->method('deleteReactionMessage')
			->with($this->room, Attendee::ACTOR_USERS, 'alice', 'Alice', 11, '👍');

		$this->service->removeReaction($this->room, $this->participant, 11, '👍');
		self::assertSame('/_matrix/client/v3/rooms/%21room%3Aexample.org/redact/%24reaction/nctransaction', $this->requests[0]->getUri()->getPath());
	}

	public function testSendReadMarkerOnlyOnce(): void {
		$this->mapped('$message', 11, '@bob:example.org');
		$this->responses[] = $this->json(200, []);

		$this->service->sendReadMarker($this->room, $this->participant, 11);
		$this->service->sendReadMarker($this->room, $this->participant, 11);
		$this->service->sendReadMarker($this->room, $this->participant, 10);

		self::assertCount(1, $this->requests);
		self::assertSame('/_matrix/client/v3/rooms/%21room%3Aexample.org/read_markers', $this->requests[0]->getUri()->getPath());
		self::assertSame(['m.read' => '$message', 'm.fully_read' => '$message'], $this->requestBody(0));
	}

	public function testRenameRequiresPowerLevel(): void {
		$this->powerLevels = ['users' => ['@carol:example.org' => 100]];

		$this->expectExceptionObject(new SendException('permission', 403));
		$this->service->rename($this->room, $this->participant, 'Team');
	}

	public function testRenameInEncryptedRoom(): void {
		$this->encrypted = true;
		$this->powerLevels = ['users' => ['@alice:example.org' => 50]];
		$this->responses[] = $this->json(200, ['event_id' => '$name']);

		$this->service->rename($this->room, $this->participant, 'Team');

		self::assertSame('PUT', $this->requests[0]->getMethod());
		self::assertSame('/_matrix/client/v3/rooms/%21room%3Aexample.org/state/m.room.name/', $this->requests[0]->getUri()->getPath());
		self::assertSame(['name' => 'Team'], $this->requestBody(0));
	}

	public function testSetDescription(): void {
		$this->responses[] = $this->json(200, ['event_id' => '$topic']);

		$this->service->setDescription($this->room, $this->participant, 'About us');

		self::assertSame('/_matrix/client/v3/rooms/%21room%3Aexample.org/state/m.room.topic/', $this->requests[0]->getUri()->getPath());
		self::assertSame(['topic' => 'About us'], $this->requestBody(0));
	}

	public function testMuteConversation(): void {
		$this->responses[] = $this->json(200, []);

		$this->service->setNotificationLevel($this->room, $this->participant, Participant::NOTIFY_NEVER);

		self::assertSame('/_matrix/client/v3/pushrules/global/override/%21room%3Aexample.org', $this->requests[0]->getUri()->getPath());
		self::assertSame([
			'conditions' => [['kind' => 'event_match', 'key' => 'room_id', 'pattern' => '!room:example.org']],
			'actions' => [],
		], $this->requestBody(0));
	}

	public function testNotifyAboutAllMessages(): void {
		$this->responses[] = $this->json(200, []);
		$this->responses[] = $this->json(404, ['errcode' => 'M_NOT_FOUND', 'error' => 'Unknown rule']);

		$this->service->setNotificationLevel($this->room, $this->participant, Participant::NOTIFY_ALWAYS);

		self::assertSame('/_matrix/client/v3/pushrules/global/room/%21room%3Aexample.org', $this->requests[0]->getUri()->getPath());
		self::assertSame(['actions' => ['notify', ['set_tweak' => 'sound', 'value' => 'default']]], $this->requestBody(0));
		self::assertSame('DELETE', $this->requests[1]->getMethod());
		self::assertSame('/_matrix/client/v3/pushrules/global/override/%21room%3Aexample.org', $this->requests[1]->getUri()->getPath());
	}

	public function testNotifyAboutMentionsFails(): void {
		$this->responses[] = $this->json(200, []);
		$this->responses[] = $this->json(403, ['errcode' => 'M_FORBIDDEN', 'error' => 'No']);

		$this->expectExceptionObject(new SendException('permission', 403));
		$this->service->setNotificationLevel($this->room, $this->participant, Participant::NOTIFY_MENTION);
	}

	public function testInvite(): void {
		$this->responses[] = $this->json(200, []);

		$this->service->invite($this->room, $this->participant, 'bob');

		self::assertSame('/_matrix/client/v3/rooms/%21room%3Aexample.org/invite', $this->requests[0]->getUri()->getPath());
		self::assertSame(['user_id' => '@bob:example.org'], $this->requestBody(0));
	}

	public function testInviteUserWithoutAccount(): void {
		$this->expectExceptionObject(new SendException('account', 404));
		$this->service->invite($this->room, $this->participant, 'carol');
	}

	public function testKickRequiresHigherLevel(): void {
		$this->powerLevels = ['users' => ['@alice:example.org' => 50, '@bob:example.org' => 50]];

		$this->memberMapper->expects(self::never())->method('setMembership');

		$this->expectExceptionObject(new SendException('permission', 403));
		$this->service->kick($this->room, $this->participant, Attendee::fromRow(['actor_type' => Attendee::ACTOR_MATRIX, 'actor_id' => '@bob:example.org']));
	}

	public function testKickFailsKeepsMembership(): void {
		$this->powerLevels = ['users' => ['@alice:example.org' => 100]];
		$this->responses[] = $this->json(500, ['errcode' => 'M_UNKNOWN', 'error' => 'Oops']);
		$this->memberMapper->expects(self::never())->method('setMembership');

		$this->expectExceptionObject(new SendException('matrix', 502));
		$this->service->kick($this->room, $this->participant, Attendee::fromRow(['actor_type' => Attendee::ACTOR_MATRIX, 'actor_id' => '@bob:example.org']));
	}

	public function testKick(): void {
		$this->powerLevels = ['users' => ['@alice:example.org' => 100]];
		$this->responses[] = $this->json(200, []);
		$this->memberMapper->expects(self::once())->method('setMembership')->with(self::anything(), '@bob:example.org', 'leave');

		$this->service->kick($this->room, $this->participant, Attendee::fromRow(['actor_type' => Attendee::ACTOR_USERS, 'actor_id' => 'bob']));

		self::assertSame('/_matrix/client/v3/rooms/%21room%3Aexample.org/kick', $this->requests[0]->getUri()->getPath());
		self::assertSame(['user_id' => '@bob:example.org'], $this->requestBody(0));
	}

	public function testSetParticipantType(): void {
		$this->powerLevels = ['users' => ['@alice:example.org' => 100], 'users_default' => 0];
		$this->responses[] = $this->json(200, ['event_id' => '$powerLevels']);

		$this->service->setParticipantType($this->room, $this->participant, Attendee::fromRow(['actor_type' => Attendee::ACTOR_MATRIX, 'actor_id' => '@bob:example.org']), Participant::MODERATOR);

		self::assertSame('/_matrix/client/v3/rooms/%21room%3Aexample.org/state/m.room.power_levels/', $this->requests[0]->getUri()->getPath());
		self::assertSame(['users' => ['@alice:example.org' => 100, '@bob:example.org' => 50], 'users_default' => 0], $this->requestBody(0));
	}

	public function testSetParticipantTypeAboveOwnLevel(): void {
		$this->powerLevels = ['users' => ['@alice:example.org' => 50]];

		$this->expectExceptionObject(new SendException('permission', 403));
		$this->service->setParticipantType($this->room, $this->participant, Attendee::fromRow(['actor_type' => Attendee::ACTOR_MATRIX, 'actor_id' => '@bob:example.org']), Participant::OWNER);
	}

	public function testLeaveWhenAlreadyLeft(): void {
		$this->responses[] = $this->json(403, ['errcode' => 'M_FORBIDDEN', 'error' => 'User not in room']);
		$this->roomSyncService->expects(self::once())->method('leaveRoom')->with($this->account, '!room:example.org');

		$this->service->leave($this->room, $this->participant);
	}

	public function testLeaveFails(): void {
		$this->responses[] = $this->json(500, ['errcode' => 'M_UNKNOWN', 'error' => 'Oops']);
		$this->roomSyncService->expects(self::never())->method('leaveRoom');

		$this->expectExceptionObject(new SendException('matrix', 502));
		$this->service->leave($this->room, $this->participant);
	}

	private function file(): File&MockObject {
		$stream = fopen('php://memory', 'r+');
		fwrite($stream, 'cat');
		rewind($stream);
		$file = $this->createMock(File::class);
		$file->method('getName')->willReturn('cat.png');
		$file->method('getMimeType')->willReturn('image/png');
		$file->method('getSize')->willReturn(3);
		$file->method('fopen')->with('rb')->willReturn($stream);
		return $file;
	}

	private function shareComment(string $actorId = 'alice', int $parentId = 0): IComment&MockObject {
		$comment = $this->comment(12, $parentId);
		$comment->method('getActorType')->willReturn(Attendee::ACTOR_USERS);
		$comment->method('getActorId')->willReturn($actorId);
		return $comment;
	}

	public function testSendFile(): void {
		$this->responses[] = $this->json(200, ['content_uri' => 'mxc://example.org/abc']);
		$this->responses[] = $this->json(200, ['event_id' => '$file']);

		$this->service->sendFile($this->room, $this->shareComment(), $this->file(), 'Look');

		self::assertSame('POST', $this->requests[0]->getMethod());
		self::assertSame('/_matrix/media/v3/upload', $this->requests[0]->getUri()->getPath());
		self::assertSame('filename=cat.png', $this->requests[0]->getUri()->getQuery());
		self::assertSame('image/png', $this->requests[0]->getHeaderLine('Content-Type'));
		self::assertSame('cat', (string)$this->requests[0]->getBody());
		self::assertSame(3, $this->requests[0]->getBody()->getSize());
		self::assertSame([AccountService::MEDIA_TIMEOUT, 20], $this->timeouts);
		self::assertSame([
			'msgtype' => 'm.image',
			'body' => 'Look',
			'filename' => 'cat.png',
			'info' => ['mimetype' => 'image/png', 'size' => 3],
			'url' => 'mxc://example.org/abc',
		], $this->requestBody(1));
		self::assertSame(12, $this->eventMaps['$file']->getCommentId());
	}

	public function testSendFileToThread(): void {
		$this->mapped('$root', 11, '@bob:example.org');
		$this->threadService->method('validateThread')->willReturn(true);
		$root = $this->comment(11);
		$this->commentsManager->method('get')->with('11')->willReturn($root);
		$comment = $this->shareComment(parentId: 11);
		$this->responses[] = $this->json(200, ['content_uri' => 'mxc://example.org/abc']);
		$this->responses[] = $this->json(200, ['event_id' => '$file']);

		$this->service->sendFile($this->room, $comment, $this->file(), '');

		self::assertSame(['rel_type' => 'm.thread', 'event_id' => '$root', 'is_falling_back' => false, 'm.in_reply_to' => ['event_id' => '$root']], $this->requestBody(1)['m.relates_to']);
	}

	public function testSendFileToEncryptedRoom(): void {
		$this->encrypted = true;
		$this->cryptoService->method('isAvailable')->willReturn(true);
		$sentContent = null;
		$this->cryptoService->expects(self::once())
			->method('encryptRoomEvent')
			->willReturnCallback(function (Account $account, Client $client, string $roomId, array $members, string $type, array $content) use (&$sentContent): array {
				$sentContent = $content;
				return ['ciphertext' => 'secret'];
			});
		$this->responses[] = $this->json(200, ['content_uri' => 'mxc://example.org/encrypted']);
		$this->responses[] = $this->members();
		$this->responses[] = $this->json(200, ['event_id' => '$file']);

		$this->service->sendFile($this->room, $this->shareComment(), $this->file(), '');

		self::assertSame('/_matrix/media/v3/upload', $this->requests[0]->getUri()->getPath());
		self::assertSame('', $this->requests[0]->getUri()->getQuery(), 'The name of the file is not sent to the homeserver');
		self::assertSame('application/octet-stream', $this->requests[0]->getHeaderLine('Content-Type'));
		self::assertArrayNotHasKey('url', $sentContent);
		self::assertSame('mxc://example.org/encrypted', $sentContent['file']['url']);
		self::assertSame(['mimetype' => 'image/png', 'size' => 3], $sentContent['info']);

		$ciphertext = fopen('php://memory', 'r+b');
		fwrite($ciphertext, (string)$this->requests[0]->getBody());
		rewind($ciphertext);
		$plaintext = Attachment::decrypt($ciphertext, Attachment::getKeys($sentContent['file']));
		self::assertSame('cat', stream_get_contents($plaintext['stream']));
		self::assertSame('/_matrix/client/v3/rooms/%21room%3Aexample.org/send/m.room.encrypted/nctransaction', $this->requests[2]->getUri()->getPath());
	}

	public function testSendFileOfUserWithoutAccount(): void {
		$this->expectExceptionObject(new SendException('account', 403));
		$this->service->sendFile($this->room, $this->shareComment('carol'), $this->file(), '');
	}

	public function testSendFileToEncryptedRoomWithoutEncryption(): void {
		$this->encrypted = true;
		$this->cryptoService->method('isAvailable')->willReturn(false);

		$this->expectExceptionObject(new SendException('encrypted', 400));
		$this->service->sendFile($this->room, $this->shareComment(), $this->file(), '');
	}
}
