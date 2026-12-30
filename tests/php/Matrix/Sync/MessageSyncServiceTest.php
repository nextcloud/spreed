<?php

declare(strict_types=1);
/**
 * SPDX-FileCopyrightText: 2026 Nextcloud GmbH and Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\Talk\Tests\php\Matrix\Sync;

use OCA\Talk\Chat\ChatManager;
use OCA\Talk\Chat\CommentsManager;
use OCA\Talk\Chat\ReactionManager;
use OCA\Talk\Exceptions\ParticipantNotFoundException;
use OCA\Talk\Matrix\Client\Model\Event;
use OCA\Talk\Matrix\Model\Account;
use OCA\Talk\Matrix\Model\EventMap;
use OCA\Talk\Matrix\Model\EventMapMapper;
use OCA\Talk\Matrix\Model\MatrixMember;
use OCA\Talk\Matrix\Model\MatrixRoom;
use OCA\Talk\Matrix\Service\CryptoService;
use OCA\Talk\Matrix\Service\MediaService;
use OCA\Talk\Matrix\Sync\MessageSyncService;
use OCA\Talk\Model\Attendee;
use OCA\Talk\Model\Message;
use OCA\Talk\Participant;
use OCA\Talk\Room;
use OCA\Talk\Service\AttachmentService;
use OCA\Talk\Service\ParticipantService;
use OCA\Talk\Service\ThreadService;
use OCP\AppFramework\Utility\ITimeFactory;
use OCP\Comments\IComment;
use OCP\Comments\NotFoundException;
use OCP\Files\File;
use OCP\IEmojiHelper;
use OCP\IL10N;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\MockObject\MockObject;
use Psr\Log\LoggerInterface;
use Test\TestCase;

class MessageSyncServiceTest extends TestCase {
	private ChatManager&MockObject $chatManager;
	private ReactionManager&MockObject $reactionManager;
	private CommentsManager&MockObject $commentsManager;
	private ParticipantService&MockObject $participantService;
	private Room&MockObject $room;
	private MatrixRoom $matrixRoom;
	/** @var array<string, EventMap> */
	private array $eventMaps = [];
	/** @var array<string, IComment> */
	private array $comments = [];
	private ThreadService&MockObject $threadService;
	private EventMapMapper&MockObject $eventMapMapper;
	private CryptoService&MockObject $cryptoService;
	private MediaService&MockObject $mediaService;
	private AttachmentService&MockObject $attachmentService;
	private MessageSyncService $service;

	protected function setUp(): void {
		parent::setUp();
		$this->chatManager = $this->createMock(ChatManager::class);
		$this->reactionManager = $this->createMock(ReactionManager::class);
		$this->commentsManager = $this->createMock(CommentsManager::class);
		$this->commentsManager->method('get')->willReturnCallback(fn (string $id): IComment => $this->comments[$id] ?? throw new NotFoundException());
		$this->participantService = $this->createMock(ParticipantService::class);
		$this->participantService->method('getParticipantByActor')->willReturnCallback(fn (Room $room, string $actorType, string $actorId): Participant => match ($actorType . '/' . $actorId) {
			'matrix/@bob:example.org' => $this->participant(Attendee::ACTOR_MATRIX, '@bob:example.org', 'Bob'),
			'users/alice' => $this->participant(Attendee::ACTOR_USERS, 'alice', 'Alice'),
			default => throw new ParticipantNotFoundException(),
		});

		$this->threadService = $this->createMock(ThreadService::class);
		$eventMapMapper = $this->eventMapMapper = $this->createMock(EventMapMapper::class);
		$eventMapMapper->method('insertIfNew')->willReturnCallback(function (EventMap $eventMap): bool {
			if (isset($this->eventMaps[$eventMap->getEventId()])) {
				return false;
			}
			self::invokePrivate($eventMap, 'id', ['55']);
			$this->eventMaps[$eventMap->getEventId()] = $eventMap;
			return true;
		});
		$eventMapMapper->method('findByEventId')->willReturnCallback(function (string $matrixRoomId, string $eventId): ?EventMap {
			$eventMap = $this->eventMaps[$eventId] ?? null;
			return $eventMap?->getMatrixRoomId() === $matrixRoomId ? $eventMap : null;
		});

		$this->cryptoService = $this->createMock(CryptoService::class);
		$timeFactory = $this->createMock(ITimeFactory::class);
		$timeFactory->method('getDateTime')->willReturnCallback(static fn (string $time): \DateTime => new \DateTime($time));
		$emojiHelper = $this->createMock(IEmojiHelper::class);
		$emojiHelper->method('isValidSingleEmoji')->willReturnCallback(static fn (string $emoji): bool => in_array($emoji, ['👍', '🎉'], true));
		$l = $this->createMock(IL10N::class);
		$l->method('t')->willReturnArgument(0);
		$this->mediaService = $this->createMock(MediaService::class);
		$this->mediaService->method('encryptKeys')->willReturnCallback(static fn (string $mxc, ?array $keys): string => $mxc . '|' . implode('|', $keys ?? []));
		$this->attachmentService = $this->createMock(AttachmentService::class);

		$this->room = $this->createMock(Room::class);
		$this->matrixRoom = MatrixRoom::fromRow(['id' => '100', 'account_id' => '7', 'room_id' => 23, 'matrix_room_id' => '!room:example.org']);

		$this->service = new MessageSyncService(
			$this->chatManager,
			$this->reactionManager,
			$this->commentsManager,
			$this->participantService,
			$this->threadService,
			$this->mediaService,
			$this->attachmentService,
			$eventMapMapper,
			$this->cryptoService,
			$timeFactory,
			$emojiHelper,
			$l,
			$this->createMock(LoggerInterface::class),
		);
	}

	private function participant(string $actorType, string $actorId, string $displayName): Participant&MockObject {
		$participant = $this->createMock(Participant::class);
		$participant->method('getAttendee')->willReturn(Attendee::fromRow([
			'actor_type' => $actorType,
			'actor_id' => $actorId,
			'display_name' => $displayName,
		]));
		return $participant;
	}

	private function comment(int $id, string $verb = ChatManager::VERB_MESSAGE, string $actorType = Attendee::ACTOR_MATRIX, string $actorId = '@bob:example.org', string $message = '', int $parentId = 0): IComment&MockObject {
		$comment = $this->createMock(IComment::class);
		$comment->method('getId')->willReturn((string)$id);
		$comment->method('getVerb')->willReturn($verb);
		$comment->method('getActorType')->willReturn($actorType);
		$comment->method('getActorId')->willReturn($actorId);
		$comment->method('getMessage')->willReturn($message);
		$comment->method('getParentId')->willReturn((string)$parentId);
		$comment->method('getTopmostParentId')->willReturn((string)$parentId);
		$this->comments[(string)$id] = $comment;
		return $comment;
	}

	private function mapped(string $eventId, int $commentId, string $sender = '@bob:example.org', string $type = 'm.room.message', string $matrixRoomId = '100'): void {
		$eventMap = EventMap::fromRow([
			'id' => '1' . $commentId,
			'matrix_room_id' => $matrixRoomId,
			'event_id' => $eventId,
			'event_type' => $type,
			'sender' => $sender,
			'comment_id' => $commentId,
		]);
		$this->eventMaps[$eventId] = $eventMap;
	}

	private function storedFile(int $id, string $mimeType): File&MockObject {
		$file = $this->createMock(File::class);
		$file->method('getId')->willReturn($id);
		$file->method('getMimeType')->willReturn($mimeType);
		return $file;
	}

	private static function event(string $eventId, string $type, array $content, string $sender = '@bob:example.org', ?string $redacts = null): Event {
		return new Event($eventId, $type, $sender, $content, null, 1791460800000, $redacts);
	}

	/**
	 * @param list<Event> $timeline
	 */
	private function apply(array $timeline, bool $silent = false, bool $skipFailingEvents = false): int {
		$members = [
			'@bob:example.org' => MatrixMember::fromRow(['mxid' => '@bob:example.org', 'membership' => 'join', 'display_name' => 'Bob']),
			// Left before the conversation was mirrored, so no participant
			'@dave:example.org' => MatrixMember::fromRow(['mxid' => '@dave:example.org', 'membership' => 'leave', 'display_name' => 'Dave']),
		];
		$accounts = [
			'@alice:example.org' => Account::fromRow(['id' => '7', 'user_id' => 'alice', 'mxid' => '@alice:example.org']),
		];
		return $this->service->apply($this->room, $this->matrixRoom, $timeline, $members, $accounts, $silent, $skipFailingEvents);
	}

	public function testFailingEventIsUnclaimedAndStopsTheRoom(): void {
		$this->chatManager->expects(self::once())
			->method('sendMessage')
			->willThrowException(new \RuntimeException('Database error'));
		$this->eventMapMapper->expects(self::once())
			->method('delete')
			->with(self::callback(fn (EventMap $eventMap): bool => $eventMap === $this->eventMaps['$1']));

		$this->expectException(\RuntimeException::class);
		$this->apply([
			self::event('$1', 'm.room.message', ['msgtype' => 'm.text', 'body' => 'First']),
			self::event('$2', 'm.room.message', ['msgtype' => 'm.text', 'body' => 'Second']),
		]);
	}

	public function testFailingEventIsSkippedWhenAsked(): void {
		$this->chatManager->expects(self::exactly(2))
			->method('sendMessage')
			->willReturnCallback(fn (Room $room, ?Participant $participant, string $actorType, string $actorId, string $message): IComment => $message === 'First'
				? throw new \RuntimeException('Broken event')
				: $this->comment(12));
		$this->eventMapMapper->expects(self::never())->method('delete');

		self::assertSame(1, $this->apply([
			self::event('$1', 'm.room.message', ['msgtype' => 'm.text', 'body' => 'First']),
			self::event('$2', 'm.room.message', ['msgtype' => 'm.text', 'body' => 'Second']),
		], false, true));
		self::assertNull($this->eventMaps['$1']->getCommentId(), 'The skipped event stays claimed');
		self::assertSame(12, $this->eventMaps['$2']->getCommentId());
	}

	public function testMessage(): void {
		$this->chatManager->expects(self::once())
			->method('sendMessage')
			->willReturnCallback(function (Room $room, ?Participant $participant, string $actorType, string $actorId, string $message, \DateTime $creationDateTime, ?IComment $replyTo, string $referenceId, bool $silent): IComment {
				self::assertSame(Attendee::ACTOR_MATRIX, $actorType);
				self::assertSame('@bob:example.org', $actorId);
				self::assertSame('Hi @"alice", **welcome** @all', $message);
				self::assertSame(1791460800, $creationDateTime->getTimestamp());
				self::assertNull($replyTo);
				self::assertTrue($silent);
				return $this->comment(11);
			});

		self::assertSame(1, $this->apply([self::event('$message', 'm.room.message', [
			'msgtype' => 'm.text',
			'body' => 'Hi Alice, welcome @room',
			'format' => 'org.matrix.custom.html',
			'formatted_body' => 'Hi <a href="https://matrix.to/#/@alice:example.org">Alice</a>, <strong>welcome</strong> @room',
			'm.mentions' => ['room' => true],
		])], true));
		self::assertSame(11, $this->eventMaps['$message']->getCommentId());
	}

	public function testPillOfMatrixUserIsMention(): void {
		$this->chatManager->expects(self::once())
			->method('sendMessage')
			->willReturnCallback(function (Room $room, ?Participant $participant, string $actorType, string $actorId, string $message): IComment {
				self::assertSame('Hi @"matrix/@bob:example.org", @"matrix/@dave:example.org", @"matrix/@erin:example.org" and Mallory', $message, 'Members, former members and others become mentions, invalid IDs stay text');
				return $this->comment(11);
			});

		$this->apply([self::event('$message', 'm.room.message', [
			'msgtype' => 'm.text',
			'body' => 'Hi Bob, Dave, Erin and Mallory',
			'format' => 'org.matrix.custom.html',
			'formatted_body' => 'Hi <a href="https://matrix.to/#/@bob:example.org">Bob</a>, <a href="https://matrix.to/#/@dave:example.org">Dave</a>, <a href="https://matrix.to/#/@erin:example.org">Erin</a> and <a href="https://matrix.to/#/@mal%22lory:example.org">Mallory</a>',
		], '@alice:example.org')]);
	}

	public function testMessageFromLinkedUserReplyingWithFallback(): void {
		$parent = $this->comment(11);
		$this->mapped('$parent', 11);
		$this->chatManager->expects(self::once())
			->method('sendMessage')
			->willReturnCallback(function (Room $room, ?Participant $participant, string $actorType, string $actorId, string $message, \DateTime $creationDateTime, ?IComment $replyTo) use ($parent): IComment {
				self::assertSame(Attendee::ACTOR_USERS, $actorType);
				self::assertSame('alice', $actorId);
				self::assertSame('Thanks', $message);
				self::assertSame($parent, $replyTo);
				return $this->comment(12);
			});

		self::assertSame(1, $this->apply([self::event('$reply', 'm.room.message', [
			'msgtype' => 'm.text',
			'body' => "> <@bob:example.org> Hello\n\nThanks",
			'm.relates_to' => ['m.in_reply_to' => ['event_id' => '$parent']],
		], '@alice:example.org')]));
	}

	public function testEmoteAndEncryptedMessage(): void {
		$messages = [];
		$this->chatManager->expects(self::exactly(2))
			->method('sendMessage')
			->willReturnCallback(function (Room $room, ?Participant $participant, string $actorType, string $actorId, string $message) use (&$messages): IComment {
				$messages[] = $message;
				return $this->comment(10 + count($messages));
			});

		self::assertSame(2, $this->apply([
			self::event('$emote', 'm.room.message', ['msgtype' => 'm.emote', 'body' => 'waves']),
			self::event('$encrypted', 'm.room.encrypted', ['algorithm' => 'm.megolm.v1.aes-sha2', 'ciphertext' => 'abc', 'session_id' => 'session']),
		]));
		self::assertSame(['* Bob waves', 'Encrypted message, waiting for the key to decrypt it'], $messages);
		self::assertSame('session', $this->eventMaps['$encrypted']->getMegolmSession());
		self::assertSame(1791460800000, $this->eventMaps['$encrypted']->getOriginServerTs(), 'Kept to date the event once decrypted');
		self::assertSame(['algorithm' => 'm.megolm.v1.aes-sha2', 'ciphertext' => 'abc', 'session_id' => 'session'], json_decode((string)$this->eventMaps['$encrypted']->getCiphertext(), true));
		self::assertNull($this->eventMaps['$emote']->getCiphertext());
	}

	public function testPlaceholderShowsWhyTheKeyWasWithheld(): void {
		$this->cryptoService->method('getWithheldCode')->with('7', '!room:example.org', 'session', '@bob:example.org')->willReturn('m.unauthorised');
		$this->chatManager->expects(self::once())
			->method('sendMessage')
			->with($this->room, null, Attendee::ACTOR_MATRIX, '@bob:example.org', 'Encrypted message from before you joined, it can\'t be decrypted')
			->willReturn($this->comment(11));

		self::assertSame(1, $this->apply([self::event('$encrypted', 'm.room.encrypted', ['algorithm' => 'm.megolm.v1.aes-sha2', 'ciphertext' => 'abc', 'session_id' => 'session'])]));
	}

	public function testWithheldKeyUpdatesPlaceholder(): void {
		$placeholder = $this->comment(11);
		$this->mapped('$secret', 11);
		$placeholder->expects(self::once())->method('setMessage')->with('Encrypted message, the sender blocked this device');
		$this->commentsManager->expects(self::once())->method('save')->with($placeholder);

		$this->service->updatePlaceholder($this->eventMaps['$secret'], 'm.blacklisted');
	}

	public function testWithheldKeyDoesNotReplaceAnEdit(): void {
		$placeholder = $this->comment(11);
		$placeholder->method('getMetaData')->willReturn([Message::METADATA_LAST_EDITED_TIME => 1791460800]);
		$this->mapped('$secret', 11);
		$this->commentsManager->expects(self::never())->method('save');

		$this->service->updatePlaceholder($this->eventMaps['$secret'], 'm.blacklisted');
	}

	public function testEncryptedReactionWithoutKeyWaitsWithoutPlaceholder(): void {
		$this->chatManager->expects(self::never())->method('sendMessage');

		self::assertSame(0, $this->apply([self::event('$reaction', 'm.room.encrypted', [
			'algorithm' => 'm.megolm.v1.aes-sha2',
			'ciphertext' => 'abc',
			'session_id' => 'session',
			'm.relates_to' => ['rel_type' => 'm.annotation', 'event_id' => '$parent'],
		])]));
		self::assertNotNull($this->eventMaps['$reaction']->getCiphertext());
		self::assertNull($this->eventMaps['$reaction']->getCommentId());
	}

	public function testRedactedEncryptedEventGetsNoPlaceholder(): void {
		$this->chatManager->expects(self::never())->method('sendMessage');

		self::assertSame(0, $this->apply([self::event('$redacted', 'm.room.encrypted', [])]));
		self::assertNull($this->eventMaps['$redacted']->getCiphertext(), 'Not waiting for a key');
		self::assertNull($this->eventMaps['$redacted']->getMegolmSession());
	}

	public function testEncryptedReferenceGetsNoPlaceholder(): void {
		$this->chatManager->expects(self::never())->method('sendMessage');

		self::assertSame(0, $this->apply([self::event('$vote', 'm.room.encrypted', [
			'algorithm' => 'm.megolm.v1.aes-sha2',
			'ciphertext' => 'abc',
			'session_id' => 'session',
			'm.relates_to' => ['rel_type' => 'm.reference', 'event_id' => '$poll'],
		])]));
		self::assertNull($this->eventMaps['$vote']->getCommentId());
	}

	public function testReactionIsAppliedOnceDecrypted(): void {
		$this->comment(11);
		$this->mapped('$parent', 11);
		$this->mapped('$reaction', 0);
		$eventMap = $this->eventMaps['$reaction'];
		$eventMap->setCommentId(null);
		$eventMap->setCiphertext('{}');
		$this->reactionManager->expects(self::once())
			->method('addReactionMessage')
			->with($this->room, Attendee::ACTOR_MATRIX, '@bob:example.org', 'Bob', 11, '👍')
			->willReturn($this->comment(12, ChatManager::VERB_REACTION));
		$event = self::event('$reaction', 'm.room.encrypted', ['m.relates_to' => ['rel_type' => 'm.annotation', 'event_id' => '$parent', 'key' => '👍']])
			->withDecryptedContent('m.reaction', [], 'session', 7, 'senderkey', true);

		$this->service->applyDecrypted($this->room, $this->matrixRoom, $eventMap, $event, [], []);

		self::assertNull($eventMap->getCiphertext());
		self::assertSame(12, $eventMap->getCommentId(), 'A later redaction removes the reaction');
	}

	public function testEditIsAppliedOnceDecrypted(): void {
		$original = $this->comment(11);
		$this->mapped('$original', 11);
		$this->mapped('$edit', 0);
		$eventMap = $this->eventMaps['$edit'];
		$eventMap->setCommentId(null);
		$eventMap->setCiphertext('{}');
		$this->chatManager->expects(self::once())
			->method('editMessage')
			->with($this->room, $original, self::anything(), self::equalTo(new \DateTime('@1791460800')), 'Fixed typo')
			->willReturn($this->comment(12, ChatManager::VERB_SYSTEM));
		$this->chatManager->expects(self::never())->method('sendMessage');
		$event = self::event('$edit', 'm.room.encrypted', ['m.relates_to' => ['rel_type' => 'm.replace', 'event_id' => '$original']])
			->withDecryptedContent('m.room.message', [
				'msgtype' => 'm.text',
				'body' => '* Fixed typo',
				'm.new_content' => ['msgtype' => 'm.text', 'body' => 'Fixed typo'],
			], 'session', 7, 'senderkey', true);

		$this->service->applyDecrypted($this->room, $this->matrixRoom, $eventMap, $event, [], []);
	}

	public function testDecryptedEditIsNoNewMessage(): void {
		$original = $this->comment(11);
		$this->mapped('$original', 11);
		$this->chatManager->expects(self::never())->method('sendMessage');
		$this->chatManager->expects(self::once())
			->method('editMessage')
			->with($this->room, $original, self::anything(), self::anything(), 'Fixed typo')
			->willReturn($this->comment(12, ChatManager::VERB_SYSTEM));
		$event = self::event('$edit', 'm.room.encrypted', ['m.relates_to' => ['rel_type' => 'm.replace', 'event_id' => '$original']])
			->withDecryptedContent('m.room.message', [
				'msgtype' => 'm.text',
				'body' => '* Fixed typo',
				'm.new_content' => ['msgtype' => 'm.text', 'body' => 'Fixed typo'],
			], 'session', 7, 'senderkey', true);

		self::assertSame(0, $this->apply([$event]));
	}

	public function testRelationInsideEncryptedPayloadIsIgnored(): void {
		$this->comment(11);
		$this->mapped('$original', 11);
		$this->chatManager->expects(self::never())->method('editMessage');
		$this->chatManager->expects(self::once())->method('sendMessage')->willReturn($this->comment(12));
		$event = self::event('$message', 'm.room.encrypted', [])
			->withDecryptedContent('m.room.message', [
				'msgtype' => 'm.text',
				'body' => 'Hidden edit',
				'm.new_content' => ['msgtype' => 'm.text', 'body' => 'Hidden edit'],
				'm.relates_to' => ['rel_type' => 'm.replace', 'event_id' => '$original'],
			], 'session', 7, 'senderkey', true);

		self::assertSame(1, $this->apply([$event]));
	}

	public static function dataDecryptedMessageIsMarked(): array {
		return [
			'sent by the device itself' => [true],
			'forwarded or backed up key' => [false],
		];
	}

	#[DataProvider('dataDecryptedMessageIsMarked')]
	public function testDecryptedMessageIsMarked(bool $authenticated): void {
		$this->chatManager->expects(self::once())
			->method('sendMessage')
			->willReturnCallback(function (mixed ...$arguments) use ($authenticated): IComment {
				self::assertSame([Message::METADATA_MATRIX_AUTHENTICATED => $authenticated], $arguments[14]);
				return $this->comment(11);
			});
		$event = self::event('$secret', 'm.room.encrypted', [])->withDecryptedContent('m.room.message', ['msgtype' => 'm.text', 'body' => 'Secret'], 'session', 7, 'senderkey', $authenticated);

		self::assertSame(1, $this->apply([$event]));
	}

	public function testPlaintextAndPlaceholderAreNotMarked(): void {
		$this->chatManager->expects(self::exactly(2))
			->method('sendMessage')
			->willReturnCallback(function (mixed ...$arguments): IComment {
				// Only decrypted messages can be authenticated
				self::assertSame([], $arguments[14]);
				return $this->comment(11);
			});

		$this->apply([
			self::event('$plain', 'm.room.message', ['msgtype' => 'm.text', 'body' => 'Hello']),
			self::event('$encrypted', 'm.room.encrypted', ['algorithm' => 'm.megolm.v1.aes-sha2', 'ciphertext' => 'abc', 'session_id' => 'session']),
		]);
	}

	public function testDecryptedAttachmentIsMarked(): void {
		$this->mediaService->method('store')->willReturn($this->storedFile(42, 'image/jpeg'));
		$this->chatManager->expects(self::once())
			->method('addSystemMessage')
			->willReturnCallback(function (mixed ...$arguments): IComment {
				self::assertSame([Message::METADATA_MATRIX_AUTHENTICATED => false], $arguments[12]);
				return $this->comment(11, ChatManager::VERB_OBJECT_SHARED);
			});
		$event = self::event('$image', 'm.room.encrypted', [])->withDecryptedContent('m.room.message', ['msgtype' => 'm.image', 'body' => 'cat.jpg', 'url' => 'mxc://example.org/cat'], 'session', 7, 'senderkey', false);

		$this->apply([$event]);
	}

	public static function dataAuthenticityOfAttachment(): array {
		$file = [
			'url' => 'mxc://example.org/encrypted',
			'v' => 'v2',
			'key' => ['kty' => 'oct', 'alg' => 'A256CTR', 'k' => rtrim(strtr(base64_encode(str_repeat('k', 32)), '+/', '-_'), '='), 'ext' => true],
			'iv' => rtrim(base64_encode(str_repeat('i', 16)), '='),
			'hashes' => ['sha256' => rtrim(base64_encode(str_repeat('h', 32)), '=')],
		];
		return [
			'encrypted file' => [['file' => $file], true, true],
			'encrypted file, forwarded or backed up key' => [['file' => $file], false, false],
			'file is not encrypted' => [['url' => 'mxc://example.org/cat'], true, false],
		];
	}

	#[DataProvider('dataAuthenticityOfAttachment')]
	public function testAuthenticityOfAttachment(array $media, bool $authenticated, bool $expected): void {
		$this->chatManager->expects(self::once())
			->method('addSystemMessage')
			->willReturnCallback(function (mixed ...$arguments) use ($expected): IComment {
				self::assertSame([Message::METADATA_MATRIX_AUTHENTICATED => $expected], $arguments[12]);
				return $this->comment(11, ChatManager::VERB_OBJECT_SHARED);
			});
		$event = self::event('$image', 'm.room.encrypted', [])->withDecryptedContent('m.room.message', ['msgtype' => 'm.image', 'body' => 'cat.jpg', ...$media], 'session', 7, 'senderkey', $authenticated);

		$this->apply([$event], true);
	}

	#[DataProvider('dataAuthenticityOfAttachment')]
	public function testAuthenticityOfAttachmentDecryptedLater(array $media, bool $authenticated, bool $expected): void {
		$placeholder = $this->comment(11);
		$this->mapped('$image', 11);
		$placeholder->expects(self::once())->method('setMetaData')->with([Message::METADATA_MATRIX_AUTHENTICATED => $expected]);
		$event = self::event('$image', 'm.room.encrypted', [])->withDecryptedContent('m.room.message', ['msgtype' => 'm.image', 'body' => 'cat.jpg', ...$media], 'session', 7, 'senderkey', $authenticated);

		$this->service->applyDecrypted($this->room, $this->matrixRoom, $this->eventMaps['$image'], $event, [], []);
	}

	public function testDecryptedMessage(): void {
		$this->chatManager->expects(self::once())->method('sendMessage')->willReturn($this->comment(11));
		$event = self::event('$secret', 'm.room.encrypted', [])->withDecryptedContent('m.room.message', ['msgtype' => 'm.text', 'body' => 'Secret'], 'session', 7, 'senderkey', true);

		self::assertSame(1, $this->apply([$event]));
		self::assertSame('m.room.message', $this->eventMaps['$secret']->getEventType());
		self::assertSame('session', $this->eventMaps['$secret']->getMegolmSession());
		self::assertSame(7, $this->eventMaps['$secret']->getMegolmIndex());
		self::assertSame('senderkey', $this->eventMaps['$secret']->getMegolmSenderKey());
		self::assertTrue($this->eventMaps['$secret']->getAuthenticated());
		self::assertNull($this->eventMaps['$secret']->getCiphertext());
	}

	public function testReplayedMessageIsSkipped(): void {
		$this->eventMapMapper->method('isMegolmIndexUsed')->with('100', '$replay', '@bob:example.org', 'session', 7)->willReturn(true);
		$this->chatManager->expects(self::never())->method('sendMessage');
		$event = self::event('$replay', 'm.room.encrypted', [])->withDecryptedContent('m.room.message', ['msgtype' => 'm.text', 'body' => 'Secret'], 'session', 7, 'senderkey', true);

		self::assertSame(0, $this->apply([$event]));
	}

	public function testIndexUsedByAnotherUserIsNoReplay(): void {
		// Mallory reposted the ciphertext of Bob, decrypted with the copy of the session that her device shared
		$this->eventMapMapper->method('isMegolmIndexUsed')->willReturnCallback(
			static fn (string $matrixRoomId, string $eventId, string $sender, string $megolmSession, int $megolmIndex): bool => $sender === '@mallory:example.org',
		);
		$this->chatManager->expects(self::once())->method('sendMessage')->willReturn($this->comment(11));
		$event = self::event('$original', 'm.room.encrypted', [])->withDecryptedContent('m.room.message', ['msgtype' => 'm.text', 'body' => 'Secret'], 'session', 7, 'bobkey', true);

		self::assertSame(1, $this->apply([$event]));
	}

	public function testIndexUsedWithAnotherCopyOfTheSameUserIsReplay(): void {
		// A second copy of the session bound to Bob, e.g. from the key backup under another device of Bob
		$this->eventMapMapper->method('isMegolmIndexUsed')->with('100', '$replay', '@bob:example.org', 'session', 7)->willReturn(true);
		$this->chatManager->expects(self::never())->method('sendMessage');
		$event = self::event('$replay', 'm.room.encrypted', [])->withDecryptedContent('m.room.message', ['msgtype' => 'm.text', 'body' => 'Secret'], 'session', 7, 'otherkey', false);

		self::assertSame(0, $this->apply([$event]));
	}

	public function testPlaceholderIsReplacedByDecryptedMessage(): void {
		$placeholder = $this->comment(11);
		$this->mapped('$secret', 11);
		$eventMap = $this->eventMaps['$secret'];
		$eventMap->setCiphertext('{}');
		$this->eventMapMapper->expects(self::once())->method('update')->with($eventMap);
		$this->chatManager->expects(self::once())
			->method('editMessage')
			->with($this->room, $placeholder, self::isInstanceOf(Participant::class), self::callback(static fn (\DateTime $time): bool => $time->getTimestamp() === 1791460800), 'Secret');
		$event = self::event('$secret', 'm.room.encrypted', [])->withDecryptedContent('m.room.message', ['msgtype' => 'm.text', 'body' => 'Secret'], 'session', 7, 'senderkey', false);

		$this->service->applyDecrypted($this->room, $this->matrixRoom, $eventMap, $event, [], []);

		self::assertNull($eventMap->getCiphertext());
		self::assertSame(7, $eventMap->getMegolmIndex());
		self::assertSame('senderkey', $eventMap->getMegolmSenderKey());
		self::assertFalse($eventMap->getAuthenticated(), 'Decrypted with a forwarded or backed up key');
	}

	public function testEditedPlaceholderIsNotReplacedByDecryptedOriginal(): void {
		$placeholder = $this->comment(11);
		$placeholder->method('getMetaData')->willReturn([Message::METADATA_LAST_EDITED_TIME => 1791460800]);
		$this->mapped('$secret', 11);
		$eventMap = $this->eventMaps['$secret'];
		$eventMap->setCiphertext('{}');
		$this->chatManager->expects(self::never())->method('editMessage');
		$this->commentsManager->expects(self::never())->method('save');
		$event = self::event('$secret', 'm.room.encrypted', [])->withDecryptedContent('m.room.message', ['msgtype' => 'm.text', 'body' => 'Typo'], 'session', 7, 'senderkey', true);

		$this->service->applyDecrypted($this->room, $this->matrixRoom, $eventMap, $event, [], []);

		self::assertNull($eventMap->getCiphertext());
	}

	public function testPlaceholderOfEventThatIsNotMirroredIsDeleted(): void {
		$placeholder = $this->comment(11);
		$this->mapped('$call', 11);
		$this->chatManager->expects(self::once())
			->method('deleteMessage')
			->with($this->room, $placeholder, self::isInstanceOf(Participant::class), self::anything());
		$this->chatManager->expects(self::never())->method('editMessage');
		$event = self::event('$call', 'm.room.encrypted', [])->withDecryptedContent('m.call.invite', ['call_id' => '1'], 'session', 7, 'senderkey', true);

		$this->service->applyDecrypted($this->room, $this->matrixRoom, $this->eventMaps['$call'], $event, [], []);
	}

	public function testPlaceholderOfFormerMemberIsRemoved(): void {
		$this->comment(11, actorId: '@carol:example.org');
		$this->mapped('$call', 11, '@carol:example.org');
		$this->chatManager->expects(self::never())->method('deleteMessage');
		$this->commentsManager->expects(self::once())->method('delete')->with('11');
		$event = self::event('$call', 'm.room.encrypted', [], '@carol:example.org')->withDecryptedContent('m.call.invite', ['call_id' => '1'], 'session', 7, 'senderkey', true);

		$this->service->applyDecrypted($this->room, $this->matrixRoom, $this->eventMaps['$call'], $event, [], []);
	}

	public function testPlaceholderIsReplacedByDecryptedAttachment(): void {
		$placeholder = $this->comment(11);
		$this->mapped('$secret', 11);
		$placeholder->expects(self::once())->method('setVerb')->with(ChatManager::VERB_OBJECT_SHARED);
		$message = ['message' => 'file_shared', 'parameters' => ['name' => 'cat.jpg', 'metaData' => []]];
		$placeholder->expects(self::once())->method('setMessage')->with(json_encode($message));
		$this->commentsManager->expects(self::once())->method('save')->with($placeholder);
		$this->mediaService->expects(self::never())->method('store');
		$this->attachmentService->expects(self::once())->method('createAttachmentEntry')->with($this->room, $placeholder, 'file_shared', $message['parameters']);
		$this->chatManager->expects(self::never())->method('editMessage');
		$event = self::event('$secret', 'm.room.encrypted', [])->withDecryptedContent('m.room.message', ['msgtype' => 'm.image', 'body' => 'cat.jpg', 'url' => 'mxc://example.org/abc'], 'session', 7, 'senderkey', true);

		$this->service->applyDecrypted($this->room, $this->matrixRoom, $this->eventMaps['$secret'], $event, [], []);
		self::assertSame('mxc://example.org/abc|', $this->eventMaps['$secret']->getMediaKeys());
	}

	public function testAlreadyMirroredAndIgnoredEvents(): void {
		$this->mapped('$known', 11);
		$this->chatManager->expects(self::never())->method('sendMessage');

		self::assertSame(0, $this->apply([
			self::event('$known', 'm.room.message', ['msgtype' => 'm.text', 'body' => 'Again']),
			self::event('$call', 'm.call.invite', []),
			self::event('$redacted', 'm.room.message', []),
		]));
		self::assertArrayNotHasKey('$call', $this->eventMaps);
	}

	public function testEdit(): void {
		$original = $this->comment(11);
		$this->mapped('$original', 11);
		$this->chatManager->expects(self::once())
			->method('editMessage')
			->with($this->room, $original, self::anything(), self::anything(), 'Fixed **typo**')
			->willReturn($this->comment(12, ChatManager::VERB_SYSTEM));

		self::assertSame(0, $this->apply([self::event('$edit', 'm.room.message', [
			'msgtype' => 'm.text',
			'body' => '* Fixed typo',
			'm.new_content' => ['msgtype' => 'm.text', 'body' => 'Fixed typo', 'format' => 'org.matrix.custom.html', 'formatted_body' => 'Fixed <b>typo</b>'],
			'm.relates_to' => ['rel_type' => 'm.replace', 'event_id' => '$original'],
		])]));
	}

	/**
	 * @return IComment&MockObject The message that is added, it keeps the current time unless it is dated like the event
	 */
	private function addedComment(bool $likeEvent, string $verb = ChatManager::VERB_SYSTEM): IComment&MockObject {
		$comment = $this->comment(12, $verb);
		$comment->expects($likeEvent ? self::once() : self::never())->method('setCreationDateTime')->with(self::equalTo(new \DateTime('@1791460800')));
		$this->commentsManager->expects($likeEvent ? self::once() : self::never())->method('save')->with($comment);
		return $comment;
	}

	public static function dataPostedAt(): array {
		return [
			'live, open chats only get newer messages' => [MatrixRoom::HISTORY_COMPLETE, false],
			'import, paging through the chat goes by time' => [MatrixRoom::HISTORY_IMPORT, true],
			'gap, newer messages follow' => [MatrixRoom::HISTORY_GAP, true],
		];
	}

	#[DataProvider('dataPostedAt')]
	public function testTimeOfEdit(int $historyState, bool $likeEvent): void {
		$this->matrixRoom->setHistoryState($historyState);
		$original = $this->comment(11);
		$this->mapped('$original', 11);
		$this->chatManager->expects(self::once())
			->method('editMessage')
			->with($this->room, $original, self::anything(), self::equalTo(new \DateTime('@1791460800')), 'Fixed')
			->willReturn($this->addedComment($likeEvent));

		$this->apply([self::event('$edit', 'm.room.message', [
			'msgtype' => 'm.text',
			'body' => '* Fixed',
			'm.new_content' => ['msgtype' => 'm.text', 'body' => 'Fixed'],
			'm.relates_to' => ['rel_type' => 'm.replace', 'event_id' => '$original'],
		])]);
	}

	public static function dataAuthenticityOfEditedMessage(): array {
		return [
			'plaintext edit' => [true, true, null, false],
			'edit with a forwarded or backed up key' => [true, true, false, false],
			'authenticated edit' => [true, true, true, true],
			'authenticated edit of an unauthenticated message' => [true, false, true, true],
			'authenticated edit before the key of the message' => [true, null, true, true],
			'unauthenticated edit before the key of the message' => [true, null, false, false],
			'plaintext edit before the key of the message' => [true, null, null, false],
			'encrypted edit of a plaintext message' => [false, null, false, false],
			'plaintext edit after an authenticated edit of a plaintext message' => [false, true, null, false],
			'plaintext edit of a plaintext message' => [false, null, null, null],
		];
	}

	/**
	 * @param ?bool $message Status of the message before the edit, null when it has none
	 * @param ?bool $edit Whether the edit is authenticated, null when it was not encrypted
	 * @param ?bool $expected Status of the message after the edit, null when it has none
	 */
	#[DataProvider('dataAuthenticityOfEditedMessage')]
	public function testAuthenticityOfEditedMessage(bool $encrypted, ?bool $message, ?bool $edit, ?bool $expected): void {
		$this->assertAuthenticityOfEdit($this->comment(11), $encrypted, $message, $edit, $expected);
	}

	public static function dataAuthenticityOfEditedCaption(): array {
		return [
			'plaintext edit' => [true, true, null, false],
			'edit with a forwarded or backed up key' => [true, true, false, false],
			'authenticated edit' => [true, true, true, true],
			'authenticated edit of an unauthenticated file' => [true, false, true, false],
			'authenticated edit of a plaintext file' => [false, null, true, null],
		];
	}

	#[DataProvider('dataAuthenticityOfEditedCaption')]
	public function testAuthenticityOfEditedCaption(bool $encrypted, ?bool $message, ?bool $edit, ?bool $expected): void {
		$shared = $this->comment(11, ChatManager::VERB_OBJECT_SHARED, message: json_encode(['message' => 'file_shared', 'parameters' => []], JSON_THROW_ON_ERROR));
		$this->assertAuthenticityOfEdit($shared, $encrypted, $message, $edit, $expected, ['msgtype' => 'm.image', 'filename' => 'cat.jpg', 'body' => 'Fixed']);
	}

	private function assertAuthenticityOfEdit(IComment&MockObject $original, bool $encrypted, ?bool $message, ?bool $edit, ?bool $expected, array $newContent = ['msgtype' => 'm.text', 'body' => 'Fixed']): void {
		$this->mapped('$original', 11);
		$this->eventMaps['$original']->setMegolmSession($encrypted ? 'original' : null);
		$original->method('getMetaData')->willReturn([Message::METADATA_SILENT => true] + ($message === null ? [] : [Message::METADATA_MATRIX_AUTHENTICATED => $message]));
		$original->expects($expected === null ? self::never() : self::once())
			->method('setMetaData')
			->with([Message::METADATA_SILENT => true, Message::METADATA_MATRIX_AUTHENTICATED => $expected]);
		$this->chatManager->expects(self::once())
			->method('editMessage')
			->with($this->room, $original, self::anything(), self::anything(), 'Fixed')
			->willReturn($this->comment(12, ChatManager::VERB_SYSTEM));
		$content = ['m.new_content' => $newContent, 'm.relates_to' => ['rel_type' => 'm.replace', 'event_id' => '$original']];
		$event = self::event('$edit', 'm.room.message', $content);

		$this->apply([$edit === null ? $event : $event->withDecryptedContent('m.room.message', $content, 'session', 7, 'senderkey', $edit)]);
	}

	public function testDecryptedAttachmentReplacesTheAuthenticityOfAnEarlierEdit(): void {
		$placeholder = $this->comment(11);
		$placeholder->method('getMetaData')->willReturn([Message::METADATA_LAST_EDITED_TIME => 1791460801, Message::METADATA_MATRIX_AUTHENTICATED => true]);
		$this->mapped('$image', 11);
		$placeholder->expects(self::once())
			->method('setMetaData')
			->with([Message::METADATA_LAST_EDITED_TIME => 1791460801, Message::METADATA_MATRIX_AUTHENTICATED => false]);
		$this->commentsManager->expects(self::once())->method('save')->with($placeholder);
		$event = self::event('$image', 'm.room.encrypted', [])->withDecryptedContent('m.room.message', ['msgtype' => 'm.image', 'body' => 'cat.jpg', 'url' => 'mxc://example.org/cat'], 'session', 7, 'senderkey', false);

		$this->service->applyDecrypted($this->room, $this->matrixRoom, $this->eventMaps['$image'], $event, [], []);
	}

	#[DataProvider('dataPostedAt')]
	public function testTimeOfDeletion(int $historyState, bool $likeEvent): void {
		$this->matrixRoom->setHistoryState($historyState);
		$original = $this->comment(11);
		$this->mapped('$original', 11);
		$this->chatManager->expects(self::once())
			->method('deleteMessage')
			->with($this->room, $original, self::anything(), self::equalTo(new \DateTime('@1791460800')))
			->willReturn($this->addedComment($likeEvent));

		$this->apply([self::event('$redaction', 'm.room.redaction', [], '@bob:example.org', '$original')]);
	}

	#[DataProvider('dataPostedAt')]
	public function testTimeOfDecryptedPlaceholder(int $historyState, bool $likeEvent): void {
		$this->matrixRoom->setHistoryState($historyState);
		$placeholder = $this->comment(11);
		$this->mapped('$secret', 11);
		$this->chatManager->expects(self::once())
			->method('editMessage')
			->with($this->room, $placeholder, self::anything(), self::equalTo(new \DateTime('@1791460800')), 'Secret')
			->willReturn($this->addedComment($likeEvent));
		$event = self::event('$secret', 'm.room.encrypted', [])->withDecryptedContent('m.room.message', ['msgtype' => 'm.text', 'body' => 'Secret'], 'session', 7, 'senderkey', true);

		$this->service->applyDecrypted($this->room, $this->matrixRoom, $this->eventMaps['$secret'], $event, [], []);
	}

	#[DataProvider('dataPostedAt')]
	public function testTimeOfReactions(int $historyState, bool $likeEvent): void {
		$this->matrixRoom->setHistoryState($historyState);
		$this->comment(11);
		$this->mapped('$original', 11);
		$this->comment(13, ChatManager::VERB_REACTION, Attendee::ACTOR_MATRIX, '@bob:example.org', '🎉', 11);
		$this->mapped('$old', 13, '@bob:example.org', 'm.reaction');
		$this->reactionManager->expects(self::once())
			->method('addReactionMessage')
			->with($this->room, Attendee::ACTOR_MATRIX, '@bob:example.org', 'Bob', 11, '👍')
			->willReturn($this->addedComment($likeEvent, ChatManager::VERB_REACTION));
		$this->reactionManager->expects(self::once())
			->method('deleteReactionMessage')
			->with($this->room, Attendee::ACTOR_MATRIX, '@bob:example.org', 'Bob', 11, '🎉', Attendee::ACTOR_MATRIX, '@bob:example.org', $likeEvent ? self::equalTo(new \DateTime('@1791460800')) : null);

		$this->apply([
			self::event('$reaction', 'm.reaction', ['m.relates_to' => ['rel_type' => 'm.annotation', 'event_id' => '$original', 'key' => '👍']]),
			self::event('$redaction', 'm.room.redaction', [], '@bob:example.org', '$old'),
		]);
	}

	public function testOlderEditDecryptedLateIsIgnored(): void {
		$original = $this->comment(11);
		$original->method('getMetaData')->willReturn([Message::METADATA_LAST_EDITED_TIME => 1791460801]);
		$this->mapped('$original', 11);
		$this->chatManager->expects(self::never())->method('editMessage');

		self::assertSame(0, $this->apply([self::event('$edit', 'm.room.message', [
			'msgtype' => 'm.text',
			'body' => '* Older text',
			'm.new_content' => ['msgtype' => 'm.text', 'body' => 'Older text'],
			'm.relates_to' => ['rel_type' => 'm.replace', 'event_id' => '$original'],
		])]));
	}

	public function testCaptionEditOfAttachment(): void {
		$original = $this->comment(11, ChatManager::VERB_OBJECT_SHARED, message: json_encode(['message' => 'file_shared', 'parameters' => ['fileId' => '42']]));
		$this->mapped('$original', 11);
		$this->chatManager->expects(self::once())
			->method('editMessage')
			->with($this->room, $original, self::anything(), self::anything(), 'A cat')
			->willReturn($this->comment(12, ChatManager::VERB_SYSTEM));

		$this->apply([self::event('$edit', 'm.room.message', [
			'msgtype' => 'm.text',
			'body' => '* A cat',
			'm.new_content' => ['msgtype' => 'm.image', 'body' => 'A cat', 'filename' => 'cat.jpg', 'url' => 'mxc://example.org/abc'],
			'm.relates_to' => ['rel_type' => 'm.replace', 'event_id' => '$original'],
		])]);
	}

	public function testRemovedCaptionAndEditOfLocationAreIgnored(): void {
		$this->comment(11, ChatManager::VERB_OBJECT_SHARED, message: json_encode(['message' => 'file_shared', 'parameters' => ['fileId' => '42']]));
		$this->mapped('$file', 11);
		$this->comment(12, ChatManager::VERB_OBJECT_SHARED, message: json_encode(['message' => 'object_shared', 'parameters' => ['objectType' => 'geo-location']]));
		$this->mapped('$location', 12);
		$this->chatManager->expects(self::never())->method('editMessage');

		$this->apply([
			self::event('$edit1', 'm.room.message', [
				'msgtype' => 'm.text',
				'body' => '* cat.jpg',
				'm.new_content' => ['msgtype' => 'm.image', 'body' => 'cat.jpg', 'filename' => 'cat.jpg', 'url' => 'mxc://example.org/abc'],
				'm.relates_to' => ['rel_type' => 'm.replace', 'event_id' => '$file'],
			]),
			self::event('$edit2', 'm.room.message', [
				'msgtype' => 'm.text',
				'body' => '* Home',
				'm.new_content' => ['msgtype' => 'm.location', 'body' => 'Home', 'geo_uri' => 'geo:1,2'],
				'm.relates_to' => ['rel_type' => 'm.replace', 'event_id' => '$location'],
			]),
		]);
	}

	public function testEditOfOtherSenderIsIgnored(): void {
		$this->comment(11);
		$this->mapped('$original', 11, '@alice:example.org');
		$this->chatManager->expects(self::never())->method('editMessage');
		$this->chatManager->expects(self::never())->method('sendMessage');

		$this->apply([self::event('$edit', 'm.room.message', [
			'msgtype' => 'm.text',
			'body' => '* Hijacked',
			'm.new_content' => ['msgtype' => 'm.text', 'body' => 'Hijacked'],
			'm.relates_to' => ['rel_type' => 'm.replace', 'event_id' => '$original'],
		])]);
	}

	public function testReaction(): void {
		$this->comment(11);
		$this->mapped('$original', 11);
		$this->reactionManager->expects(self::once())
			->method('addReactionMessage')
			->with($this->room, Attendee::ACTOR_MATRIX, '@bob:example.org', 'Bob', 11, '👍')
			->willReturn($this->comment(12, ChatManager::VERB_REACTION));

		self::assertSame(0, $this->apply([self::event('$reaction', 'm.reaction', [
			'm.relates_to' => ['rel_type' => 'm.annotation', 'event_id' => '$original', 'key' => '👍'],
		])]));
		self::assertSame(12, $this->eventMaps['$reaction']->getCommentId());
	}

	private static function reaction(string $key, string $eventId = '$reaction'): Event {
		return self::event($eventId, 'm.reaction', ['m.relates_to' => ['rel_type' => 'm.annotation', 'event_id' => '$original', 'key' => $key]]);
	}

	public static function dataTextReaction(): array {
		return [
			'text' => ['agreed', 'agreed'],
			'several emojis' => ['👍👍', '👍👍'],
			'line breaks' => [" yes\n\n please ", 'yes please'],
			'too long' => [str_repeat('ä', 300), str_repeat('ä', 255)],
		];
	}

	#[DataProvider('dataTextReaction')]
	public function testTextReactionIsSystemMessage(string $key, string $expected): void {
		$original = $this->comment(11);
		$this->mapped('$original', 11);
		$this->reactionManager->expects(self::never())->method('addReactionMessage');
		$this->chatManager->expects(self::once())
			->method('addSystemMessage')
			->willReturnCallback(function (Room $room, ?Participant $participant, string $actorType, string $actorId, string $message, \DateTime $creationDateTime, bool $sendNotifications, ?string $referenceId, ?IComment $replyTo, bool $shouldSkipLastMessageUpdate, bool $silent, int $threadId, array $extraMetaData) use ($original, $expected): IComment {
				self::assertSame(Attendee::ACTOR_MATRIX, $actorType);
				self::assertSame('@bob:example.org', $actorId);
				self::assertSame(['message' => 'text_reaction', 'parameters' => ['reaction' => $expected]], json_decode($message, true));
				self::assertFalse($sendNotifications);
				self::assertSame($original, $replyTo);
				self::assertTrue($shouldSkipLastMessageUpdate);
				self::assertSame([], $extraMetaData);
				return $this->comment(12, ChatManager::VERB_SYSTEM);
			});

		self::assertSame(0, $this->apply([self::reaction($key)]));
		self::assertSame(12, $this->eventMaps['$reaction']->getCommentId());
	}

	public static function dataIgnoredTextReaction(): array {
		return [
			'empty' => [" \n", ChatManager::VERB_MESSAGE],
			'custom emoji' => ['mxc://example.org/party', ChatManager::VERB_MESSAGE],
			'deleted message' => ['agreed', ChatManager::VERB_MESSAGE_DELETED],
			'other reaction' => ['agreed', ChatManager::VERB_SYSTEM],
		];
	}

	#[DataProvider('dataIgnoredTextReaction')]
	public function testTextReactionIsIgnored(string $key, string $verb): void {
		$this->comment(11, $verb);
		$this->mapped('$original', 11);
		$this->chatManager->expects(self::never())->method('addSystemMessage');

		self::assertSame(0, $this->apply([self::reaction($key)]));
	}

	#[DataProvider('dataDecryptedMessageIsMarked')]
	public function testDecryptedTextReactionIsNotAuthenticated(bool $authenticated): void {
		$this->comment(11);
		$this->mapped('$original', 11);
		$this->chatManager->expects(self::once())
			->method('addSystemMessage')
			->willReturnCallback(function (mixed ...$arguments): IComment {
				self::assertSame([Message::METADATA_MATRIX_AUTHENTICATED => false], $arguments[12]);
				return $this->comment(12, ChatManager::VERB_SYSTEM);
			});
		$relation = ['m.relates_to' => ['rel_type' => 'm.annotation', 'event_id' => '$original', 'key' => 'agreed']];

		$this->apply([self::event('$reaction', 'm.room.encrypted', $relation)->withDecryptedContent('m.reaction', $relation, 'session', 7, 'senderkey', $authenticated)]);
	}

	#[DataProvider('dataPostedAt')]
	public function testTimeOfTextReaction(int $historyState, bool $likeEvent): void {
		$this->matrixRoom->setHistoryState($historyState);
		$this->comment(11);
		$this->mapped('$original', 11);
		$this->chatManager->expects(self::once())
			->method('addSystemMessage')
			->willReturnCallback(function (mixed ...$arguments) use ($likeEvent): IComment {
				self::assertSame($likeEvent, $arguments[5]->getTimestamp() === 1791460800);
				return $this->comment(12, ChatManager::VERB_SYSTEM);
			});

		$this->apply([self::reaction('agreed')]);
	}

	private static function stateEvent(string $type, array $content, ?array $previous, string $stateKey = '', string $sender = '@bob:example.org'): Event {
		return new Event('$state', $type, $sender, $content, $stateKey, 1791460800000, prevContent: $previous);
	}

	#[DataProvider('dataPostedAt')]
	public function testRoomChangeIsPosted(int $historyState, bool $likeEvent): void {
		$this->matrixRoom->setHistoryState($historyState);
		$this->chatManager->expects(self::once())
			->method('addSystemMessage')
			->willReturnCallback(function (mixed ...$arguments) use ($likeEvent): IComment {
				self::assertSame([Attendee::ACTOR_MATRIX, '@bob:example.org'], [$arguments[2], $arguments[3]]);
				self::assertSame(['message' => 'conversation_renamed', 'parameters' => ['newName' => 'New', 'oldName' => 'Old']], json_decode($arguments[4], true));
				self::assertSame($likeEvent, $arguments[5]->getTimestamp() === 1791460800);
				self::assertFalse($arguments[6], 'Nobody is notified');
				self::assertTrue($arguments[9], 'It is not the last message');
				return $this->comment(12, ChatManager::VERB_SYSTEM);
			});

		$event = self::stateEvent('m.room.name', ['name' => 'New'], ['name' => 'Old']);
		self::assertSame(0, $this->apply([$event]), 'It is no new message');
		self::assertSame(12, $this->eventMaps['$state']->getCommentId());
		$this->apply([$event]);
	}

	public function testRoomChangeOfLinkedAccount(): void {
		$this->chatManager->expects(self::once())
			->method('addSystemMessage')
			->willReturnCallback(function (mixed ...$arguments): IComment {
				self::assertSame([Attendee::ACTOR_USERS, 'alice'], [$arguments[2], $arguments[3]]);
				self::assertSame(['message' => 'user_added', 'parameters' => ['user' => 'alice', 'type' => 'users']], json_decode($arguments[4], true));
				return $this->comment(12, ChatManager::VERB_SYSTEM);
			});

		$this->apply([self::stateEvent('m.room.member', ['membership' => 'join'], ['membership' => 'invite'], '@alice:example.org', '@alice:example.org')]);
	}

	public static function dataPinnedMessageIsQuoted(): array {
		return [
			'message' => [ChatManager::VERB_MESSAGE, true],
			'system message' => [ChatManager::VERB_SYSTEM, false],
		];
	}

	#[DataProvider('dataPinnedMessageIsQuoted')]
	public function testPinnedMessageIsQuoted(string $verb, bool $quoted): void {
		$pinned = $this->comment(11, $verb);
		$this->mapped('$pinned', 11, '@bob:example.org');
		$this->chatManager->expects(self::once())
			->method('addSystemMessage')
			->willReturnCallback(function (mixed ...$arguments) use ($pinned, $quoted): IComment {
				self::assertSame(['message' => 'matrix_message_pinned', 'parameters' => []], json_decode($arguments[4], true));
				self::assertSame($quoted ? $pinned : null, $arguments[8]);
				return $this->comment(12, ChatManager::VERB_SYSTEM);
			});

		$this->apply([self::stateEvent('m.room.pinned_events', ['pinned' => ['$pinned']], null)]);
	}

	public function testRoomChangeNeverHasAnAttachment(): void {
		$this->chatManager->method('addSystemMessage')->willReturn($this->comment(12, ChatManager::VERB_SYSTEM));

		$this->apply([self::stateEvent('m.room.avatar', ['msgtype' => 'm.image', 'url' => 'mxc://example.org/avatar'], null)]);
		self::assertNull($this->eventMaps['$state']->getMediaKeys());
	}

	public function testRoomChangeWithoutMessageIsNotStored(): void {
		$this->chatManager->expects(self::never())->method('addSystemMessage');

		$this->apply([self::stateEvent('m.room.member', ['membership' => 'join', 'displayname' => 'Bob'], ['membership' => 'join', 'displayname' => 'Bob'], '@bob:example.org')]);
		self::assertSame([], $this->eventMaps);
	}

	public static function dataRedactionOfRoomChange(): array {
		return [
			'renamed' => ['m.room.name', true],
			'joined' => ['m.room.member', true],
			'roles' => ['m.room.power_levels', false],
			'encryption turned on' => ['m.room.encryption', false],
		];
	}

	#[DataProvider('dataRedactionOfRoomChange')]
	public function testRedactionOfRoomChange(string $type, bool $removed): void {
		$comment = $this->comment(12, ChatManager::VERB_SYSTEM, message: '{"message":"conversation_renamed","parameters":{"newName":"New","oldName":"Old"}}');
		$this->mapped('$state', 12, '@bob:example.org', $type);
		$comment->expects($removed ? self::once() : self::never())->method('setMessage')->with(self::logicalNot(self::stringContains('New')));
		$this->chatManager->expects($removed ? self::once() : self::never())
			->method('addSystemMessage')
			->willReturn($this->comment(13, ChatManager::VERB_SYSTEM));

		$this->apply([self::event('$redaction', 'm.room.redaction', [], '@bob:example.org', '$state')]);
	}

	public function testRedactionOfTextReaction(): void {
		$comment = $this->comment(12, ChatManager::VERB_SYSTEM, message: '{"message":"text_reaction","parameters":{"reaction":"agreed"}}', parentId: 11);
		$this->mapped('$reaction', 12, '@bob:example.org', 'm.reaction');
		$comment->expects(self::once())->method('setVerb')->with(ChatManager::VERB_REACTION_DELETED);
		$comment->expects(self::once())->method('setMessage')->with(self::logicalNot(self::stringContains('agreed')));
		$this->commentsManager->expects(self::once())->method('save')->with($comment);
		$this->chatManager->expects(self::never())->method('deleteMessage');
		$this->chatManager->expects(self::once())
			->method('addSystemMessage')
			->willReturnCallback(function (mixed ...$arguments) use ($comment): IComment {
				self::assertSame(['message' => 'message_deleted', 'parameters' => ['message' => '12']], json_decode($arguments[4], true));
				self::assertFalse($arguments[6]);
				self::assertSame($comment, $arguments[8]);
				self::assertTrue($arguments[9]);
				return $this->comment(13, ChatManager::VERB_SYSTEM);
			});

		$this->apply([self::event('$redaction', 'm.room.redaction', [], '@bob:example.org', '$reaction')]);
	}

	public function testRedactionOfOtherSystemMessageIsIgnored(): void {
		$this->comment(12, ChatManager::VERB_SYSTEM, message: '{"message":"user_added","parameters":{"user":"alice"}}');
		$this->mapped('$event', 12);
		$this->commentsManager->expects(self::never())->method('save');
		$this->chatManager->expects(self::never())->method('addSystemMessage');

		$this->apply([self::event('$redaction', 'm.room.redaction', [], '@bob:example.org', '$event')]);
	}

	public function testRedactionOfMessage(): void {
		$original = $this->comment(11);
		$this->mapped('$original', 11);
		$this->chatManager->expects(self::once())
			->method('deleteMessage')
			->with($this->room, $original, self::anything(), self::anything())
			->willReturn($this->comment(12, ChatManager::VERB_SYSTEM));

		$this->apply([self::event('$redaction', 'm.room.redaction', [], '@bob:example.org', '$original')]);
	}

	public function testRedactionOfEncryptedMessageDropsCiphertext(): void {
		$this->comment(11);
		$this->mapped('$secret', 11);
		$eventMap = $this->eventMaps['$secret'];
		$eventMap->setCiphertext('{}');
		$updated = [];
		$this->eventMapMapper->method('update')->willReturnCallback(static function (EventMap $entity) use (&$updated): EventMap {
			$updated[] = $entity;
			return $entity;
		});
		$this->chatManager->method('deleteMessage')->willReturn($this->comment(12, ChatManager::VERB_SYSTEM));

		$this->apply([self::event('$redaction', 'm.room.redaction', [], '@bob:example.org', '$secret')]);

		self::assertNull($eventMap->getCiphertext());
		self::assertContains($eventMap, $updated, 'The cleared ciphertext is stored');
	}

	public function testDeletedPlaceholderIsNotReplacedByDecryptedMessage(): void {
		$this->comment(11, ChatManager::VERB_MESSAGE_DELETED);
		$this->mapped('$secret', 11);
		$eventMap = $this->eventMaps['$secret'];
		$eventMap->setCiphertext('{}');
		$this->chatManager->expects(self::never())->method('editMessage');
		$this->commentsManager->expects(self::never())->method('save');
		$event = self::event('$secret', 'm.room.encrypted', [])->withDecryptedContent('m.room.message', ['msgtype' => 'm.text', 'body' => 'Secret'], 'session', 7, 'senderkey', true);

		$this->service->applyDecrypted($this->room, $this->matrixRoom, $eventMap, $event, [], []);

		self::assertNull($eventMap->getCiphertext());
	}

	public function testRedactionOfReaction(): void {
		$this->comment(12, ChatManager::VERB_REACTION, Attendee::ACTOR_MATRIX, '@bob:example.org', '👍', 11);
		$this->mapped('$reaction', 12, '@bob:example.org', 'm.reaction');
		$this->reactionManager->expects(self::once())
			->method('deleteReactionMessage')
			->with($this->room, Attendee::ACTOR_MATRIX, '@bob:example.org', 'Bob', 11, '👍', Attendee::ACTOR_MATRIX, '@bob:example.org');
		$this->chatManager->expects(self::never())->method('deleteMessage');

		$this->apply([self::event('$redaction', 'm.room.redaction', [], '@bob:example.org', '$reaction')]);
	}

	public function testRedactionOfReactionByModeratorIsAttributedToModerator(): void {
		$this->matrixRoom = MatrixRoom::fromRow(['id' => '100', 'room_id' => 23, 'matrix_room_id' => '!room:example.org', 'power_levels' => json_encode(['users' => ['@carol:example.org' => 50]])]);
		$this->comment(12, ChatManager::VERB_REACTION, Attendee::ACTOR_MATRIX, '@bob:example.org', '👍', 11);
		$this->mapped('$reaction', 12, '@bob:example.org', 'm.reaction');
		$this->reactionManager->expects(self::once())
			->method('deleteReactionMessage')
			->with($this->room, Attendee::ACTOR_MATRIX, '@bob:example.org', 'Bob', 11, '👍', Attendee::ACTOR_MATRIX, '@carol:example.org');

		$this->apply([self::event('$redaction', 'm.room.redaction', [], '@carol:example.org', '$reaction')]);
	}

	public function testRedactionByOtherSenderIsIgnored(): void {
		$this->comment(11, ChatManager::VERB_MESSAGE, Attendee::ACTOR_USERS, 'alice');
		$this->mapped('$original', 11, '@alice:example.org');
		$this->chatManager->expects(self::never())->method('deleteMessage');

		$this->apply([self::event('$redaction', 'm.room.redaction', [], '@bob:example.org', '$original')]);
	}

	public function testRedactionByModerator(): void {
		$this->matrixRoom = MatrixRoom::fromRow(['id' => '100', 'room_id' => 23, 'matrix_room_id' => '!room:example.org', 'power_levels' => json_encode(['users' => ['@bob:example.org' => 50]])]);
		$original = $this->comment(11, ChatManager::VERB_MESSAGE, Attendee::ACTOR_USERS, 'alice');
		$this->mapped('$original', 11, '@alice:example.org');
		$this->chatManager->expects(self::once())
			->method('deleteMessage')
			->with($this->room, $original, self::anything(), self::anything())
			->willReturn($this->comment(12, ChatManager::VERB_SYSTEM));

		$this->apply([self::event('$redaction', 'm.room.redaction', [], '@bob:example.org', '$original')]);
	}

	public function testEditOfFormerMember(): void {
		$original = $this->comment(11, ChatManager::VERB_MESSAGE, Attendee::ACTOR_MATRIX, '@dave:example.org');
		$this->mapped('$original', 11, '@dave:example.org');
		$this->chatManager->expects(self::once())
			->method('editMessage')
			->with($this->room, $original, self::callback(static fn (Participant $participant): bool => $participant->getAttendee()->getActorType() === Attendee::ACTOR_MATRIX
				&& $participant->getAttendee()->getActorId() === '@dave:example.org'
				&& !$participant->hasModeratorPermissions(false)), self::anything(), 'Fixed')
			->willReturn($this->comment(12, ChatManager::VERB_SYSTEM));

		$this->apply([self::event('$edit', 'm.room.message', [
			'msgtype' => 'm.text',
			'body' => '* Fixed',
			'm.new_content' => ['msgtype' => 'm.text', 'body' => 'Fixed'],
			'm.relates_to' => ['rel_type' => 'm.replace', 'event_id' => '$original'],
		], '@dave:example.org')]);
	}

	public function testRedactionByFormerMember(): void {
		$original = $this->comment(11, ChatManager::VERB_MESSAGE, Attendee::ACTOR_MATRIX, '@dave:example.org');
		$this->mapped('$original', 11, '@dave:example.org');
		$this->chatManager->expects(self::once())
			->method('deleteMessage')
			->with($this->room, $original, self::callback(static fn (Participant $participant): bool => $participant->getAttendee()->getActorId() === '@dave:example.org'), self::anything())
			->willReturn($this->comment(12, ChatManager::VERB_SYSTEM));

		$this->apply([self::event('$redaction', 'm.room.redaction', [], '@dave:example.org', '$original')]);
	}

	public function testReactionsOfFormerMemberUseTheMatrixName(): void {
		$this->comment(11);
		$this->mapped('$original', 11);
		$this->comment(13, ChatManager::VERB_REACTION, Attendee::ACTOR_MATRIX, '@dave:example.org', '🎉', 11);
		$this->mapped('$old', 13, '@dave:example.org', 'm.reaction');
		$this->reactionManager->expects(self::once())
			->method('addReactionMessage')
			->with($this->room, Attendee::ACTOR_MATRIX, '@dave:example.org', 'Dave', 11, '👍')
			->willReturn($this->comment(12, ChatManager::VERB_REACTION));
		$this->reactionManager->expects(self::once())
			->method('deleteReactionMessage')
			->with($this->room, Attendee::ACTOR_MATRIX, '@dave:example.org', 'Dave', 11, '🎉', Attendee::ACTOR_MATRIX, '@dave:example.org');

		$this->apply([
			self::event('$reaction', 'm.reaction', ['m.relates_to' => ['rel_type' => 'm.annotation', 'event_id' => '$original', 'key' => '👍']], '@dave:example.org'),
			self::event('$redaction', 'm.room.redaction', [], '@dave:example.org', '$old'),
		]);
	}

	public function testEventsOfOtherRoomsAreNotReferenced(): void {
		$this->comment(11);
		$this->mapped('$other', 11, '@bob:example.org', 'm.room.message', '200');
		$this->chatManager->expects(self::never())->method('deleteMessage');
		$this->chatManager->expects(self::never())->method('editMessage');
		$this->chatManager->expects(self::once())
			->method('sendMessage')
			->willReturnCallback(function (Room $room, ?Participant $participant, string $actorType, string $actorId, string $message, \DateTime $creationDateTime, ?IComment $replyTo): IComment {
				self::assertNull($replyTo);
				return $this->comment(12);
			});

		$this->apply([
			self::event('$reply', 'm.room.message', ['msgtype' => 'm.text', 'body' => 'Leak', 'm.relates_to' => ['m.in_reply_to' => ['event_id' => '$other']]]),
			self::event('$edit', 'm.room.message', [
				'msgtype' => 'm.text',
				'body' => '* Changed',
				'm.new_content' => ['msgtype' => 'm.text', 'body' => 'Changed'],
				'm.relates_to' => ['rel_type' => 'm.replace', 'event_id' => '$other'],
			]),
			self::event('$redaction', 'm.room.redaction', [], '@bob:example.org', '$other'),
		]);
	}

	public function testAttachment(): void {
		$this->mediaService->expects(self::once())
			->method('store')
			->with($this->room, $this->matrixRoom, 'mxc://example.org/abc', null, 'cat.jpg')
			->willReturn($this->storedFile(42, 'image/jpeg'));
		$this->chatManager->expects(self::never())->method('sendMessage');
		$this->chatManager->expects(self::once())
			->method('addSystemMessage')
			->willReturnCallback(function (Room $room, ?Participant $participant, string $actorType, string $actorId, string $message, \DateTime $creationDateTime, bool $sendNotifications): IComment {
				self::assertSame(Attendee::ACTOR_MATRIX, $actorType);
				self::assertTrue($sendNotifications);
				self::assertSame(['message' => 'file_shared', 'parameters' => ['fileId' => '42', 'metaData' => ['mimeType' => 'image/jpeg']]], json_decode($message, true));
				return $this->comment(11, ChatManager::VERB_OBJECT_SHARED);
			});

		self::assertSame(1, $this->apply([self::event('$image', 'm.room.message', ['msgtype' => 'm.image', 'body' => 'cat.jpg', 'url' => 'mxc://example.org/abc'])]));
		self::assertSame('mxc://example.org/abc|', $this->eventMaps['$image']->getMediaKeys());
	}

	public function testEncryptedAttachment(): void {
		$file = [
			'url' => 'mxc://example.org/encrypted',
			'v' => 'v2',
			'key' => ['kty' => 'oct', 'alg' => 'A256CTR', 'k' => rtrim(strtr(base64_encode(str_repeat('k', 32)), '+/', '-_'), '='), 'ext' => true],
			'iv' => rtrim(base64_encode(str_repeat('i', 16)), '='),
			'hashes' => ['sha256' => rtrim(base64_encode(str_repeat('h', 32)), '=')],
		];
		$this->mediaService->expects(self::once())
			->method('store')
			->with($this->room, $this->matrixRoom, 'mxc://example.org/encrypted', ['key' => str_repeat('k', 32), 'iv' => str_repeat('i', 16), 'sha256' => str_repeat('h', 32)], 'cat.jpg')
			->willReturn($this->storedFile(42, 'image/jpeg'));
		$this->chatManager->expects(self::once())
			->method('addSystemMessage')
			->willReturnCallback(function (Room $room, ?Participant $participant, string $actorType, string $actorId, string $message): IComment {
				self::assertSame(['fileId' => '42', 'metaData' => ['mimeType' => 'image/jpeg']], json_decode($message, true)['parameters'], 'The keys are not part of the message');
				return $this->comment(11, ChatManager::VERB_OBJECT_SHARED);
			});

		$this->apply([self::event('$image', 'm.room.message', ['msgtype' => 'm.image', 'body' => 'cat.jpg', 'info' => ['mimetype' => 'image/jpeg'], 'file' => $file])]);
		self::assertSame('mxc://example.org/encrypted|' . str_repeat('k', 32) . '|' . str_repeat('i', 16) . '|' . str_repeat('h', 32), $this->eventMaps['$image']->getMediaKeys());
	}

	public function testUnsupportedEncryptedAttachmentIsText(): void {
		$this->mediaService->expects(self::never())->method('store');
		$this->chatManager->expects(self::never())->method('addSystemMessage');
		$this->chatManager->expects(self::once())->method('sendMessage')->willReturn($this->comment(11));

		$this->apply([self::event('$image', 'm.room.message', ['msgtype' => 'm.image', 'body' => 'cat.jpg', 'file' => ['url' => 'mxc://example.org/encrypted', 'v' => 'v1']])]);
	}

	public function testAttachmentWithFileNameHasCaption(): void {
		$this->mediaService->expects(self::once())
			->method('store')
			->with($this->room, $this->matrixRoom, 'mxc://example.org/abc', null, 'report.pdf')
			->willReturn($this->storedFile(42, 'application/pdf'));
		$this->chatManager->expects(self::once())
			->method('addSystemMessage')
			->willReturnCallback(function (Room $room, ?Participant $participant, string $actorType, string $actorId, string $message): IComment {
				self::assertSame(['mimeType' => 'application/pdf', 'caption' => 'The report'], json_decode($message, true)['parameters']['metaData']);
				return $this->comment(11, ChatManager::VERB_OBJECT_SHARED);
			});

		$this->apply([self::event('$file', 'm.room.message', ['msgtype' => 'm.file', 'body' => 'The report', 'filename' => 'report.pdf', 'url' => 'mxc://example.org/abc'])]);
	}

	public function testAttachmentThatCanNotBeSavedIsUnavailableFile(): void {
		$this->mediaService->method('store')->willReturn(null);
		$this->chatManager->expects(self::never())->method('sendMessage');
		$this->chatManager->expects(self::once())
			->method('addSystemMessage')
			->willReturnCallback(function (Room $room, ?Participant $participant, string $actorType, string $actorId, string $message): IComment {
				self::assertSame(['message' => 'file_shared', 'parameters' => ['name' => 'report.pdf', 'metaData' => []]], json_decode($message, true));
				return $this->comment(11, ChatManager::VERB_OBJECT_SHARED);
			});

		$this->apply([self::event('$file', 'm.room.message', ['msgtype' => 'm.file', 'body' => 'report.pdf', 'url' => 'mxc://example.org/abc'])]);
	}

	public function testAttachmentInHistoryIsNotDownloaded(): void {
		$this->mediaService->expects(self::never())->method('store');
		$this->chatManager->expects(self::once())
			->method('addSystemMessage')
			->willReturnCallback(function (Room $room, ?Participant $participant, string $actorType, string $actorId, string $message): IComment {
				self::assertSame(['message' => 'file_shared', 'parameters' => ['name' => 'report.pdf', 'metaData' => ['caption' => 'The report']]], json_decode($message, true));
				return $this->comment(11, ChatManager::VERB_OBJECT_SHARED);
			});

		$this->apply([self::event('$file', 'm.room.message', ['msgtype' => 'm.file', 'body' => 'The report', 'filename' => 'report.pdf', 'url' => 'mxc://example.org/abc'])], true);
		self::assertSame('mxc://example.org/abc|', $this->eventMaps['$file']->getMediaKeys());
	}

	public function testTextAndEditHaveNoMediaKeys(): void {
		$this->chatManager->method('sendMessage')->willReturn($this->comment(12));

		$this->apply([
			self::event('$text', 'm.room.message', ['msgtype' => 'm.text', 'body' => 'Hello', 'url' => 'mxc://example.org/abc']),
			self::event('$edit', 'm.room.message', [
				'msgtype' => 'm.image',
				'body' => 'cat.jpg',
				'url' => 'mxc://example.org/other',
				'm.new_content' => ['msgtype' => 'm.image', 'body' => 'cat.jpg', 'url' => 'mxc://example.org/other'],
				'm.relates_to' => ['rel_type' => 'm.replace', 'event_id' => '$unknown'],
			]),
		]);
		self::assertNull($this->eventMaps['$text']->getMediaKeys());
		self::assertNull($this->eventMaps['$edit']->getMediaKeys());
	}

	public function testRedactionRemovesMediaKeys(): void {
		$this->comment(11, ChatManager::VERB_OBJECT_SHARED);
		$this->mapped('$image', 11);
		$this->eventMaps['$image']->setMediaKeys('keys');
		$this->chatManager->expects(self::once())->method('deleteMessage')->willReturn($this->comment(12, ChatManager::VERB_SYSTEM));

		$this->apply([self::event('$redaction', 'm.room.redaction', [], '@bob:example.org', '$image')]);
		self::assertNull($this->eventMaps['$image']->getMediaKeys());
	}

	/**
	 * @return array<string, mixed>
	 */
	private static function threadRelation(string $rootEventId, string $inReplyTo, bool $isFallingBack): array {
		return ['rel_type' => 'm.thread', 'event_id' => $rootEventId, 'is_falling_back' => $isFallingBack, 'm.in_reply_to' => ['event_id' => $inReplyTo]];
	}

	public function testFirstMessageInThreadCreatesThread(): void {
		$this->comment(11, message: 'Plans for Friday');
		$this->mapped('$root', 11);
		$this->threadService->method('validateThread')->with(23, 11)->willReturn(false);
		$this->room->method('getId')->willReturn(23);
		$this->threadService->expects(self::once())->method('createThread')->with($this->room, 11, 'Plans for Friday');
		$this->chatManager->expects(self::once())
			->method('sendMessage')
			->with($this->room, null, Attendee::ACTOR_MATRIX, '@bob:example.org', 'Pizza?', self::anything(), null, self::anything(), self::anything(), false, 11)
			->willReturn($this->comment(12, parentId: 11));

		$this->apply([self::event('$reply', 'm.room.message', ['msgtype' => 'm.text', 'body' => 'Pizza?', 'm.relates_to' => self::threadRelation('$root', '$root', true)])]);
	}

	public function testReplyInsideOfThread(): void {
		$this->comment(11, message: 'Plans for Friday');
		$this->mapped('$root', 11);
		$pizza = $this->comment(12, message: 'Pizza?', parentId: 11);
		$this->mapped('$pizza', 12);
		$this->threadService->method('validateThread')->willReturn(true);
		$this->threadService->expects(self::never())->method('createThread');
		$this->chatManager->expects(self::once())
			->method('sendMessage')
			->with($this->room, null, Attendee::ACTOR_MATRIX, '@bob:example.org', 'Yes', self::anything(), $pizza, self::anything(), self::anything(), false, 11)
			->willReturn($this->comment(13, parentId: 11));

		$this->apply([self::event('$yes', 'm.room.message', ['msgtype' => 'm.text', 'body' => 'Yes', 'm.relates_to' => self::threadRelation('$root', '$pizza', false)])]);
	}

	public function testThreadOfUnknownMessageBecomesReply(): void {
		$pizza = $this->comment(12, message: 'Pizza?');
		$this->mapped('$pizza', 12);
		$this->threadService->expects(self::never())->method('createThread');
		$this->chatManager->expects(self::once())
			->method('sendMessage')
			->with($this->room, null, Attendee::ACTOR_MATRIX, '@bob:example.org', 'Yes', self::anything(), $pizza, self::anything(), self::anything(), false, 0)
			->willReturn($this->comment(13, parentId: 12));

		$this->apply([self::event('$yes', 'm.room.message', ['msgtype' => 'm.text', 'body' => 'Yes', 'm.relates_to' => self::threadRelation('$old', '$pizza', true)])]);
	}

	public function testLocation(): void {
		$this->chatManager->expects(self::once())
			->method('addSystemMessage')
			->willReturnCallback(function (Room $room, ?Participant $participant, string $actorType, string $actorId, string $message): IComment {
				self::assertSame([
					'type' => 'geo-location',
					'id' => 'geo:52.52,13.405',
					'name' => 'Berlin',
					'latitude' => '52.52',
					'longitude' => '13.405',
				], json_decode($message, true)['parameters']['metaData']);
				return $this->comment(11, ChatManager::VERB_OBJECT_SHARED);
			});

		$this->apply([self::event('$location', 'm.room.message', ['msgtype' => 'm.location', 'body' => 'Berlin', 'geo_uri' => 'geo:52.52,13.405'])]);
	}

	public function testAttachmentWithoutContentUriIsText(): void {
		$this->chatManager->expects(self::never())->method('addSystemMessage');
		$this->chatManager->expects(self::once())
			->method('sendMessage')
			->willReturnCallback(function (Room $room, ?Participant $participant, string $actorType, string $actorId, string $message): IComment {
				self::assertSame('secret.pdf', $message);
				return $this->comment(11);
			});

		$this->apply([self::event('$file', 'm.room.message', ['msgtype' => 'm.file', 'body' => 'secret.pdf', 'file' => ['url' => 'mxc://example.org/encrypted']])]);
	}
}
