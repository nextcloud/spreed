<?php

declare(strict_types=1);
/**
 * SPDX-FileCopyrightText: 2026 Nextcloud GmbH and Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\Talk\Matrix\Listener;

use OCA\Talk\Events\BeforeAttendeesAddedEvent;
use OCA\Talk\Events\BeforeGuestJoinedRoomEvent;
use OCA\Talk\Events\BeforeUserJoinedRoomEvent;
use OCA\Talk\Exceptions\ForbiddenException;
use OCA\Talk\Matrix\Model\AccountMapper;
use OCA\Talk\Matrix\Model\MatrixRoomMapper;
use OCA\Talk\Model\Attendee;
use OCA\Talk\Room;
use OCP\AppFramework\Db\DoesNotExistException;
use OCP\EventDispatcher\Event;
use OCP\EventDispatcher\IEventListener;

/**
 * A mirrored Matrix room belongs to one linked account and shows the messages
 * it decrypted, so no other user or guest may be added to it or join it. The
 * other members of the Matrix room take part as Matrix actors for now.
 *
 * @template-implements IEventListener<Event>
 */
class LinkedUserOnlyListener implements IEventListener {
	public function __construct(
		private readonly MatrixRoomMapper $roomMapper,
		private readonly AccountMapper $accountMapper,
	) {
	}

	#[\Override]
	public function handle(Event $event): void {
		if (!$event instanceof BeforeAttendeesAddedEvent
			&& !$event instanceof BeforeUserJoinedRoomEvent
			&& !$event instanceof BeforeGuestJoinedRoomEvent) {
			return;
		}
		$room = $event->getRoom();
		if ($room->getObjectType() !== Room::OBJECT_TYPE_MATRIX) {
			return;
		}

		if ($event instanceof BeforeAttendeesAddedEvent) {
			$linkedUser = $this->getLinkedUser($room);
			foreach ($event->getAttendees() as $attendee) {
				if ($attendee->getActorType() !== Attendee::ACTOR_MATRIX
					&& ($attendee->getActorType() !== Attendee::ACTOR_USERS || $attendee->getActorId() !== $linkedUser)) {
					throw new ForbiddenException('Only the linked account of a Matrix conversation can be added as user');
				}
			}
		} elseif ($event instanceof BeforeUserJoinedRoomEvent) {
			if ($event->getUser()->getUID() !== $this->getLinkedUser($room)) {
				$event->setCancelJoin(true);
			}
		} else {
			$event->setCancelJoin(true);
		}
	}

	/**
	 * @return string|null User id of the linked account, null when the mirror is gone
	 */
	protected function getLinkedUser(Room $room): ?string {
		try {
			$accountId = $this->roomMapper->getById($room->getObjectId())->getAccountId();
			return $this->accountMapper->getById($accountId)->getUserId();
		} catch (DoesNotExistException) {
			return null;
		}
	}
}
