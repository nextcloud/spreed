<?php

declare(strict_types=1);
/**
 * SPDX-FileCopyrightText: 2026 Nextcloud GmbH and Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\Talk\Tests\php\Matrix\Service;

use OC\Comments\Comment;
use OCA\Talk\Chat\ChatManager;
use OCA\Talk\Chat\CommentsManager;
use OCA\Talk\Config;
use OCA\Talk\Matrix\BackgroundJob\MatrixAttachmentDownload;
use OCA\Talk\Matrix\Model\EventMap;
use OCA\Talk\Matrix\Model\EventMapMapper;
use OCA\Talk\Matrix\Model\MatrixRoom;
use OCA\Talk\Matrix\Model\MatrixRoomMapper;
use OCA\Talk\Matrix\Service\AttachmentLoader;
use OCA\Talk\Matrix\Service\ExclusiveLock;
use OCA\Talk\Matrix\Service\MediaService;
use OCA\Talk\Model\Attendee;
use OCA\Talk\Room;
use OCA\Talk\Service\AttachmentService;
use OCP\AppFramework\Utility\ITimeFactory;
use OCP\BackgroundJob\IJobList;
use OCP\Comments\IComment;
use OCP\Files\File;
use OCP\Lock\LockedException;
use PHPUnit\Framework\MockObject\MockObject;
use Test\TestCase;

class AttachmentLoaderTest extends TestCase {
	private const MISSING = '{"message":"file_shared","parameters":{"name":"cat.jpg","metaData":{"caption":"My cat"}}}';
	private const LOADED = '{"message":"file_shared","parameters":{"metaData":{"caption":"My cat","mimeType":"image\/jpeg"},"fileId":"42"}}';

	private CommentsManager&MockObject $commentsManager;
	private ChatManager&MockObject $chatManager;
	private AttachmentService&MockObject $attachmentService;
	private MediaService&MockObject $mediaService;
	private ExclusiveLock&MockObject $lock;
	private IJobList&MockObject $jobList;
	private Room&MockObject $room;
	private AttachmentLoader $loader;
	private bool $enabled = true;
	private int $now = 1000;
	/** @var array<int, string> Messages in the database */
	private array $messages = [];
	private string $verb = ChatManager::VERB_OBJECT_SHARED;

	protected function setUp(): void {
		parent::setUp();
		$talkConfig = $this->createMock(Config::class);
		$talkConfig->method('isMatrixEnabled')->willReturnCallback(fn (): bool => $this->enabled);
		$matrixRoomMapper = $this->createMock(MatrixRoomMapper::class);
		$matrixRoomMapper->method('getById')->with('100')->willReturn(MatrixRoom::fromRow(['id' => '100']));
		$eventMapMapper = $this->createMock(EventMapMapper::class);
		$eventMapMapper->method('findWithMediaKeys')->willReturnCallback(static function (string $matrixRoomId, array $commentIds): array {
			self::assertSame('100', $matrixRoomId);
			$eventMaps = [];
			foreach ($commentIds as $commentId) {
				$eventMaps[$commentId] = EventMap::fromRow(['id' => '5' . $commentId, 'comment_id' => $commentId, 'media_keys' => 'keys-' . $commentId]);
			}
			return $eventMaps;
		});
		$this->commentsManager = $this->createMock(CommentsManager::class);
		$this->commentsManager->method('getCommentsById')->willReturnCallback(fn (array $ids): array => isset($this->messages[(int)$ids[0]]) ? [(int)$ids[0] => $this->comment((int)$ids[0])] : []);
		$this->chatManager = $this->createMock(ChatManager::class);
		$this->attachmentService = $this->createMock(AttachmentService::class);
		$this->mediaService = $this->createMock(MediaService::class);
		$this->lock = $this->createMock(ExclusiveLock::class);
		$this->jobList = $this->createMock(IJobList::class);
		$timeFactory = $this->createMock(ITimeFactory::class);
		$timeFactory->method('getTime')->willReturnCallback(fn (): int => $this->now);
		$timeFactory->method('getDateTime')->willReturn(new \DateTime('@1000'));
		$this->room = $this->createMock(Room::class);
		$this->room->method('getId')->willReturn(23);
		$this->room->method('getObjectId')->willReturn('100');

		$this->loader = new AttachmentLoader(
			$talkConfig,
			$matrixRoomMapper,
			$eventMapMapper,
			$this->commentsManager,
			$this->chatManager,
			$this->attachmentService,
			$this->mediaService,
			$this->lock,
			$this->jobList,
			$timeFactory,
		);
	}

	private function unlocked(): void {
		$this->lock->method('run')->willReturnCallback(static fn (string $key, \Closure $callback): mixed => $callback());
	}

	private function savesMessages(): void {
		$this->commentsManager->method('save')->willReturnCallback(function (IComment $comment): bool {
			$this->messages[(int)$comment->getId()] = $comment->getMessage();
			return true;
		});
	}

	private function comment(int $id): IComment {
		return new Comment([
			'id' => (string)$id,
			'verb' => $this->verb,
			'actorType' => Attendee::ACTOR_MATRIX,
			'actorId' => '@bob:example.org',
			'message' => $this->messages[$id],
		]);
	}

	private function file(): File&MockObject {
		$file = $this->createMock(File::class);
		$file->method('getId')->willReturn(42);
		$file->method('getMimeType')->willReturn('image/jpeg');
		return $file;
	}

	public function testLoadsMissingAttachments(): void {
		$this->unlocked();
		$this->savesMessages();
		$this->messages = [11 => self::MISSING, 12 => self::LOADED, 13 => 'Hello'];
		$this->mediaService->expects(self::once())
			->method('storeWithEncryptedKeys')
			->with($this->room, self::anything(), 'keys-11', 'cat.jpg', 1000 + AttachmentLoader::REQUEST_BUDGET)
			->willReturn($this->file());
		$this->attachmentService->expects(self::once())
			->method('createAttachmentEntry')
			->with($this->room, self::anything(), 'file_shared', ['metaData' => ['caption' => 'My cat', 'mimeType' => 'image/jpeg'], 'fileId' => '42']);
		$this->chatManager->expects(self::never())->method('addSystemMessage');
		$this->jobList->expects(self::never())->method('add');

		$comments = $this->loader->load($this->room, [$this->comment(13), $this->comment(12), $this->comment(11)]);

		self::assertSame(['Hello', self::LOADED, self::LOADED], array_map(static fn (IComment $comment): string => $comment->getMessage(), $comments));
		self::assertSame(self::LOADED, $this->messages[11]);
	}

	public function testDisabledIntegration(): void {
		$this->enabled = false;
		$this->messages = [11 => self::MISSING];
		$this->mediaService->expects(self::never())->method('storeWithEncryptedKeys');
		$comments = [$this->comment(11)];

		self::assertSame($comments, $this->loader->load($this->room, $comments));
	}

	public function testFailedAttachmentIsTriedAgainWhenLoadedAgain(): void {
		$this->unlocked();
		$this->savesMessages();
		$this->messages = [11 => self::MISSING];
		$this->mediaService->expects(self::exactly(2))->method('storeWithEncryptedKeys')->willReturnOnConsecutiveCalls(null, $this->file());
		$this->jobList->expects(self::never())->method('add');

		self::assertSame(self::MISSING, $this->loader->load($this->room, [$this->comment(11)])[0]->getMessage());
		self::assertSame(self::LOADED, $this->loader->load($this->room, [$this->comment(11)])[0]->getMessage());
	}

	public function testRemainingAttachmentsAreLeftToTheJob(): void {
		$this->unlocked();
		$this->savesMessages();
		$this->messages = [11 => self::MISSING, 12 => self::MISSING, 13 => self::MISSING];
		$this->mediaService->expects(self::exactly(2))
			->method('storeWithEncryptedKeys')
			->willReturnCallback(function (Room $room, MatrixRoom $matrixRoom, string $keys): ?File {
				if ($keys === 'keys-13') {
					return $this->file();
				}
				// Aborted at the deadline
				$this->now += AttachmentLoader::REQUEST_BUDGET;
				return null;
			});
		$this->jobList->expects(self::once())->method('add')->with(MatrixAttachmentDownload::class, ['room' => 23, 'comments' => [12, 11]]);

		$this->loader->load($this->room, [$this->comment(11), $this->comment(12), $this->comment(13)]);
		self::assertSame([11 => self::MISSING, 12 => self::MISSING, 13 => self::LOADED], $this->messages);
	}

	public function testAttachmentLoadedByAnotherClientIsLeftToTheJob(): void {
		$this->lock->method('run')->willThrowException(new LockedException('attachment'));
		$this->messages = [11 => self::MISSING];
		$this->jobList->expects(self::once())->method('add')->with(MatrixAttachmentDownload::class, ['room' => 23, 'comments' => [11]]);

		$this->loader->load($this->room, [$this->comment(11)]);
	}

	public function testMessageDeletedDuringTheDownload(): void {
		$this->unlocked();
		$this->messages = [11 => self::MISSING];
		$file = $this->file();
		$file->expects(self::once())->method('delete');
		$this->mediaService->method('storeWithEncryptedKeys')->willReturnCallback(function () use ($file): File {
			$this->verb = ChatManager::VERB_MESSAGE_DELETED;
			$this->messages[11] = '{"deleted_by_type":"matrix"}';
			return $file;
		});
		$this->commentsManager->expects(self::never())->method('save');

		$comments = $this->loader->load($this->room, [$this->comment(11)]);
		self::assertSame(ChatManager::VERB_MESSAGE_DELETED, $comments[0]->getVerb());
	}

	public function testCaptionEditedDuringTheDownloadIsKept(): void {
		$this->unlocked();
		$this->savesMessages();
		$this->messages = [11 => self::MISSING];
		$this->mediaService->method('storeWithEncryptedKeys')->willReturnCallback(function (): File {
			$this->messages[11] = str_replace('My cat', 'Our cat', self::MISSING);
			return $this->file();
		});

		$this->loader->load($this->room, [$this->comment(11)]);
		self::assertSame(str_replace('My cat', 'Our cat', self::LOADED), $this->messages[11]);
	}

	public function testJobUpdatesOpenChats(): void {
		$this->unlocked();
		$this->savesMessages();
		$this->messages = [11 => self::MISSING, 12 => self::LOADED];
		$this->mediaService->expects(self::once())
			->method('storeWithEncryptedKeys')
			->with($this->room, self::anything(), 'keys-11', 'cat.jpg', null)
			->willReturn($this->file());
		$updated = [];
		$this->chatManager->expects(self::exactly(2))
			->method('addSystemMessage')
			->willReturnCallback(function (Room $room, mixed $participant, string $actorType, string $actorId, string $message) use (&$updated): IComment {
				$updated[] = $message;
				return $this->createMock(IComment::class);
			});

		$this->loader->loadInBackground($this->room, [12, 11]);
		self::assertSame([
			'{"message":"message_edited","parameters":{"message":"12"}}',
			'{"message":"message_edited","parameters":{"message":"11"}}',
		], $updated);
	}

	public function testJobContinuesWithTheRemainingAttachments(): void {
		$this->unlocked();
		$this->savesMessages();
		$this->messages = [11 => self::MISSING, 12 => self::MISSING];
		$this->mediaService->method('storeWithEncryptedKeys')->willReturnCallback(function (): File {
			$this->now += AttachmentLoader::JOB_BUDGET;
			return $this->file();
		});
		$this->jobList->expects(self::once())->method('add')->with(MatrixAttachmentDownload::class, ['room' => 23, 'comments' => [11]]);

		$this->loader->loadInBackground($this->room, [12, 11]);
	}
}
