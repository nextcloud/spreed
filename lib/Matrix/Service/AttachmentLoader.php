<?php

declare(strict_types=1);
/**
 * SPDX-FileCopyrightText: 2026 Nextcloud GmbH and Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\Talk\Matrix\Service;

use OCA\Talk\Chat\ChatManager;
use OCA\Talk\Chat\CommentsManager;
use OCA\Talk\Config;
use OCA\Talk\Matrix\BackgroundJob\MatrixAttachmentDownload;
use OCA\Talk\Matrix\Model\EventMap;
use OCA\Talk\Matrix\Model\EventMapMapper;
use OCA\Talk\Matrix\Model\MatrixRoom;
use OCA\Talk\Matrix\Model\MatrixRoomMapper;
use OCA\Talk\Room;
use OCA\Talk\Service\AttachmentService;
use OCP\AppFramework\Db\DoesNotExistException;
use OCP\AppFramework\Utility\ITimeFactory;
use OCP\BackgroundJob\IJobList;
use OCP\Comments\IComment;
use OCP\Lock\LockedException;

/**
 * The history of Matrix rooms is mirrored without the files of its attachments,
 * only the keys are stored. they are downloaded once a client loads the messages
 */
class AttachmentLoader {
	/** Seconds the client waits for the files */
	public const REQUEST_BUDGET = 15;
	/** Seconds after which a background job starts no further download */
	public const JOB_BUDGET = 300;
	/** Attachments per background job, its argument is limited to 4000 characters */
	private const JOB_SIZE = 50;

	public function __construct(
		private readonly Config $talkConfig,
		private readonly MatrixRoomMapper $matrixRoomMapper,
		private readonly EventMapMapper $eventMapMapper,
		private readonly CommentsManager $commentsManager,
		private readonly ChatManager $chatManager,
		private readonly AttachmentService $attachmentService,
		private readonly MediaService $mediaService,
		private readonly ExclusiveLock $lock,
		private readonly IJobList $jobList,
		private readonly ITimeFactory $timeFactory,
	) {
	}

	/**
	 * Download the missing attachments of the messages, those that take too
	 * long are left to a background job
	 *
	 * @param IComment[] $comments
	 * @return IComment[] The same messages, with their files
	 */
	public function load(Room $room, array $comments): array {
		$missing = array_map(static fn (IComment $comment): int => (int)$comment->getId(), array_filter($comments, $this->isMissing(...)));
		if ($missing === [] || !$this->talkConfig->isMatrixEnabled()) {
			return $comments;
		}

		// The newest messages are at the bottom of the chat and seen first
		rsort($missing);
		$end = $this->timeFactory->getTime() + self::REQUEST_BUDGET;
		['loaded' => $loaded, 'remaining' => $remaining] = $this->download($room, $missing, $end, $end);
		$this->loadLater($room, $remaining);
		return array_map(static fn (IComment $comment): IComment => $loaded[(int)$comment->getId()] ?? $comment, $comments);
	}

	/**
	 * @param list<int> $commentIds
	 */
	public function loadInBackground(Room $room, array $commentIds): void {
		if (!$this->talkConfig->isMatrixEnabled()) {
			return;
		}
		['loaded' => $loaded, 'remaining' => $remaining] = $this->download($room, $commentIds, $this->timeFactory->getTime() + self::JOB_BUDGET, null);
		foreach ($loaded as $comment) {
			// Handled like an edit, so open chats replace the message
			$this->chatManager->addSystemMessage(
				$room,
				null,
				$comment->getActorType(),
				$comment->getActorId(),
				json_encode(['message' => 'message_edited', 'parameters' => ['message' => $comment->getId()]], JSON_THROW_ON_ERROR),
				$this->timeFactory->getDateTime(),
				false,
				replyTo: $comment,
				shouldSkipLastMessageUpdate: true,
			);
		}
		if ($loaded !== []) {
			$this->loadLater($room, $remaining);
		}
	}

	/**
	 * @param list<int> $commentIds
	 */
	protected function loadLater(Room $room, array $commentIds): void {
		$comments = array_chunk($commentIds, self::JOB_SIZE);
		foreach ($comments as $chunk) {
			$this->jobList->add(MatrixAttachmentDownload::class, MatrixAttachmentDownload::argument($room->getId(), $chunk));
		}
	}

	/**
	 * @param list<int> $commentIds
	 * @param int $end Time after which no further download starts
	 * @param ?int $deadline Time at which a running download is canceled
	 * @return array{loaded: array<int, IComment>, remaining: list<int>} Messages with their files by id, and the ids there was no time for
	 */
	protected function download(Room $room, array $commentIds, int $end, ?int $deadline): array {
		$loaded = $remaining = [];
		try {
			$matrixRoom = $this->matrixRoomMapper->getById($room->getObjectId());
		} catch (DoesNotExistException) {
			return ['loaded' => $loaded, 'remaining' => $remaining];
		}

		$eventMaps = $this->eventMapMapper->findWithMediaKeys((string)$matrixRoom->getId(), $commentIds);
		$comments = array_intersect($commentIds, array_keys($eventMaps));
		foreach ($comments as $commentId) {
			if ($this->timeFactory->getTime() < $end) {
				$eventMap = $eventMaps[$commentId];
				try {
					$comment = $this->lock->run(
						'attachment/' . $eventMap->getId(),
						fn (): ?IComment => $this->downloadAttachment(
							$room,
							$matrixRoom,
							$eventMap,
							$commentId,
							$deadline,
						),
					);
				} catch (LockedException) {
					// Another client is currently loading the same messages
					$remaining[] = $commentId;
					continue;
				}
				if ($comment !== null) {
					$loaded[$commentId] = $comment;
					continue;
				}
				if ($deadline === null || $this->timeFactory->getTime() < $deadline) {
					// Failed, tried again when the message is loaded the next time
					continue;
				}
			}
			$remaining[] = $commentId;
		}
		return ['loaded' => $loaded, 'remaining' => $remaining];
	}

	/**
	 * @return ?IComment The current message, null when the attachment could not be saved
	 * @throws \JsonException
	 */
	protected function downloadAttachment(Room $room, MatrixRoom $matrixRoom, EventMap $eventMap, int $commentId, ?int $deadline): ?IComment {
		$comment = $this->getComment($commentId);
		if ($comment === null || !$this->isMissing($comment)) {
			// Loaded or deleted meanwhile
			return $comment;
		}

		$file = $this->mediaService->storeWithEncryptedKeys(
			$room,
			$matrixRoom,
			(string)$eventMap->getMediaKeys(),
			$this->getShare($comment)['parameters']['name'],
			$deadline,
		);
		if ($file === null) {
			return null;
		}

		// The message may have been edited or deleted during the download
		$comment = $this->getComment($commentId);
		if ($comment === null || !$this->isMissing($comment)) {
			$file->delete();
			return $comment;
		}
		$share = $this->getShare($comment);
		unset($share['parameters']['name']);
		$share['parameters']['fileId'] = (string)$file->getId();
		$share['parameters']['metaData']['mimeType'] = $file->getMimeType();
		$comment->setMessage(json_encode($share, JSON_THROW_ON_ERROR), ChatManager::MAX_CHAT_LENGTH);
		$this->commentsManager->save($comment);
		$this->attachmentService->createAttachmentEntry($room, $comment, $share['message'], $share['parameters']);
		return $comment;
	}

	protected function getComment(int $commentId): ?IComment {
		// Not from the cache, other processes may have changed it
		return $this->commentsManager->getCommentsById([(string)$commentId])[$commentId] ?? null;
	}

	/**
	 * Only attachments without a file have a name in the message
	 */
	protected function isMissing(IComment $comment): bool {
		return $comment->getVerb() === ChatManager::VERB_OBJECT_SHARED && isset($this->getShare($comment)['parameters']['name']);
	}

	/**
	 * @return array{message?: string, parameters?: array<string, mixed>}
	 */
	protected function getShare(IComment $comment): array {
		$share = json_decode($comment->getMessage(), true);
		return is_array($share) && ($share['message'] ?? null) === 'file_shared' ? $share : [];
	}
}
