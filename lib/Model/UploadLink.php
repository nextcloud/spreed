<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 Nextcloud GmbH and Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\Talk\Model;

use OCP\AppFramework\Db\SnowflakeAwareEntity;
use OCP\DB\Types;

/**
 * A temporary link through which a participant without storage uploads into
 * a folder in the Draft folder next to the Guests folder
 *
 * @method void setRoomId(int $roomId)
 * @method int getRoomId()
 * @method void setAttendeeId(int $attendeeId)
 * @method int getAttendeeId()
 * @method void setOwnerId(string $ownerId)
 * @method string getOwnerId()
 * @method void setShareId(string $shareId)
 * @method string getShareId()
 * @method void setFolderId(int $folderId)
 * @method int getFolderId()
 * @method void setExpiresAt(\DateTime $expiresAt)
 * @method \DateTime getExpiresAt()
 */
class UploadLink extends SnowflakeAwareEntity {
	protected int $roomId = 0;
	protected int $attendeeId = 0;
	protected string $ownerId = '';
	protected string $shareId = '';
	protected int $folderId = 0;
	protected ?\DateTime $expiresAt = null;

	public function __construct() {
		$this->addType('roomId', Types::BIGINT);
		$this->addType('attendeeId', Types::BIGINT);
		$this->addType('ownerId', Types::STRING);
		$this->addType('shareId', Types::STRING);
		$this->addType('folderId', Types::BIGINT);
		$this->addType('expiresAt', Types::DATETIME);
	}
}
