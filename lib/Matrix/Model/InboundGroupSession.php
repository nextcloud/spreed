<?php

declare(strict_types=1);
/**
 * SPDX-FileCopyrightText: 2026 Nextcloud GmbH and Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\Talk\Matrix\Model;

use OCP\AppFramework\Db\SnowflakeAwareEntity;

/**
 * Megolm session of a sender in a room, to decrypt their messages
 *
 * @method void setAccountId(string $accountId)
 * @method string getAccountId()
 * @method void setRoomId(string $roomId)
 * @method string getRoomId()
 * @method void setSessionId(string $sessionId)
 * @method string getSessionId()
 * @method void setSender(string $sender)
 * @method string getSender()
 * @method void setSenderKey(string $senderKey)
 * @method string getSenderKey()
 * @method void setFirstKnownIndex(int $firstKnownIndex)
 * @method int getFirstKnownIndex()
 * @method void setPickle(string $pickle)
 * @method string getPickle()
 * @method void setClaimedEd25519(?string $claimedEd25519)
 * @method ?string getClaimedEd25519()
 * @method void setAuthenticated(bool $authenticated)
 * @method bool getAuthenticated()
 */
class InboundGroupSession extends SnowflakeAwareEntity {
	protected string $accountId = '';
	/** Matrix room id */
	protected string $roomId = '';
	protected string $sessionId = '';
	/** Matrix user id of the device that shared the session, only their messages are decrypted with it */
	protected string $sender = '';
	/** Identity key of the device that shared the session */
	protected string $senderKey = '';
	protected int $firstKnownIndex = 0;
	/** Encrypted session state */
	protected string $pickle = '';
	/** Signing key of the device, as claimed by a forwarded or backed up session */
	protected ?string $claimedEd25519 = null;
	/** Whether the device sent the session itself over Olm, keys of the key backup or forwarded by other devices are not proven to come from it */
	protected bool $authenticated = false;

	public function __construct() {
		$this->addType('accountId', \OCP\DB\Schema\ColumnType::String);
		$this->addType('roomId', \OCP\DB\Schema\ColumnType::String);
		$this->addType('sessionId', \OCP\DB\Schema\ColumnType::String);
		$this->addType('sender', \OCP\DB\Schema\ColumnType::String);
		$this->addType('senderKey', \OCP\DB\Schema\ColumnType::String);
		$this->addType('firstKnownIndex', \OCP\DB\Schema\ColumnType::Bigint);
		$this->addType('pickle', \OCP\DB\Schema\ColumnType::Text);
		$this->addType('claimedEd25519', \OCP\DB\Schema\ColumnType::String);
		$this->addType('authenticated', \OCP\DB\Schema\ColumnType::Boolean);
	}
}
