<?php

declare(strict_types=1);
/**
 * SPDX-FileCopyrightText: 2024 Nextcloud GmbH and Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\Talk\Model;

use OCA\Talk\ResponseDefinitions;
use OCP\AppFramework\Db\Entity;

/**
 * @psalm-import-type TalkBan from ResponseDefinitions
 *
 * @method void setId(int $id)
 * @method int getId()
 * @method void setModeratorActorType(string $moderatorActorType)
 * @method string getModeratorActorType()
 * @method void setModeratorActorId(string $moderatorActorId)
 * @method string getModeratorActorId()
 * @method void setModeratorDisplayname(?string $moderatorDisplayname)
 * @method null|string getModeratorDisplayname()
 * @method void setRoomId(int $roomId)
 * @method int getRoomId()
 * @method void setBannedActorType(string $bannedActorType)
 * @method string getBannedActorType()
 * @method void setBannedActorId(string $bannedActorId)
 * @method string getBannedActorId()
 * @method void setBannedDisplayname(?string $bannedDisplayname)
 * @method null|string getBannedDisplayname()
 * @method void setBannedTime(\DateTime $bannedTime)
 * @method \DateTime getBannedTime()
 * @method void setInternalNote(null|string $internalNote)
 * @method null|string getInternalNote()
 */
class Ban extends Entity implements \JsonSerializable {
	public const NOTE_MAX_LENGTH = 4000;

	protected string $moderatorActorType = '';
	protected string $moderatorActorId = '';
	protected ?string $moderatorDisplayname = null;
	protected int $roomId = 0;
	protected string $bannedActorType = '';
	protected string $bannedActorId = '';
	protected ?string $bannedDisplayname = null;
	protected ?\DateTime $bannedTime = null;
	protected ?string $internalNote = null;

	public function __construct() {
		$this->addType('id', \OCP\DB\Schema\ColumnType::Bigint);
		$this->addType('moderatorActorType', \OCP\DB\Schema\ColumnType::String);
		$this->addType('moderatorActorId', \OCP\DB\Schema\ColumnType::String);
		$this->addType('moderatorDisplayname', \OCP\DB\Schema\ColumnType::String);
		$this->addType('roomId', \OCP\DB\Schema\ColumnType::Bigint);
		$this->addType('bannedActorType', \OCP\DB\Schema\ColumnType::String);
		$this->addType('bannedActorId', \OCP\DB\Schema\ColumnType::String);
		$this->addType('bannedDisplayname', \OCP\DB\Schema\ColumnType::String);
		$this->addType('bannedTime', \OCP\DB\Schema\ColumnType::Datetime);
		$this->addType('internalNote', \OCP\DB\Schema\ColumnType::Text);
	}

	/**
	 * @return TalkBan
	 */
	#[\Override]
	public function jsonSerialize(): array {
		return [
			'id' => $this->getId(),
			'moderatorActorType' => $this->getModeratorActorType(),
			'moderatorActorId' => $this->getModeratorActorId(),
			'moderatorDisplayName' => $this->getModeratorDisplayname() ?? $this->getModeratorActorId(),
			'bannedActorType' => $this->getBannedActorType(),
			'bannedActorId' => $this->getBannedActorId(),
			'bannedDisplayName' => $this->getBannedDisplayname() ?? $this->getBannedActorId(),
			'bannedTime' => $this->getBannedTime()->getTimestamp(),
			'internalNote' => $this->getInternalNote() ?? '',
		];
	}
}
