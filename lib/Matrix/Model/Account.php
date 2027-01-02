<?php

declare(strict_types=1);
/**
 * SPDX-FileCopyrightText: 2026 Nextcloud GmbH and Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\Talk\Matrix\Model;

use OCP\AppFramework\Db\SnowflakeAwareEntity;

/**
 * A Nextcloud user's linked Matrix account, Talk is one device of it
 *
 * @method void setUserId(string $userId)
 * @method string getUserId()
 * @method void setHomeserverId(string $homeserverId)
 * @method string getHomeserverId()
 * @method void setMxid(string $mxid)
 * @method string getMxid()
 * @method void setAccessToken(string $accessToken)
 * @method string getAccessToken()
 * @method void setDeviceId(string $deviceId)
 * @method string getDeviceId()
 * @method void setStatus(int $status)
 * @method int getStatus()
 * @method void setLastError(?string $lastError)
 * @method ?string getLastError()
 * @method void setNextBatch(?string $nextBatch)
 * @method ?string getNextBatch()
 * @method void setFilterId(?string $filterId)
 * @method ?string getFilterId()
 * @method void setLastSync(int $lastSync)
 * @method int getLastSync()
 * @method void setLockUntil(int $lockUntil)
 * @method int getLockUntil()
 * @method void setOlmAccount(?string $olmAccount)
 * @method ?string getOlmAccount()
 * @method void setVerification(?string $verification)
 * @method ?string getVerification()
 * @method void setMasterKey(?string $masterKey)
 * @method ?string getMasterKey()
 * @method void setBackupKey(?string $backupKey)
 * @method ?string getBackupKey()
 * @method void setFailedRooms(?string $failedRooms)
 * @method ?string getFailedRooms()
 */
class Account extends SnowflakeAwareEntity implements \JsonSerializable {
	public const STATUS_ACTIVE = 0;
	/** The homeserver rejected the access token, the user has to log in again */
	public const STATUS_TOKEN_INVALID = 1;

	protected string $userId = '';
	protected string $homeserverId = '';
	protected string $mxid = '';
	/** Encrypted with ICrypto */
	protected string $accessToken = '';
	protected string $deviceId = '';
	protected int $status = self::STATUS_ACTIVE;
	protected ?string $lastError = null;
	/** Position of the last sync, null when the next sync is an initial sync */
	protected ?string $nextBatch = null;
	protected ?string $filterId = null;
	protected int $lastSync = 0;
	protected int $lockUntil = 0;
	/** Encrypted Olm account with the keys of the device, created on the first sync */
	protected ?string $olmAccount = null;
	/** Encrypted state of a running device verification, changed with AccountMapper::setVerification() */
	protected ?string $verification = null;
	/** Encrypted key and version of the key backup, to get missing room keys from it */
	protected ?string $backupKey = null;
	/** Public master cross-signing key of the user, pinned when another device of the user verified it */
	protected ?string $masterKey = null;
	/** JSON map of Matrix rooms that failed to sync, to sync them again on their own */
	protected ?string $failedRooms = null;

	public function __construct() {
		$this->addType('userId', \OCP\DB\Schema\ColumnType::String);
		$this->addType('homeserverId', \OCP\DB\Schema\ColumnType::String);
		$this->addType('mxid', \OCP\DB\Schema\ColumnType::String);
		$this->addType('accessToken', \OCP\DB\Schema\ColumnType::String);
		$this->addType('deviceId', \OCP\DB\Schema\ColumnType::String);
		$this->addType('status', \OCP\DB\Schema\ColumnType::Smallint);
		$this->addType('lastError', \OCP\DB\Schema\ColumnType::String);
		$this->addType('nextBatch', \OCP\DB\Schema\ColumnType::String);
		$this->addType('filterId', \OCP\DB\Schema\ColumnType::String);
		$this->addType('lastSync', \OCP\DB\Schema\ColumnType::Bigint);
		$this->addType('lockUntil', \OCP\DB\Schema\ColumnType::Bigint);
		$this->addType('olmAccount', \OCP\DB\Schema\ColumnType::Text);
		$this->addType('verification', \OCP\DB\Schema\ColumnType::Text);
		$this->addType('backupKey', \OCP\DB\Schema\ColumnType::Text);
		$this->addType('masterKey', \OCP\DB\Schema\ColumnType::String);
		$this->addType('failedRooms', \OCP\DB\Schema\ColumnType::Text);
	}

	/**
	 * @return array<string, array{attempts: int, retryAt: int}> Failed retries and time of the next one, indexed by Matrix room id
	 */
	public function getFailedRoomsArray(): array {
		$decoded = $this->failedRooms !== null ? json_decode($this->failedRooms, true, 512, JSON_THROW_ON_ERROR) : null;
		$rooms = [];
		$decodedRooms = is_array($decoded) ? $decoded : [];
		foreach ($decodedRooms as $roomId => $room) {
			if (is_array($room) && is_int($room['attempts'] ?? null) && is_int($room['retryAt'] ?? null)) {
				$rooms[(string)$roomId] = ['attempts' => $room['attempts'], 'retryAt' => $room['retryAt']];
			}
		}
		return $rooms;
	}

	/**
	 * @param array<string, array{attempts: int, retryAt: int}> $rooms
	 */
	public function setFailedRoomsArray(array $rooms): void {
		$this->setFailedRooms($rooms !== [] ? json_encode($rooms, JSON_THROW_ON_ERROR) : null);
	}

	/**
	 * @return array{id: numeric-string, homeserverId: numeric-string, mxid: string, deviceId: string, status: Account::STATUS_*, lastError: ?string, lastSync: int}
	 */
	#[\Override]
	public function jsonSerialize(): array {
		/** @var numeric-string $homeserverId */
		$homeserverId = $this->getHomeserverId();
		/** @var numeric-string $id */
		$id = $this->getId();
		return [
			'id' => $id,
			'homeserverId' => $homeserverId,
			'mxid' => $this->getMxid(),
			'deviceId' => $this->getDeviceId(),
			'status' => $this->getStatus() === self::STATUS_TOKEN_INVALID ? self::STATUS_TOKEN_INVALID : self::STATUS_ACTIVE,
			'lastError' => $this->getLastError(),
			'lastSync' => $this->getLastSync(),
		];
	}
}
