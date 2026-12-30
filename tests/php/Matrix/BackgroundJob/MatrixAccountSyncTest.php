<?php

declare(strict_types=1);
/**
 * SPDX-FileCopyrightText: 2026 Nextcloud GmbH and Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\Talk\Tests\php\Matrix\BackgroundJob;

use OCA\Talk\Config;
use OCA\Talk\Matrix\BackgroundJob\MatrixAccountSync;
use OCA\Talk\Matrix\Sync\SyncService;
use OCP\AppFramework\Utility\ITimeFactory;
use PHPUnit\Framework\MockObject\MockObject;
use Test\TestCase;

class MatrixAccountSyncTest extends TestCase {
	private Config&MockObject $talkConfig;
	private SyncService&MockObject $syncService;
	private MatrixAccountSync $job;

	public function setUp(): void {
		parent::setUp();
		$this->talkConfig = $this->createMock(Config::class);
		$this->syncService = $this->createMock(SyncService::class);
		$this->job = new MatrixAccountSync($this->createMock(ITimeFactory::class), $this->talkConfig, $this->syncService);
	}

	public function testAccountIsSynced(): void {
		$this->talkConfig->method('isMatrixEnabled')->willReturn(true);
		$this->syncService->expects(self::once())->method('syncAccountById')->with('7', MatrixAccountSync::BUDGET);

		self::invokePrivate($this->job, 'run', [MatrixAccountSync::argument('7')]);
	}

	public function testNoSyncWhileTheIntegrationIsDisabled(): void {
		$this->talkConfig->method('isMatrixEnabled')->willReturn(false);
		$this->syncService->expects(self::never())->method('syncAccountById');

		self::invokePrivate($this->job, 'run', [MatrixAccountSync::argument('7')]);
	}

	public function testInvalidArgumentIsIgnored(): void {
		$this->talkConfig->method('isMatrixEnabled')->willReturn(true);
		$this->syncService->expects(self::never())->method('syncAccountById');

		self::invokePrivate($this->job, 'run', [null]);
	}
}
