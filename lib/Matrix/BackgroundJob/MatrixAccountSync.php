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
use OCP\BackgroundJob\QueuedJob;

/**
 * Syncs an account once right after it was linked or logged in again, so its
 * rooms are mirrored without waiting for the interval of {@see MatrixSync}
 */
class MatrixAccountSync extends QueuedJob {
	/** Seconds the sync may take, later batches are left to {@see MatrixSync} */
	public const int BUDGET = 25;

	public function __construct(
		ITimeFactory $time,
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
		if ($accountId === '' || !$this->talkConfig->isMatrixEnabled()) {
			return;
		}
		$this->syncService->syncAccountById($accountId, self::BUDGET);
	}
}
