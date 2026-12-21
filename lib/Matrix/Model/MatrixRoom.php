<?php

declare(strict_types=1);
/**
 * SPDX-FileCopyrightText: 2026 Nextcloud GmbH and Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\Talk\Matrix\Model;

use OCA\Talk\Matrix\Client\Crypto\MegolmEnvelope;
use OCA\Talk\Matrix\Client\Model\PowerLevels;
use OCP\AppFramework\Db\SnowflakeAwareEntity;
use OCP\DB\Types;

/**
 * A Matrix room mirrored as Talk conversation for one linked account, the
 * conversation has the object type "matrix" and the id of this entity as
 * object id. Every account gets its own conversation, so messages are only
 * shown to users who received and decrypted them with their own account.
 *
 * @method void setAccountId(string $accountId)
 * @method string getAccountId()
 * @method void setRoomId(int $roomId)
 * @method int getRoomId()
 * @method void setMatrixRoomId(string $matrixRoomId)
 * @method string getMatrixRoomId()
 * @method void setName(?string $name)
 * @method ?string getName()
 * @method void setTopic(?string $topic)
 * @method ?string getTopic()
 * @method void setCanonicalAlias(?string $canonicalAlias)
 * @method ?string getCanonicalAlias()
 * @method void setCreator(?string $creator)
 * @method ?string getCreator()
 * @method void setCreators(?string $creators)
 * @method ?string getCreators()
 * @method void setEncrypted(bool $encrypted)
 * @method bool getEncrypted()
 * @method void setEncryptionAlgorithm(?string $encryptionAlgorithm)
 * @method ?string getEncryptionAlgorithm()
 * @method void setRotationPeriodMs(?int $rotationPeriodMs)
 * @method ?int getRotationPeriodMs()
 * @method void setRotationPeriodMsgs(?int $rotationPeriodMsgs)
 * @method ?int getRotationPeriodMsgs()
 * @method void setPowerLevels(?string $powerLevels)
 * @method ?string getPowerLevels()
 * @method void setAvatarUrl(?string $avatarUrl)
 * @method ?string getAvatarUrl()
 * @method void setMembersFetchedAt(int $membersFetchedAt)
 * @method int getMembersFetchedAt()
 * @method void setMembersOutdated(bool $membersOutdated)
 * @method bool getMembersOutdated()
 * @method void setRoomType(?string $roomType)
 * @method ?string getRoomType()
 * @method void setHeroes(?string $heroes)
 * @method ?string getHeroes()
 * @method void setJoinedMemberCount(?int $joinedMemberCount)
 * @method ?int getJoinedMemberCount()
 * @method void setInvitedMemberCount(?int $invitedMemberCount)
 * @method ?int getInvitedMemberCount()
 * @method void setHeldBack(bool $heldBack)
 * @method bool getHeldBack()
 * @method void setHistoryState(int $historyState)
 * @method int getHistoryState()
 * @method void setHistoryToken(?string $historyToken)
 * @method ?string getHistoryToken()
 * @method void setHistoryAttempts(int $historyAttempts)
 * @method int getHistoryAttempts()
 * @method void setHistoryRetryAt(int $historyRetryAt)
 * @method int getHistoryRetryAt()
 * @method void setHistoryResumeToken(?string $historyResumeToken)
 * @method ?string getHistoryResumeToken()
 */
class MatrixRoom extends SnowflakeAwareEntity {
	/** The history is loaded, new events are mirrored as they arrive */
	public const HISTORY_COMPLETE = 0;
	/** The history of a new conversation is loaded, silently and read */
	public const HISTORY_IMPORT = 1;
	/** The events the sync skipped are loaded, like new events */
	public const HISTORY_GAP = 2;
	/**
	 * The start of the history of a new conversation is searched backwards before it is
	 * loaded, homeservers only fetch the older events of other servers when paginating backwards
	 */
	public const HISTORY_SEEK = 3;
	/**
	 * A new conversation waits for all its members to be participants before the
	 * search starts, edits, deletions and reactions of the history need them.
	 */
	public const HISTORY_PENDING = 4;

	/** Id of the linked account the room is mirrored for */
	protected string $accountId = '';
	/** Id of the Talk conversation, 0 until it was created */
	protected int $roomId = 0;
	protected string $matrixRoomId = '';
	/** Name from the m.room.name state, the conversation name can be calculated from the members instead */
	protected ?string $name = null;
	protected ?string $topic = null;
	protected ?string $canonicalAlias = null;
	protected ?string $creator = null;
	/** JSON list of the creators with the creator level, since room version 12 */
	protected ?string $creators = null;
	protected bool $encrypted = false;
	/** Algorithm of m.room.encryption, the room stays encrypted when it is unknown */
	protected ?string $encryptionAlgorithm = null;
	/** Room key rotation of m.room.encryption, null for the default */
	protected ?int $rotationPeriodMs = null;
	protected ?int $rotationPeriodMsgs = null;
	/** JSON content of m.room.power_levels */
	protected ?string $powerLevels = null;
	/** Content URI of the avatar that was applied to the conversation */
	protected ?string $avatarUrl = null;
	/** Time of the last attempt to fetch the full member list, successful or not */
	protected int $membersFetchedAt = 0;
	/** The lazy-loading sync only brings some members, the full list is fetched while this is set */
	protected bool $membersOutdated = true;
	/** Type of m.room.create, rooms with a type such as spaces are not mirrored */
	protected ?string $roomType = null;
	/** JSON list of the heroes of the room summary, which the homeserver only sends when they change */
	protected ?string $heroes = null;
	/** Member counts of the room summary, which the homeserver only sends when they change */
	protected ?int $joinedMemberCount = null;
	protected ?int $invitedMemberCount = null;
	/** Encrypted room that is mirrored once the device is verified, other devices may not share room keys with it before */
	protected bool $heldBack = false;
	/** While the history is loaded, oldest first, the sync does not mirror new events, they are reached by loading */
	protected int $historyState = self::HISTORY_COMPLETE;
	/** Pagination token to load the next events from, null to start at the first event visible to the user */
	protected ?string $historyToken = null;
	protected int $historyAttempts = 0;
	protected int $historyRetryAt = 0;
	/** Position of the newest event when the search of the history started, the import continues there after the found events */
	protected ?string $historyResumeToken = null;

	public function __construct() {
		$this->addType('accountId', Types::STRING);
		$this->addType('roomId', Types::BIGINT);
		$this->addType('matrixRoomId', Types::STRING);
		$this->addType('name', Types::STRING);
		$this->addType('topic', Types::STRING);
		$this->addType('canonicalAlias', Types::STRING);
		$this->addType('creator', Types::STRING);
		$this->addType('creators', Types::STRING);
		$this->addType('encrypted', Types::BOOLEAN);
		$this->addType('encryptionAlgorithm', Types::STRING);
		$this->addType('rotationPeriodMs', Types::BIGINT);
		$this->addType('rotationPeriodMsgs', Types::BIGINT);
		$this->addType('powerLevels', Types::STRING);
		$this->addType('avatarUrl', Types::STRING);
		$this->addType('membersFetchedAt', Types::BIGINT);
		$this->addType('membersOutdated', Types::BOOLEAN);
		$this->addType('roomType', Types::STRING);
		$this->addType('heroes', Types::STRING);
		$this->addType('joinedMemberCount', Types::INTEGER);
		$this->addType('invitedMemberCount', Types::INTEGER);
		$this->addType('heldBack', Types::BOOLEAN);
		$this->addType('historyState', Types::SMALLINT);
		$this->addType('historyToken', Types::STRING);
		$this->addType('historyAttempts', Types::SMALLINT);
		$this->addType('historyRetryAt', Types::BIGINT);
		$this->addType('historyResumeToken', Types::STRING);
	}

	/** @return array<string, mixed>
	 * @throws \JsonException
	 */
	public function getPowerLevelsArray(): array {
		$decoded = $this->powerLevels !== null ? json_decode($this->powerLevels, true, 512, JSON_THROW_ON_ERROR) : null;
		return is_array($decoded) ? $decoded : [];
	}

	/** @return list<string>
	 * @throws \JsonException
	 */
	public function getCreatorsArray(): array {
		$decoded = $this->creators !== null ? json_decode($this->creators, true, 512, JSON_THROW_ON_ERROR) : null;
		return is_array($decoded) ? array_values(array_filter($decoded, 'is_string')) : [];
	}

	/**
	 * Heroes are at most five users, decided by the matrix homeserver. They are
	 * used to name rooms after participant and ownership changes to create new
	 * rooms names like "Alice, Bob and 3 others".
	 *
	 * @return list<string>
	 * @throws \JsonException
	 */
	public function getHeroesArray(): array {
		$decoded = $this->heroes !== null ? json_decode($this->heroes, true, 512, JSON_THROW_ON_ERROR) : null;
		return is_array($decoded) ? array_values(array_filter($decoded, 'is_string')) : [];
	}

	public function getPowerLevelsModel(): PowerLevels {
		return new PowerLevels($this->getPowerLevelsArray(), (string)$this->creator, $this->getCreatorsArray());
	}

	/**
	 * Whether a redaction by the user removes the event of the sender. Homeservers
	 * also deliver redactions of other users' events without the redact power level.
	 */
	public function canRedact(string $userId, string $sender): bool {
		return $userId === $sender || $this->getPowerLevelsModel()->canRedact($userId);
	}

	/**
	 * Whether events can be sent, encrypted rooms need an algorithm that Talk supports
	 */
	public function canSend(): bool {
		return !$this->encrypted || $this->encryptionAlgorithm === MegolmEnvelope::ALGORITHM;
	}
}
