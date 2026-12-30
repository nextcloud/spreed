<?php

declare(strict_types=1);
/**
 * SPDX-FileCopyrightText: 2026 Nextcloud GmbH and Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\Talk\Matrix\Model;

use OCP\AppFramework\Db\SnowflakeAwareEntity;
use OCP\DB\Types;

/**
 * Event found while searching the start of the history of a Matrix room
 * backwards, kept until it is mirrored oldest first
 *
 * @method void setMatrixRoomId(string $matrixRoomId)
 * @method string getMatrixRoomId()
 * @method void setEventId(string $eventId)
 * @method string getEventId()
 * @method void setEvent(string $event)
 * @method string getEvent()
 */
class HistoryEvent extends SnowflakeAwareEntity {
	/** Id of the MatrixRoom entity */
	protected string $matrixRoomId = '';
	protected string $eventId = '';
	/** JSON of the event as the homeserver sent it */
	protected string $event = '';

	public function __construct() {
		$this->addType('matrixRoomId', Types::STRING);
		$this->addType('eventId', Types::STRING);
		$this->addType('event', Types::STRING);
	}
}
