<?php

declare(strict_types=1);
/**
 * SPDX-FileCopyrightText: 2026 Nextcloud GmbH and Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\Talk\Import;

use OC\User\LazyUser;
use OCA\Files_Sharing\Event\UserShareAccessUpdatedEvent;
use OCA\Talk\Model\Attendee;
use OCA\Talk\Model\AttendeeMapper;
use OCA\Talk\Share\RoomShareProvider;
use OCP\EventDispatcher\IEventDispatcher;
use OCP\IUserManager;

/**
 * Which messages use the room shares of imported files. A file has one share
 * per conversation, also when several messages contain it, so the share stays
 * until the last of them is deleted.
 */
class ImportedShares {
	public function __construct(
		private readonly ImportRefMapper $refMapper,
		private readonly RoomShareProvider $shareProvider,
		private readonly AttendeeMapper $attendeeMapper,
		private readonly IEventDispatcher $dispatcher,
		private readonly IUserManager $userManager,
	) {
	}

	/**
	 * Has the server update which shares are mounted for the participants
	 *
	 * @param bool $onlyWithHistoryStart only for those who don't see the whole history
	 */
	public function updateAccess(int $roomId, bool $onlyWithHistoryStart): void {
		foreach ($this->attendeeMapper->getActorsByType($roomId, Attendee::ACTOR_USERS) as $attendee) {
			if (!$onlyWithHistoryStart || $attendee->getHistorySince() > 0) {
				$this->dispatcher->dispatchTyped(new UserShareAccessUpdatedEvent(new LazyUser($attendee->getActorId(), $this->userManager)));
			}
		}
	}

	/**
	 * Notes that a message comment uses the share; the share time follows the
	 * newest message using it, so everybody who can see one of them can open
	 * the file
	 */
	public function recordUse(ImportRef $ref, int $commentId, int $time): void {
		$details = $this->decode($ref);
		$details['uses'][$commentId] = $time;
		$this->save($ref, $details);
	}

	/**
	 * Notes that somebody shared the file into the conversation again in
	 * Talk, which writes a message comment with the existing share
	 */
	public function recordUseInTalk(int $roomId, int $shareId, int $commentId, int $time): void {
		$refs = $this->refMapper->findAllInRoom(null, ImportRef::KIND_SHARE, $roomId, $shareId);
		foreach ($refs as $ref) {
			$this->recordUse($ref, $commentId, $time);
		}
		if ($refs !== []) {
			$this->updateAccess($roomId, true);
		}
	}

	/**
	 * Notes that a message comment using the share is deleted
	 *
	 * @return ?bool whether another message still uses the share, null when no import uses it
	 */
	public function release(int $roomId, int $shareId, int $commentId): ?bool {
		$inUse = null;
		foreach ($this->refMapper->findAllInRoom(null, ImportRef::KIND_SHARE, $roomId, $shareId) as $ref) {
			$inUse ??= false;
			$details = $this->decode($ref);
			if (isset($details['uses'][$commentId])) {
				unset($details['uses'][$commentId]);
			} else {
				// The message the share was created with
				$details['adopted'] = false;
			}

			if ($details['uses'] === [] && !$details['adopted']) {
				$this->refMapper->delete($ref);
				continue;
			}
			$this->save($ref, $details);
			$inUse = true;
		}
		return $inUse;
	}

	/**
	 * @return array{adopted: bool, uses: array<int, int>}
	 */
	private function decode(ImportRef $ref): array {
		$decoded = json_decode((string)$ref->getDetails(), true);
		$uses = [];
		if (is_array($decoded) && is_array($decoded['uses'] ?? null)) {
			foreach ($decoded['uses'] as $commentId => $time) {
				$uses[(int)$commentId] = (int)$time;
			}
		}
		return ['adopted' => is_array($decoded) && !empty($decoded['adopted']), 'uses' => $uses];
	}

	/**
	 * @param array{adopted: bool, uses: array<int, int>} $details
	 */
	private function save(ImportRef $ref, array $details): void {
		$ref->setDetails(json_encode(['adopted' => $details['adopted'], 'uses' => (object)$details['uses']], JSON_THROW_ON_ERROR));
		$this->refMapper->update($ref);
		if (!$details['adopted'] && $details['uses'] !== []) {
			$this->shareProvider->setImportedShareTime($ref->getObjectId(), max($details['uses']));
		}
	}
}
