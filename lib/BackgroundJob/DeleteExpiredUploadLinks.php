<?php

declare(strict_types=1);
/**
 * SPDX-FileCopyrightText: 2026 Nextcloud GmbH and Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\Talk\BackgroundJob;

use OCA\Talk\Service\UploadsWithoutStorageService;
use OCP\AppFramework\Utility\ITimeFactory;
use OCP\BackgroundJob\IJob;
use OCP\BackgroundJob\TimedJob;

/**
 * Deletes the folders of upload links that expired before the upload was posted
 */
class DeleteExpiredUploadLinks extends TimedJob {
	public function __construct(
		ITimeFactory $time,
		private readonly UploadsWithoutStorageService $uploadsWithoutStorageService,
	) {
		parent::__construct($time);

		$this->setInterval(60 * 60);
		$this->setTimeSensitivity(IJob::TIME_INSENSITIVE);
	}

	#[\Override]
	protected function run($argument): void {
		$this->uploadsWithoutStorageService->deleteExpiredUploadLinks();
	}
}
