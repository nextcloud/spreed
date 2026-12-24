<?php

declare(strict_types=1);
/**
 * SPDX-FileCopyrightText: 2026 Nextcloud GmbH and Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\Talk\Tests\php\Matrix\BackgroundJob;

use OCA\Talk\Config;
use OCA\Talk\Matrix\BackgroundJob\MatrixReleaseHeldRooms;
use OCA\Talk\Matrix\Sync\SyncService;
use OCP\AppFramework\Utility\ITimeFactory;
use OCP\BackgroundJob\IJobList;
use PHPUnit\Framework\MockObject\MockObject;
use Test\TestCase;

class MatrixReleaseHeldRoomsTest extends TestCase {
	private IJobList&MockObject $jobList;
	private Config&MockObject $talkConfig;
	private SyncService&MockObject $syncService;
	private MatrixReleaseHeldRooms $job;
	/** @var list<int> */
	private array $scheduled = [];

	public function setUp(): void {
		parent::setUp();
		$time = $this->createMock(ITimeFactory::class);
		$time->method('getTime')->willReturn(1000);
		$this->jobList = $this->createMock(IJobList::class);
		$this->jobList->method('scheduleAfter')->willReturnCallback(function (string $job, int $runAfter, array $argument): void {
			self::assertSame([MatrixReleaseHeldRooms::class, ['account' => '7']], [$job, $argument]);
			$this->scheduled[] = $runAfter;
		});
		$this->talkConfig = $this->createMock(Config::class);
		$this->syncService = $this->createMock(SyncService::class);
		$this->job = new MatrixReleaseHeldRooms($time, $this->jobList, $this->talkConfig, $this->syncService);
	}

	public function testRemainingRoomsAreReleasedInTheNextTurn(): void {
		$this->talkConfig->method('isMatrixEnabled')->willReturn(true);
		$this->syncService->expects(self::once())->method('releaseHeldRooms')->with('7', MatrixReleaseHeldRooms::BUDGET)->willReturn(1025);
		$this->jobList->expects(self::never())->method('remove');

		self::invokePrivate($this->job, 'run', [MatrixReleaseHeldRooms::argument('7')]);

		self::assertSame([1000 + MatrixReleaseHeldRooms::WATCHDOG_DELAY, 1025], $this->scheduled);
	}

	public function testJobEndsWhenAllRoomsAreReleased(): void {
		$this->talkConfig->method('isMatrixEnabled')->willReturn(true);
		$this->syncService->method('releaseHeldRooms')->willReturn(null);
		$this->jobList->expects(self::once())->method('remove')->with(MatrixReleaseHeldRooms::class, ['account' => '7']);

		self::invokePrivate($this->job, 'run', [MatrixReleaseHeldRooms::argument('7')]);
	}

	public function testDisabledIntegrationChecksAgainLater(): void {
		$this->talkConfig->method('isMatrixEnabled')->willReturn(false);
		$this->syncService->expects(self::never())->method('releaseHeldRooms');

		self::invokePrivate($this->job, 'run', [MatrixReleaseHeldRooms::argument('7')]);

		self::assertSame([1000 + MatrixReleaseHeldRooms::WATCHDOG_DELAY, 1000 + MatrixReleaseHeldRooms::DISABLED_DELAY], $this->scheduled);
	}

	public function testInvalidArgumentIsDropped(): void {
		$this->jobList->expects(self::never())->method('scheduleAfter');
		$this->syncService->expects(self::never())->method('releaseHeldRooms');

		self::invokePrivate($this->job, 'run', [null]);
	}
}
