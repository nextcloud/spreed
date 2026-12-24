<?php

declare(strict_types=1);
/**
 * SPDX-FileCopyrightText: 2026 Nextcloud GmbH and Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\Talk\Tests\php\Matrix\BackgroundJob;

use OCA\Talk\Config;
use OCA\Talk\Matrix\BackgroundJob\MatrixRoomHistoryImport;
use OCA\Talk\Matrix\Sync\SyncService;
use OCP\AppFramework\Utility\ITimeFactory;
use OCP\BackgroundJob\IJobList;
use PHPUnit\Framework\MockObject\MockObject;
use Test\TestCase;

class MatrixRoomHistoryImportTest extends TestCase {
	private IJobList&MockObject $jobList;
	private Config&MockObject $talkConfig;
	private SyncService&MockObject $syncService;
	private MatrixRoomHistoryImport $job;
	/** @var list<array{0: string, 1: mixed, 2: int}> */
	private array $added = [];

	public function setUp(): void {
		parent::setUp();
		$time = $this->createMock(ITimeFactory::class);
		$time->method('getTime')->willReturn(1000);
		$this->jobList = $this->createMock(IJobList::class);
		$this->jobList->method('scheduleAfter')->willReturnCallback(function (string $job, int $runAfter, mixed $argument): void {
			$this->added[] = [$job, $argument, $runAfter];
		});
		$this->talkConfig = $this->createMock(Config::class);
		$this->syncService = $this->createMock(SyncService::class);
		$this->job = new MatrixRoomHistoryImport($time, $this->jobList, $this->talkConfig, $this->syncService);
	}

	public function testUnfinishedImportIsQueuedAgain(): void {
		$this->talkConfig->method('isMatrixEnabled')->willReturn(true);
		$this->syncService->expects(self::once())->method('importRoomHistory')->with('100', MatrixRoomHistoryImport::BUDGET)->willReturn(1030);
		$this->jobList->expects(self::never())->method('remove');

		self::invokePrivate($this->job, 'run', [['matrixRoom' => '100']]);

		self::assertSame([
			// Brings the job back if the process dies during the turn
			[MatrixRoomHistoryImport::class, ['matrixRoom' => '100'], 1000 + MatrixRoomHistoryImport::WATCHDOG_DELAY],
			[MatrixRoomHistoryImport::class, ['matrixRoom' => '100'], 1030],
		], $this->added);
	}

	public function testFinishedImportRemovesTheJob(): void {
		$this->talkConfig->method('isMatrixEnabled')->willReturn(true);
		$this->syncService->method('importRoomHistory')->willReturn(null);
		$this->jobList->expects(self::once())->method('remove')->with(MatrixRoomHistoryImport::class, ['matrixRoom' => '100']);

		self::invokePrivate($this->job, 'run', [['matrixRoom' => '100']]);
	}

	public function testDisabledIntegrationChecksAgainLater(): void {
		$this->talkConfig->method('isMatrixEnabled')->willReturn(false);
		$this->syncService->expects(self::never())->method('importRoomHistory');

		self::invokePrivate($this->job, 'run', [['matrixRoom' => '100']]);

		self::assertSame([1000 + MatrixRoomHistoryImport::DISABLED_DELAY], array_column(array_slice($this->added, 1), 2));
	}

	public function testInvalidArgumentIsDropped(): void {
		$this->syncService->expects(self::never())->method('importRoomHistory');
		$this->jobList->expects(self::never())->method('scheduleAfter');

		self::invokePrivate($this->job, 'run', [null]);
	}
}
