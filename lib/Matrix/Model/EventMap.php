<?php

declare(strict_types=1);
/**
 * SPDX-FileCopyrightText: 2026 Nextcloud GmbH and Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\Talk\Matrix\Model;

use OCP\AppFramework\Db\SnowflakeAwareEntity;

/**
 * A Matrix event that was mirrored, recorded before the chat message is
 * written so every event is only applied once
 *
 * @method void setMatrixRoomId(string $matrixRoomId)
 * @method string getMatrixRoomId()
 * @method void setEventId(string $eventId)
 * @method string getEventId()
 * @method void setEventType(string $eventType)
 * @method string getEventType()
 * @method void setSender(string $sender)
 * @method string getSender()
 * @method void setCommentId(?int $commentId)
 * @method ?int getCommentId()
 * @method void setMegolmSession(?string $megolmSession)
 * @method ?string getMegolmSession()
 * @method void setMegolmIndex(?int $megolmIndex)
 * @method ?int getMegolmIndex()
 * @method void setCiphertext(?string $ciphertext)
 * @method ?string getCiphertext()
 * @method void setMegolmSenderKey(?string $megolmSenderKey)
 * @method ?string getMegolmSenderKey()
 * @method void setAuthenticated(bool $authenticated)
 * @method bool getAuthenticated()
 * @method void setMediaKeys(?string $mediaKeys)
 * @method ?string getMediaKeys()
 * @method void setOriginServerTs(int $originServerTs)
 * @method int getOriginServerTs()
 */
class EventMap extends SnowflakeAwareEntity {
	/** Id of the MatrixRoom entity */
	protected string $matrixRoomId = '';
	protected string $eventId = '';
	protected string $eventType = '';
	protected string $sender = '';
	/** Chat message, reaction or deletion created for the event */
	protected ?int $commentId = null;
	/** Megolm session and message index of encrypted events, an index is only used once */
	protected ?string $megolmSession = null;
	protected ?int $megolmIndex = null;
	/** Identity key of the device of the Megolm session */
	protected ?string $megolmSenderKey = null;
	/** Whether the event was decrypted with a session that the device sent itself */
	protected bool $authenticated = false;
	/** Content of an encrypted event that waits for its key */
	protected ?string $ciphertext = null;
	/** Encrypted JSON with the key, IV and hash of an encrypted attachment */
	protected ?string $mediaKeys = null;
	/** Time of the event on the homeserver in milliseconds */
	protected int $originServerTs = 0;

	public function __construct() {
		$this->addType('matrixRoomId', \OCP\DB\Schema\ColumnType::String);
		$this->addType('eventId', \OCP\DB\Schema\ColumnType::String);
		$this->addType('eventType', \OCP\DB\Schema\ColumnType::String);
		$this->addType('sender', \OCP\DB\Schema\ColumnType::String);
		$this->addType('commentId', \OCP\DB\Schema\ColumnType::Bigint);
		$this->addType('megolmSession', \OCP\DB\Schema\ColumnType::String);
		$this->addType('megolmIndex', \OCP\DB\Schema\ColumnType::Bigint);
		$this->addType('megolmSenderKey', \OCP\DB\Schema\ColumnType::String);
		$this->addType('authenticated', \OCP\DB\Schema\ColumnType::Boolean);
		$this->addType('ciphertext', \OCP\DB\Schema\ColumnType::Text);
		$this->addType('mediaKeys', \OCP\DB\Schema\ColumnType::Text);
		$this->addType('originServerTs', \OCP\DB\Schema\ColumnType::Bigint);
	}
}
