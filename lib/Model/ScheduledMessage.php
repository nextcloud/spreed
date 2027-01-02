<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2025 Nextcloud GmbH and Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\Talk\Model;

use OCA\Talk\Chat\ChatManager;
use OCA\Talk\ResponseDefinitions;
use OCP\AppFramework\Db\SnowflakeAwareEntity;
use OCP\Comments\MessageTooLongException;

/**
 * @method void setRoomId(int $roomId)
 * @method int getRoomId()
 * @method void setActorId(string $actorId)
 * @method string getActorId()
 * @method void setActorType(string $actorType)
 * @method string getActorType()
 * @method int getThreadId()
 * @method void setThreadId(int $threadId)
 * @method int|null getParentId()
 * @method void setParentId(int|null $parentId)
 * @method string getMessage()
 * @method void setMessageType(string $messageType)
 * @method string getMessageType()
 * @method void setSendAt(\DateTime|null $sendAt)
 * @method \DateTime|null getSendAt()
 *
 * @psalm-import-type TalkScheduledMessage from ResponseDefinitions
 */
class ScheduledMessage extends SnowflakeAwareEntity {
	public const METADATA_THREAD_TITLE = 'threadTitle';
	public const METADATA_THREAD_ID = 'threadId';
	public const METADATA_SILENT = 'silent';
	public const METADATA_LAST_EDITED_TIME = 'lastEditedTime';
	public const METADATA_SEND_AT = 'sendAt';

	protected ?int $roomId = 0;
	protected string $actorId = '';
	protected string $actorType = '';
	protected int $threadId = 0;
	protected ?int $parentId = null;
	protected string $message = '';
	protected string $messageType = '';
	protected ?string $metaData = null;
	protected ?\DateTime $sendAt = null;

	public function __construct() {
		$this->addType('room_id', \OCP\DB\Schema\ColumnType::Bigint);
		$this->addType('actorId', \OCP\DB\Schema\ColumnType::String);
		$this->addType('actorType', \OCP\DB\Schema\ColumnType::String);
		$this->addType('threadId', \OCP\DB\Schema\ColumnType::Bigint);
		$this->addType('parentId', \OCP\DB\Schema\ColumnType::Bigint);
		$this->addType('message', \OCP\DB\Schema\ColumnType::Text);
		$this->addType('messageType', \OCP\DB\Schema\ColumnType::String);
		$this->addType('metaData', \OCP\DB\Schema\ColumnType::Text);
		$this->addType('sendAt', \OCP\DB\Schema\ColumnType::Datetime);
	}

	/**
	 * @return array{silent: bool, threadId: int, threadTitle?: string, lastEditedTime?: int, sendAt: ?int}
	 */
	public function getDecodedMetaData(): array {
		return json_decode((string)$this->metaData, true, 512, JSON_THROW_ON_ERROR);
	}

	public function getThreadTitle(): string {
		$metaData = $this->getDecodedMetaData();
		return $metaData[self::METADATA_THREAD_TITLE] ?? '';
	}

	/**
	 * @param array{silent: bool, threadId: int, threadTitle?: string, lastEditedTime?: int, sendAt: ?int} $metaData
	 */
	public function setMetaData(array $metaData): void {
		$this->metaData = json_encode($metaData, JSON_THROW_ON_ERROR);
		$this->markFieldUpdated('metaData');
	}

	/**
	 * @throws MessageTooLongException When the message is too long (~32k characters)
	 */
	public function setMessage(string $message): void {
		$message = trim($message);
		if (mb_strlen($message, 'UTF-8') > ChatManager::MAX_CHAT_LENGTH) {
			throw new MessageTooLongException('Comment message must not exceed ' . ChatManager::MAX_CHAT_LENGTH . ' characters');
		}
		$this->message = $message;
		$this->markFieldUpdated('message');
	}

	/**
	 * @param string $format
	 * @psalm-param 'json'|'xml' $format
	 * @return TalkScheduledMessage
	 */
	public function toArray(string $format, ?Message $parent, ?Thread $thread) : array {
		$metaData = $this->getDecodedMetaData();
		/** @var numeric-string $id */
		$id = $this->getId();
		$data = [
			'id' => $id,
			'actorId' => $this->getActorId(),
			'actorType' => $this->getActorType(),
			'threadId' => $this->getThreadId(),
			'message' => $this->getMessage(),
			'messageType' => $this->getMessageType(),
			'createdAt' => $this->getCreatedAt()?->getTimestamp() ?? 0,
			'sendAt' => $this->getSendAt()?->getTimestamp() ?? 0,
			'silent' => $metaData[self::METADATA_SILENT] ?? false,
		];

		if ($parent !== null) {
			$data['parent'] = $parent->toArray($format, $thread);
		}

		if (isset($metaData[self::METADATA_SEND_AT])) {
			$data['originalSendAt'] = $metaData[self::METADATA_SEND_AT];
		}

		if ($thread !== null) {
			$data['threadTitle'] = $thread->getName();
		} elseif (isset($metaData[self::METADATA_THREAD_TITLE]) && $this->getThreadId() === Thread::THREAD_CREATE) {
			$data['threadTitle'] = (string)$metaData[self::METADATA_THREAD_TITLE];
		}
		return $data;
	}
}
