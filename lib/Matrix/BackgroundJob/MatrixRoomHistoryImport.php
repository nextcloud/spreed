<?php

declare(strict_types=1);
/**
 * SPDX-FileCopyrightText: 2026 Nextcloud GmbH and Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\Talk\Matrix\BackgroundJob;

use OCA\Talk\Config;
use OCA\Talk\Matrix\Sync\SyncService;
use OCP\AppFramework\Utility\ITimeFactory;
use OCP\BackgroundJob\IJobList;
use OCP\BackgroundJob\QueuedJob;

/**
 * Imports the history of one mirrored Matrix room in short turns. After each
 * turn the job queues itself again, behind the jobs that waited longer, so the
 * rooms take turns and small ones finish quickly.
 */
class MatrixRoomHistoryImport extends QueuedJob {
	/** Seconds a turn may take */
	public const int BUDGET = 30;
	/** Seconds after which the job runs again when its process died during the turn */
	public const int WATCHDOG_DELAY = 900;
	/** Seconds until the job checks again while the Matrix integration is disabled */
	public const int DISABLED_DELAY = 3600;

	public function __construct(
		ITimeFactory $time,
		private readonly IJobList $jobList,
		private readonly Config $talkConfig,
		private readonly SyncService $syncService,
	) {
		parent::__construct($time);
	}

	/**
	 * @param string $matrixRoomEntityId Id of the MatrixRoom entity, the mirror of the Matrix room for one account
	 * @return array{matrixRoom: string}
	 */
	public static function argument(string $matrixRoomEntityId): array {
		return ['matrixRoom' => $matrixRoomEntityId];
	}

	#[\Override]
	protected function run($argument): void {
		$matrixRoomEntityId = is_array($argument) && is_string($argument['matrixRoom'] ?? null) ? $argument['matrixRoom'] : '';
		if ($matrixRoomEntityId === '') {
			return;
		}
		$argument = self::argument($matrixRoomEntityId);

		// Queued jobs are removed before they run, this brings it back if the process dies
		$this->jobList->scheduleAfter(self::class, $this->time->getTime() + self::WATCHDOG_DELAY, $argument);

		if ($this->talkConfig->isMatrixEnabled()) {
			$next = $this->syncService->importRoomHistory($matrixRoomEntityId, self::BUDGET);
		} else {
			$next = $this->time->getTime() + self::DISABLED_DELAY;
		}

		if ($next === null) {
			$this->jobList->remove(self::class, $argument);
		} else {
			$this->jobList->scheduleAfter(self::class, $next, $argument);
		}
	}
}
