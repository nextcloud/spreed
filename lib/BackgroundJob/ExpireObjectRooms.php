<?php

declare(strict_types=1);
/**
 * SPDX-FileCopyrightText: 2025 Nextcloud GmbH and Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\Talk\BackgroundJob;

use OCA\Talk\Config;
use OCA\Talk\Import\ImportRefMapper;
use OCA\Talk\Manager;
use OCA\Talk\Room;
use OCA\Talk\Service\RoomService;
use OCP\AppFramework\Services\IAppConfig;
use OCP\AppFramework\Utility\ITimeFactory;
use OCP\BackgroundJob\IJob;
use OCP\BackgroundJob\TimedJob;
use Psr\Log\LoggerInterface;

class ExpireObjectRooms extends TimedJob {

	public function __construct(
		ITimeFactory $timeFactory,
		private readonly Manager $manager,
		private readonly RoomService $roomService,
		private readonly LoggerInterface $logger,
		private readonly IAppConfig $appConfig,
		private readonly ImportRefMapper $importRefMapper,
	) {
		parent::__construct($timeFactory);
		$this->setInterval(60 * 60);
		$this->setTimeSensitivity(IJob::TIME_SENSITIVE);
	}

	#[\Override]
	protected function run($argument): void {
		$phoneRetention = $this->appConfig->getAppValueInt(Config::RETENTION_PHONE_ROOMS);
		if ($phoneRetention !== 0) {
			$this->executeRetention(Room::OBJECT_TYPE_PHONE_TEMPORARY, $phoneRetention * 24 * 3600);
		}

		$eventRetention = $this->appConfig->getAppValueInt(Config::RETENTION_EVENT_ROOMS);
		if ($eventRetention !== 0) {
			$this->executeRetention(Room::OBJECT_TYPE_EVENT, $eventRetention * 24 * 3600);
		}

		$instantMeetingRetention = $this->appConfig->getAppValueInt(Config::RETENTION_INSTANT_MEETINGS);
		if ($instantMeetingRetention !== 0) {
			$this->executeRetention(Room::OBJECT_TYPE_INSTANT_MEETING, $instantMeetingRetention * 24 * 3600);
		}

		// Classified conversations are deleted (default 7 days) after a
		// call happened, unless a moderator kept them (object_type is then
		// "classified_persist" and no longer matched here).
		$classifiedRetention = $this->appConfig->getAppValueInt(Config::RETENTION_CLASSIFIED_ROOMS);
		if ($classifiedRetention !== 0) {
			$this->executeRetention(Room::OBJECT_TYPE_CLASSIFIED, $classifiedRetention);
		}
		// expire all rooms for share password by video conference types after four hours to clean up
		// as these rooms cannot be used anymore. Messages can be shared in it, but no one can join anymore by design.
		$this->executeRetention(Room::OBJECT_TYPE_VIDEO_VERIFICATION, 4 * 3600);
	}

	protected function executeRetention(string $objectType, int $retentionSeconds): void {
		$now = $this->time->getTime();
		$minimumLastActivity = $now - $retentionSeconds;
		$rooms = $this->manager->getExpiringRoomsForObjectType($objectType, $minimumLastActivity);
		$importedRoomIds = $rooms === [] ? [] : $this->importRefMapper->getImportedRoomIds();

		$numDeletedRooms = 0;
		foreach ($rooms as $room) {
			if (isset($importedRoomIds[$room->getId()])) {
				// Imported history is old by nature, it does not expire
				continue;
			}

			if ($objectType === Room::OBJECT_TYPE_EVENT) {
				[, $endTime] = explode('#', $room->getObjectId());
				// Event time is in the future, so don't even consider deleting
				// or if there is a still ongoing video conference, don't delete it either
				if ($endTime >= $minimumLastActivity || $room->getActiveSince() !== null) {
					continue;
				}
			}

			$this->roomService->deleteRoom($room);
			$numDeletedRooms++;
		}

		$this->logger->info('Deleted {numDeletedRooms} {objectType} rooms because they did not have activity for {retentionSeconds} seconds', [
			'objectType' => $objectType,
			'numDeletedRooms' => $numDeletedRooms,
			'retentionSeconds' => $retentionSeconds,
		]);
	}
}
