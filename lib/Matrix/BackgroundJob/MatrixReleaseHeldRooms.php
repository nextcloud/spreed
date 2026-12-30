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
 * Mirrors the encrypted rooms of an account that were held back until its
 * device was verified, in turns until all of them are mirrored
 */
class MatrixReleaseHeldRooms extends QueuedJob {
	/** Seconds a turn may take */
	public const int BUDGET = 25;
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
	 * @return array{account: string}
	 */
	public static function argument(string $accountId): array {
		return ['account' => $accountId];
	}

	#[\Override]
	protected function run($argument): void {
		$accountId = is_array($argument) && is_string($argument['account'] ?? null) ? $argument['account'] : '';
		if ($accountId === '') {
			return;
		}
		$argument = self::argument($accountId);

		// Queued jobs are removed before they run, this brings it back if the process dies
		$this->jobList->scheduleAfter(self::class, $this->time->getTime() + self::WATCHDOG_DELAY, $argument);

		if ($this->talkConfig->isMatrixEnabled()) {
			$next = $this->syncService->releaseHeldRooms($accountId, self::BUDGET);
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
