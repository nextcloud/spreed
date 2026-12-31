<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2019 Nextcloud GmbH and Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\Talk\Service;

use OCA\Talk\Chat\ChatManager;
use OCA\Talk\Model\Attachment;
use OCA\Talk\Model\AttachmentMapper;
use OCA\Talk\Room;
use OCP\Comments\IComment;
use OCP\IURLGenerator;

class AttachmentService {
	/** Markdown links like [text](https://example.tld), using the URL part of IURLGenerator::URL_REGEX */
	private const MARKDOWN_LINK_REGEX = '/\[[^\]\n]*\]\(https?:\/\/[-A-Z0-9+_.]+(?::[0-9]+)?(?:\/[-A-Z0-9+&@#%?=~_|!:,.;()]*)*\)/i';

	public function __construct(
		private readonly AttachmentMapper $attachmentMapper,
	) {
	}

	public function createAttachmentEntryGeneric(Room $room, IComment $comment, string $attachmentType): void {
		$attachment = new Attachment();
		$attachment->setRoomId($room->getId());
		$attachment->setActorType($comment->getActorType());
		$attachment->setActorId($comment->getActorId());
		$attachment->setMessageId((int)$comment->getId());
		$attachment->setMessageTime($comment->getCreationDateTime()->getTimestamp());
		$attachment->setExpireDate($comment->getExpireDate());
		$attachment->setObjectType($attachmentType);
		$this->attachmentMapper->insert($attachment);
	}

	public function createAttachmentEntry(Room $room, IComment $comment, string $messageType, array $parameters): void {
		if ($messageType === 'file_shared' && !isset($parameters['share']) && !isset($parameters['fileId'])) {
			// No file was ever saved, e.g. an attachment from Matrix could not be decrypted, so there is nothing to list
			return;
		}

		$attachment = new Attachment();
		$attachment->setRoomId($room->getId());
		$attachment->setActorType($comment->getActorType());
		$attachment->setActorId($comment->getActorId());
		$attachment->setMessageId((int)$comment->getId());
		$attachment->setMessageTime($comment->getCreationDateTime()->getTimestamp());
		$attachment->setExpireDate($comment->getExpireDate());

		if ($messageType === 'object_shared') {
			$objectType = $parameters['objectType'] ?? '';
			if ($objectType === 'geo-location') {
				$attachment->setObjectType(Attachment::TYPE_LOCATION);
			} elseif ($objectType === 'deck-card') {
				$attachment->setObjectType(Attachment::TYPE_DECK_CARD);
			} elseif ($objectType === 'talk-poll') {
				$attachment->setObjectType(Attachment::TYPE_POLL);
			} else {
				$attachment->setObjectType(Attachment::TYPE_OTHER);
			}
		} else {
			$messageType = $parameters['metaData']['messageType'] ?? '';
			$mimetype = $parameters['metaData']['mimeType'] ?? '';

			if ($messageType === ChatManager::VERB_RECORD_AUDIO) {
				$attachment->setObjectType(Attachment::TYPE_RECORDING);
			} elseif ($messageType === ChatManager::VERB_RECORD_VIDEO) {
				$attachment->setObjectType(Attachment::TYPE_RECORDING);
			} elseif ($messageType === ChatManager::VERB_VOICE_MESSAGE) {
				$attachment->setObjectType(Attachment::TYPE_VOICE);
			} elseif (str_starts_with($mimetype, 'audio/')) {
				$attachment->setObjectType(Attachment::TYPE_AUDIO);
			} elseif (str_starts_with($mimetype, 'image/') || str_starts_with($mimetype, 'video/')) {
				$attachment->setObjectType(Attachment::TYPE_MEDIA);
			} else {
				$attachment->setObjectType(Attachment::TYPE_FILE);
			}
		}

		$this->attachmentMapper->insert($attachment);
	}

	public function containsLink(string $message): bool {
		// Replace code with a non-whitespace character, so it does not create new link boundaries
		$message = preg_replace('/' . ChatManager::MARKDOWN_CODE_REGEX_NO_MODIFIERS . '/sm', '`', $message) ?? $message;
		return preg_match(IURLGenerator::URL_REGEX, $message) === 1
			|| preg_match(self::MARKDOWN_LINK_REGEX, $message) === 1;
	}

	public function updateLinkAttachment(Room $room, IComment $comment, bool $hadLink): void {
		$hasLink = $this->containsLink($comment->getMessage());
		if ($hasLink && !$hadLink) {
			$this->createAttachmentEntryGeneric($room, $comment, Attachment::TYPE_LINK);
		} elseif (!$hasLink && $hadLink) {
			$this->attachmentMapper->deleteByMessageIdAndType((int)$comment->getId(), Attachment::TYPE_LINK);
		}
	}

	/**
	 * @param Room $room
	 * @param string $objectType
	 * @param int $offset
	 * @param int $limit
	 * @param ?\DateTimeInterface $notBefore Only attachments of messages from this time on ({@see \OCA\Talk\Participant::getHistorySince()})
	 * @return Attachment[]
	 */
	public function getAttachmentsByType(Room $room, string $objectType, int $offset, int $limit, ?\DateTimeInterface $notBefore = null): array {
		return $this->attachmentMapper->getAttachmentsByType($room->getId(), $objectType, $offset, $limit, $notBefore?->getTimestamp() ?? 0);
	}

	public function deleteExpired(\DateTime $dateTime): void {
		$this->attachmentMapper->deleteExpired($dateTime);
	}

	public function deleteAttachmentByMessageId(int $messageId): void {
		$this->attachmentMapper->deleteByMessageId($messageId);
	}

	/**
	 * @param list<int> $messageIds
	 */
	public function deleteAttachmentsByMessageIds(Room $room, array $messageIds): void {
		$this->attachmentMapper->deleteByMessageIds($room->getId(), $messageIds);
	}

	/**
	 * Takes over the time and author of a message into its attachment entries
	 */
	public function updateAttachmentEntries(Room $room, IComment $comment): void {
		$this->attachmentMapper->updateMessageInfo($room->getId(), (int)$comment->getId(), $comment->getCreationDateTime()->getTimestamp(), $comment->getActorType(), $comment->getActorId());
	}

	public function deleteAttachmentsForRoom(Room $room): void {
		$this->attachmentMapper->deleteByRoomId($room->getId());
	}

	public function neutralizeDeletedUser(string $actorType, string $actorId): void {
		$this->attachmentMapper->neutralizeDeletedUser($actorType, $actorId);
	}
}
