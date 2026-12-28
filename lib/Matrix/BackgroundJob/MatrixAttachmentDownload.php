<?php

declare(strict_types=1);
/**
 * SPDX-FileCopyrightText: 2026 Nextcloud GmbH and Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\Talk\Matrix\BackgroundJob;

use OCA\Talk\Exceptions\RoomNotFoundException;
use OCA\Talk\Manager;
use OCA\Talk\Matrix\Service\AttachmentLoader;
use OCP\AppFramework\Utility\ITimeFactory;
use OCP\BackgroundJob\QueuedJob;

/**
 * Downloads the attachments of messages that a client loaded, when there was
 * no time left for them in its request
 */
class MatrixAttachmentDownload extends QueuedJob {
	public function __construct(
		ITimeFactory $time,
		private readonly Manager $manager,
		private readonly AttachmentLoader $attachmentLoader,
	) {
		parent::__construct($time);
	}

	/**
	 * @param list<int> $commentIds
	 * @return array{room: int, comments: list<int>}
	 */
	public static function argument(int $roomId, array $commentIds): array {
		return ['room' => $roomId, 'comments' => $commentIds];
	}

	/**
	 * @throws \JsonException
	 */
	#[\Override]
	protected function run($argument): void {
		try {
			$room = $this->manager->getRoomById((int)$argument['room']);
		} catch (RoomNotFoundException) {
			return;
		}
		$this->attachmentLoader->loadInBackground($room, array_map(intval(...), $argument['comments']));
	}
}
