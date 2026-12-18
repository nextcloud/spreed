<?php

declare(strict_types=1);
/**
 * SPDX-FileCopyrightText: 2026 Nextcloud GmbH and Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\Talk\Matrix\Listener;

use OCA\Talk\Events\RoomDeletedEvent;
use OCA\Talk\Matrix\Model\AccountMapper;
use OCA\Talk\Matrix\Model\MatrixRoomMapper;
use OCA\Talk\Matrix\Sync\RoomSyncService;
use OCA\Talk\Room;
use OCP\AppFramework\Db\DoesNotExistException;
use OCP\EventDispatcher\Event;
use OCP\EventDispatcher\IEventListener;

/**
 * A Matrix conversation deleted in Talk is mirrored again from scratch
 *
 * @template-implements IEventListener<Event>
 */
class ConversationDeletedListener implements IEventListener {
	public function __construct(
		private readonly MatrixRoomMapper $roomMapper,
		private readonly AccountMapper $accountMapper,
		private readonly RoomSyncService $roomSyncService,
	) {
	}

	#[\Override]
	public function handle(Event $event): void {
		if (!$event instanceof RoomDeletedEvent || $event->getRoom()->getObjectType() !== Room::OBJECT_TYPE_MATRIX) {
			return;
		}

		$room = $event->getRoom();
		try {
			$matrixRoom = $this->roomMapper->getById($room->getObjectId());
			$account = $this->accountMapper->getById($matrixRoom->getAccountId());
		} catch (DoesNotExistException) {
			// Already removed together with the mirror, e.g. when the account left the Matrix room
			return;
		}
		if ($matrixRoom->getRoomId() !== $room->getId()) {
			return;
		}

		$this->roomSyncService->forgetMirror($account, $matrixRoom);
		$this->accountMapper->update($account);
	}
}
