<?php

declare(strict_types=1);
/**
 * SPDX-FileCopyrightText: 2026 Nextcloud GmbH and Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\Talk\Tests\php\Matrix\Sync;

use OCA\Talk\Matrix\BackgroundJob\MatrixReleaseHeldRooms;
use OCA\Talk\Matrix\BackgroundJob\MatrixRoomHistoryImport;
use OCA\Talk\Matrix\Client\Client;
use OCA\Talk\Matrix\Client\Exception\TransportException;
use OCA\Talk\Matrix\Client\Exception\UnknownTokenException;
use OCA\Talk\Matrix\Client\Model\SyncBatch;
use OCA\Talk\Matrix\Model\Account;
use OCA\Talk\Matrix\Model\AccountMapper;
use OCA\Talk\Matrix\Model\MatrixRoom;
use OCA\Talk\Matrix\Model\MatrixRoomMapper;
use OCA\Talk\Matrix\Service\AccountService;
use OCA\Talk\Matrix\Service\ExclusiveLock;
use OCA\Talk\Matrix\Sync\RoomSyncService;
use OCA\Talk\Matrix\Sync\SyncService;
use OCP\AppFramework\Db\DoesNotExistException;
use OCP\AppFramework\Utility\ITimeFactory;
use OCP\BackgroundJob\IJobList;
use OCP\Lock\LockedException;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\MockObject\MockObject;
use Psr\Log\LoggerInterface;
use Test\TestCase;

class SyncServiceTest extends TestCase {
	private AccountMapper&MockObject $accountMapper;
	private AccountService&MockObject $accountService;
	private RoomSyncService&MockObject $roomSyncService;
	private Client&MockObject $client;
	/** @var array{rooms: int, messages: int, failed: int} */
	private array $historyStats = ['rooms' => 0, 'messages' => 0, 'failed' => 0];
	/** @var list<int> Deadlines the history was loaded with */
	private array $historyDeadlines = [];
	/** @var list<list<int>> History states the history was loaded for */
	private array $historyStates = [];
	private MatrixRoomMapper&MockObject $roomMapper;
	private ExclusiveLock&MockObject $exclusiveLock;
	private IJobList&MockObject $jobList;
	private ITimeFactory&MockObject $timeFactory;
	private SyncService $service;

	protected function setUp(): void {
		parent::setUp();
		$this->accountMapper = $this->createMock(AccountMapper::class);
		$this->accountService = $this->createMock(AccountService::class);
		$this->roomSyncService = $this->createMock(RoomSyncService::class);
		$this->client = $this->createMock(Client::class);
		$this->accountService->method('getClient')->willReturn($this->client);
		$this->roomSyncService->method('loadHistory')->willReturnCallback(function (Account $account, Client $client, int $deadline, array $states): array {
			$this->historyDeadlines[] = $deadline;
			$this->historyStates[] = $states;
			return $this->historyStats;
		});
		$this->roomMapper = $this->createMock(MatrixRoomMapper::class);
		$this->exclusiveLock = $this->createMock(ExclusiveLock::class);
		$this->jobList = $this->createMock(IJobList::class);
		$this->exclusiveLock->method('run')->willReturnCallback(static fn (string $key, \Closure $callback): mixed => $callback());
		$this->timeFactory = $this->createMock(ITimeFactory::class);
		$this->timeFactory->method('getTime')->willReturn(1000);
		$this->service = $this->createService();
	}

	private function createService(): SyncService {
		return new SyncService(
			$this->accountMapper,
			$this->accountService,
			$this->roomSyncService,
			$this->roomMapper,
			$this->exclusiveLock,
			$this->jobList,
			$this->timeFactory,
			$this->createMock(LoggerInterface::class),
		);
	}

	private function account(?string $nextBatch = null, int $status = Account::STATUS_ACTIVE): Account {
		return Account::fromRow([
			'id' => '7',
			'mxid' => '@alice:example.org',
			'status' => $status,
			'next_batch' => $nextBatch,
			'filter_id' => $nextBatch === null ? null : 'filter',
		]);
	}

	private static function batch(string $nextBatch, bool $empty = false): SyncBatch {
		return SyncBatch::fromArray([
			'next_batch' => $nextBatch,
			'rooms' => ['leave' => $empty ? [] : ['!room:example.org' => []]],
		]);
	}

	public function testInactiveAccountIsSkipped(): void {
		$this->accountMapper->expects(self::never())->method('acquireLock');

		self::assertNull($this->service->syncAccount($this->account(null, Account::STATUS_TOKEN_INVALID), 10));
	}

	public function testLockedAccountIsSkipped(): void {
		$account = $this->account();
		$this->accountMapper->method('acquireLock')->with($account, 1000, 1070)->willReturn(null);
		$this->client->expects(self::never())->method('sync');

		self::assertNull($this->service->syncAccount($account, 10));
	}

	public function testInitialSync(): void {
		$account = $this->account();
		$this->accountMapper->method('acquireLock')->willReturnArgument(0);
		$this->client->expects(self::once())
			->method('createFilter')
			->with('@alice:example.org', SyncService::FILTER)
			->willReturn('filter');
		$this->client->expects(self::exactly(2))
			->method('sync')
			->willReturnCallback(fn (string $since, string $filterId): SyncBatch => match ($since) {
				'' => self::batch('first'),
				'first' => self::batch('second', true),
			});
		$this->roomSyncService->expects(self::exactly(2))
			->method('process')
			->willReturnCallback(function (Account $account, Client $client, SyncBatch $batch, bool $initial): array {
				self::assertSame($this->client, $client);
				self::assertSame($batch->nextBatch === 'first', $initial, 'Only the first batch is from the initial sync');
				return ['rooms' => 2, 'messages' => $initial ? 5 : 1, 'failed' => 0];
			});
		$this->accountMapper->expects(self::once())->method('releaseLock')->with($account);

		self::assertSame(['batches' => 2, 'rooms' => 4, 'messages' => 6, 'failed' => 0], $this->service->syncAccount($account, 10));
		self::assertSame('second', $account->getNextBatch());
		self::assertSame('filter', $account->getFilterId());
		self::assertSame(1000, $account->getLastSync());
		self::assertNull($account->getLastError());
	}

	public function testFailedRoomInInitialSyncDoesNotRepeatIt(): void {
		$account = $this->account();
		$this->accountMapper->method('acquireLock')->willReturnArgument(0);
		$this->client->method('createFilter')->willReturn('filter');
		$this->client->expects(self::exactly(2))
			->method('sync')
			->willReturnCallback(fn (string $since): SyncBatch => match ($since) {
				'' => self::batch('first'),
				'first' => self::batch('second', true),
			});
		$this->roomSyncService->method('process')->willReturnCallback(static fn (Account $account, Client $client, SyncBatch $batch, bool $initial): array => ['rooms' => 1, 'messages' => 0, 'failed' => $initial ? 1 : 0]);

		$this->service->syncAccount($account, 30);

		self::assertSame('second', $account->getNextBatch(), 'The failed room is synced again on its own');
	}

	public function testFailedRoomsAreSyncedAgain(): void {
		$account = $this->account('first');
		$account->setFailedRoomsArray(['!room:example.org' => ['attempts' => 0, 'retryAt' => 900]]);
		$this->accountMapper->method('acquireLock')->willReturnArgument(0);
		$this->client->method('sync')->willReturn(self::batch('second', true));
		$this->roomSyncService->method('process')->willReturn(['rooms' => 0, 'messages' => 0, 'failed' => 0]);
		$this->roomSyncService->expects(self::once())
			->method('retryFailedRooms')
			->with($account, $this->client, 1030)
			->willReturnCallback(static function (Account $account): array {
				$account->setFailedRoomsArray([]);
				return ['rooms' => 1, 'messages' => 3, 'failed' => 0];
			});
		$this->accountMapper->expects(self::exactly(2))->method('update')->with($account);

		self::assertSame(['batches' => 1, 'rooms' => 1, 'messages' => 3, 'failed' => 0], $this->service->syncAccount($account, 30));
		self::assertNull($account->getFailedRooms());
		self::assertNull($account->getLastError());
	}

	public function testFailedRetryIsReported(): void {
		$account = $this->account('first');
		$account->setFailedRoomsArray(['!room:example.org' => ['attempts' => 0, 'retryAt' => 900]]);
		$this->accountMapper->method('acquireLock')->willReturnArgument(0);
		$this->client->method('sync')->willReturn(self::batch('second', true));
		$this->roomSyncService->method('process')->willReturn(['rooms' => 0, 'messages' => 0, 'failed' => 0]);
		$this->roomSyncService->method('retryFailedRooms')->willReturn(['rooms' => 0, 'messages' => 0, 'failed' => 1]);

		$this->service->syncAccount($account, 30);

		self::assertSame('1 rooms failed to sync again, see the log', $account->getLastError());
	}

	public function testVerifiedDeviceQueuesTheRelease(): void {
		$account = $this->account('first');
		$this->accountMapper->method('acquireLock')->willReturnArgument(0);
		$this->client->method('sync')->willReturn(self::batch('second', true));
		$this->roomSyncService->method('process')->willReturn(['rooms' => 0, 'messages' => 0, 'failed' => 0]);
		$this->roomSyncService->method('canReleaseHeldRooms')->with($account, $this->client)->willReturn(true);
		// Many rooms don't fit into the budget of the sync
		$this->jobList->expects(self::once())->method('add')->with(MatrixReleaseHeldRooms::class, ['account' => '7']);

		$this->service->syncAccount($account, 30);
	}

	public function testNoReleaseWhileHeldBack(): void {
		$this->accountMapper->method('acquireLock')->willReturnArgument(0);
		$this->client->method('sync')->willReturn(self::batch('second', true));
		$this->roomSyncService->method('process')->willReturn(['rooms' => 0, 'messages' => 0, 'failed' => 0]);
		$this->roomSyncService->method('canReleaseHeldRooms')->willReturn(false);
		$this->jobList->expects(self::never())->method('add');

		$this->service->syncAccount($this->account('first'), 30);
	}

	public function testNoRetryWithoutFailedRooms(): void {
		$account = $this->account('first');
		$this->accountMapper->method('acquireLock')->willReturnArgument(0);
		$this->client->method('sync')->willReturn(self::batch('second', true));
		$this->roomSyncService->method('process')->willReturn(['rooms' => 0, 'messages' => 0, 'failed' => 0]);
		$this->roomSyncService->expects(self::never())->method('retryFailedRooms');

		$this->service->syncAccount($account, 30);
	}

	public function testFailedRoomInIncrementalSyncIsSkipped(): void {
		$account = $this->account('first');
		$this->accountMapper->method('acquireLock')->willReturnArgument(0);
		$this->client->expects(self::never())->method('createFilter');
		$this->client->method('sync')->with('first', 'filter')->willReturn(self::batch('second', true));
		$this->roomSyncService->method('process')->willReturn(['rooms' => 0, 'messages' => 0, 'failed' => 1]);

		$this->service->syncAccount($account, 10);

		self::assertSame('second', $account->getNextBatch());
		self::assertSame('1 rooms failed to sync, see the log', $account->getLastError());
	}

	public function testSyncContinuesFromTheStoredAccount(): void {
		$stale = $this->account('first');
		$stored = $this->account('second');
		$this->accountMapper->method('acquireLock')->with($stale)->willReturn($stored);
		$this->client->expects(self::once())->method('sync')->with('second', 'filter')->willReturn(self::batch('third', true));
		$this->roomSyncService->expects(self::once())->method('process')->with($stored)->willReturn(['rooms' => 0, 'messages' => 0, 'failed' => 0]);
		$this->accountMapper->expects(self::once())->method('update')->with($stored);

		$this->service->syncAccount($stale, 30);

		self::assertSame('third', $stored->getNextBatch());
		self::assertSame('first', $stale->getNextBatch());
	}

	public function testForegroundSyncWaitsForNews(): void {
		$account = $this->account('first');
		$this->accountService->method('getForUser')->with('alice')->willReturn($account);
		$this->accountMapper->expects(self::once())->method('acquireLock')->with($account, 1000, 1000 + 20 + SyncService::LOCK_SECONDS)->willReturnArgument(0);
		$this->client->expects(self::exactly(2))
			->method('sync')
			->willReturnMap([
				['first', 'filter', 20000, self::batch('second')],
				['second', 'filter', 0, self::batch('third', true)],
			]);
		$this->roomSyncService->method('process')->willReturn(['rooms' => 0, 'messages' => 0, 'failed' => 0]);

		$this->service->foregroundSync('alice', 20);

		self::assertSame('third', $account->getNextBatch());
	}

	public function testForegroundSyncSkipsInitialSync(): void {
		$this->accountService->method('getForUser')->with('alice')->willReturn($this->account());
		$this->accountMapper->expects(self::never())->method('acquireLock');

		$this->service->foregroundSync('alice', 20);
	}

	public function testRejectedToken(): void {
		$account = $this->account('first');
		$this->accountMapper->method('acquireLock')->willReturnArgument(0);
		$this->client->method('sync')->willThrowException(new UnknownTokenException('Token expired', 401, 'M_UNKNOWN_TOKEN'));
		$this->accountService->expects(self::once())->method('markTokenInvalid')->with($account, 'Token expired');
		$this->accountMapper->expects(self::once())->method('releaseLock')->with($account);

		$this->service->syncAccount($account, 30);
	}

	public function testUnreachableHomeserver(): void {
		$account = $this->account('first');
		$this->accountMapper->method('acquireLock')->willReturnArgument(0);
		$this->client->method('sync')->willThrowException(new TransportException('Homeserver unreachable'));
		$this->accountService->expects(self::never())->method('markTokenInvalid');
		$this->accountMapper->expects(self::once())->method('releaseLock')->with($account);

		$this->service->syncAccount($account, 30);

		self::assertSame('first', $account->getNextBatch());
		self::assertSame('Homeserver unreachable', $account->getLastError());
	}

	public function testFailedRoomsAreSyncedAgainWhenTheSyncFails(): void {
		$account = $this->account('first');
		$account->setFailedRoomsArray(['!room:example.org' => ['attempts' => 0, 'retryAt' => 900]]);
		$this->accountMapper->method('acquireLock')->willReturnArgument(0);
		$this->client->method('sync')->willReturn(self::batch('second'));
		$this->roomSyncService->method('process')->willThrowException(new \RuntimeException('Database error'));
		$this->roomSyncService->expects(self::once())
			->method('retryFailedRooms')
			->willReturn(['rooms' => 0, 'messages' => 0, 'failed' => 1]);

		self::assertSame(['batches' => 0, 'rooms' => 0, 'messages' => 0, 'failed' => 1], $this->service->syncAccount($account, 30));
		self::assertSame('Database error', $account->getLastError(), 'The error of the regular sync is kept');
	}

	public function testGapsAreLoadedWithTheTimeThatIsLeft(): void {
		$account = $this->account('first');
		$this->accountMapper->method('acquireLock')->willReturnArgument(0);
		$this->client->method('sync')->willReturn(self::batch('second', true));
		$this->roomSyncService->method('process')->willReturn(['rooms' => 1, 'messages' => 1, 'failed' => 0]);
		$this->historyStats = ['rooms' => 2, 'messages' => 200, 'failed' => 0];

		self::assertSame(['batches' => 1, 'rooms' => 3, 'messages' => 201, 'failed' => 0], $this->service->syncAccount($account, 30));
		self::assertSame([1030], $this->historyDeadlines);
		self::assertSame([RoomSyncService::GAP_STATES], $this->historyStates, 'The history import has its own job');
		self::assertNull($account->getLastError());
	}

	public function testWaitingGapsAreLoadedBeforeTheSync(): void {
		$account = $this->account('first');
		$this->accountMapper->method('acquireLock')->willReturnArgument(0);
		$this->roomSyncService->method('hasHistoryToLoad')->with($account, RoomSyncService::GAP_STATES)->willReturn(true);
		$this->client->method('sync')->willReturnCallback(function (): SyncBatch {
			$this->historyStates[] = ['sync'];
			return self::batch('second', true);
		});
		$this->roomSyncService->method('process')->willReturn(['rooms' => 0, 'messages' => 0, 'failed' => 0]);
		$this->historyStats = ['rooms' => 1, 'messages' => 1, 'failed' => 0];

		self::assertSame(['batches' => 1, 'rooms' => 2, 'messages' => 2, 'failed' => 0], $this->service->syncAccount($account, 30, 30));
		// Before the long poll, so an open conversation is unlocked right away
		self::assertSame([RoomSyncService::GAP_STATES, ['sync'], RoomSyncService::GAP_STATES], $this->historyStates);
		self::assertSame([1000 + RoomSyncService::GAP_LOAD_SECONDS, 1030], $this->historyDeadlines);
	}

	public function testWaitingGapsBeforeTheSyncStayWithinTheBudget(): void {
		$this->accountMapper->method('acquireLock')->willReturnArgument(0);
		$this->roomSyncService->method('hasHistoryToLoad')->willReturn(true);
		$this->client->method('sync')->willReturn(self::batch('second', true));
		$this->roomSyncService->method('process')->willReturn(['rooms' => 0, 'messages' => 0, 'failed' => 0]);

		$this->service->syncAccount($this->account('first'), 2);

		self::assertSame(1002, $this->historyDeadlines[0]);
	}

	public function testFailedHistoryIsReported(): void {
		$account = $this->account('first');
		$this->accountMapper->method('acquireLock')->willReturnArgument(0);
		$this->client->method('sync')->willReturn(self::batch('second', true));
		$this->roomSyncService->method('process')->willReturn(['rooms' => 0, 'messages' => 0, 'failed' => 0]);
		$this->historyStats = ['rooms' => 0, 'messages' => 0, 'failed' => 1];

		$this->service->syncAccount($account, 10);

		self::assertSame('1 rooms failed to load their history, see the log', $account->getLastError());
	}

	public function testNoHistoryWithoutTimeLeft(): void {
		$this->accountMapper->method('acquireLock')->willReturnArgument(0);
		$this->client->method('sync')->willReturn(self::batch('second', true));
		$this->roomSyncService->method('process')->willReturn(['rooms' => 0, 'messages' => 0, 'failed' => 0]);

		$this->service->syncAccount($this->account('first'), 0);

		self::assertSame([], $this->historyDeadlines);
	}

	public function testNoHistoryWhenTheSyncFails(): void {
		$this->accountMapper->method('acquireLock')->willReturnArgument(0);
		$this->client->method('sync')->willThrowException(new TransportException('Homeserver unreachable'));

		$this->service->syncAccount($this->account('first'), 30);

		self::assertSame([], $this->historyDeadlines, 'The homeserver is likely unavailable for the history as well');
	}

	public function testNoRetryWithRejectedToken(): void {
		$account = $this->account('first');
		$account->setFailedRoomsArray(['!room:example.org' => ['attempts' => 0, 'retryAt' => 900]]);
		$this->accountMapper->method('acquireLock')->willReturnArgument(0);
		$this->client->method('sync')->willThrowException(new UnknownTokenException('Token expired', 401, 'M_UNKNOWN_TOKEN'));
		$this->roomSyncService->expects(self::never())->method('retryFailedRooms');
		$this->accountService->expects(self::once())->method('markTokenInvalid');

		$this->service->syncAccount($account, 30);
	}

	public function testSyncOfRemovedAccountIsSkipped(): void {
		$this->accountMapper->method('getById')->with('7')->willThrowException(new DoesNotExistException(''));
		$this->accountMapper->expects(self::never())->method('acquireLock');

		$this->service->syncAccountById('7', 25);
	}

	public function testSyncById(): void {
		$account = $this->account();
		$this->accountMapper->method('getById')->with('7')->willReturn($account);
		$this->accountMapper->expects(self::once())->method('acquireLock')->with($account, 1000, 1000 + 25 + SyncService::LOCK_SECONDS)->willReturn(null);

		$this->service->syncAccountById('7', 25);
	}

	private function importingRoom(int $state = MatrixRoom::HISTORY_IMPORT, int $retryAt = 0): MatrixRoom {
		$matrixRoom = MatrixRoom::fromRow([
			'id' => '100',
			'account_id' => '7',
			'matrix_room_id' => '!room:example.org',
			'history_state' => $state,
			'history_retry_at' => $retryAt,
		]);
		$this->roomMapper->method('getById')->with('100')->willReturn($matrixRoom);
		return $matrixRoom;
	}

	/**
	 * @param ?int $nextState History state the turn leaves the room in
	 */
	private function importTurn(MatrixRoom $matrixRoom, ?int $nextState = null, bool $failed = false): void {
		$this->roomSyncService->expects(self::once())
			->method('loadRoomHistory')
			->with(self::anything(), $this->client, $matrixRoom, 1030)
			->willReturnCallback(static function (Account $account, Client $client, MatrixRoom $matrixRoom) use ($nextState, $failed): array {
				if ($nextState !== null) {
					$matrixRoom->setHistoryState($nextState);
				}
				return ['messages' => 2, 'loaded' => !$failed, 'failed' => $failed, 'unavailable' => false];
			});
	}

	public function testRoomHistoryIsImportedWithoutTheSyncLock(): void {
		$matrixRoom = $this->importingRoom();
		$this->accountMapper->method('getById')->with('7')->willReturn($this->account('first'));
		$this->accountMapper->expects(self::never())->method('acquireLock');
		$this->importTurn($matrixRoom);

		self::assertSame(1000, $this->service->importRoomHistory('100', 30), 'Continues in the next turn');
	}

	public function testRoomHistoryContinuesAfterTheRetryDelay(): void {
		$matrixRoom = $this->importingRoom();
		$account = $this->account('first');
		$this->accountMapper->method('getById')->willReturn($account);
		$this->roomSyncService->method('loadRoomHistory')->willReturnCallback(static function (Account $account, Client $client, MatrixRoom $matrixRoom): array {
			$matrixRoom->setHistoryRetryAt(1500);
			return ['messages' => 0, 'loaded' => false, 'failed' => true, 'unavailable' => false];
		});

		self::assertSame(1500, $this->service->importRoomHistory('100', 30));
		self::assertSame('The history of a room failed to load, see the log', $account->getLastError());
	}

	public static function dataFailedImport(): array {
		return [
			'last retry follows' => [RoomSyncService::HISTORY_RETRIES, 1500],
			'stops after the last retry' => [RoomSyncService::HISTORY_RETRIES + 1, null],
		];
	}

	#[DataProvider('dataFailedImport')]
	public function testFailedImportStopsAfterTheLastRetry(int $attempts, ?int $expected): void {
		$this->importingRoom();
		$this->accountMapper->method('getById')->willReturn($this->account('first'));
		$this->roomSyncService->method('loadRoomHistory')->willReturnCallback(static function (Account $account, Client $client, MatrixRoom $matrixRoom) use ($attempts): array {
			$matrixRoom->setHistoryAttempts($attempts);
			$matrixRoom->setHistoryRetryAt(1500);
			return ['messages' => 0, 'loaded' => false, 'failed' => true, 'unavailable' => true];
		});

		self::assertSame($expected, $this->service->importRoomHistory('100', 30));
	}

	public function testStoppedImportsAreRestarted(): void {
		$matrixRoom = $this->importingRoom(MatrixRoom::HISTORY_SEEK, 1500);
		$matrixRoom->setHistoryAttempts(RoomSyncService::HISTORY_RETRIES + 1);
		$this->roomMapper->method('getLoadingHistory')->with('7', RoomSyncService::IMPORT_STATES, PHP_INT_MAX)->willReturn([$matrixRoom]);
		$this->roomMapper->expects(self::once())->method('update')->with($matrixRoom);
		$this->jobList->expects(self::once())->method('scheduleAfter')->with(MatrixRoomHistoryImport::class, 1000, ['matrixRoom' => '100']);

		self::assertSame(1, $this->service->restartHistoryImports($this->account('first')));
		self::assertSame(0, $matrixRoom->getHistoryAttempts());
		self::assertSame(0, $matrixRoom->getHistoryRetryAt());
	}

	public function testWaitingRoomHistoryIsNotImportedEarly(): void {
		$this->importingRoom(MatrixRoom::HISTORY_SEEK, 2000);
		$this->accountMapper->method('getById')->willReturn($this->account('first'));
		$this->roomSyncService->expects(self::never())->method('loadRoomHistory');

		self::assertSame(2000, $this->service->importRoomHistory('100', 30));
	}

	public function testImportedRoomFinishesTheGapWhileNoSyncRuns(): void {
		$matrixRoom = $this->importingRoom();
		$account = $this->account('first');
		$this->accountMapper->method('getById')->willReturn($account);
		$this->importTurn($matrixRoom, MatrixRoom::HISTORY_GAP);
		$this->roomSyncService->method('hasHistoryToLoad')->with($account, RoomSyncService::GAP_STATES)->willReturn(true);
		$this->accountMapper->expects(self::once())
			->method('acquireLock')
			->with($account, 1000, 1000 + RoomSyncService::GAP_LOAD_SECONDS + SyncService::LOCK_SECONDS)
			->willReturnArgument(0);
		$this->accountMapper->expects(self::once())->method('releaseLock')->with($account);

		self::assertNull($this->service->importRoomHistory('100', 30), 'The job ends, the sync owns the gap');
		self::assertSame([RoomSyncService::GAP_STATES], $this->historyStates);
	}

	public function testImportedRoomLeavesTheGapToTheRunningSync(): void {
		$matrixRoom = $this->importingRoom();
		$this->accountMapper->method('getById')->willReturn($this->account('first'));
		$this->importTurn($matrixRoom, MatrixRoom::HISTORY_GAP);
		$this->roomSyncService->method('hasHistoryToLoad')->willReturn(true);
		$this->accountMapper->method('acquireLock')->willReturn(null);
		$this->accountMapper->expects(self::never())->method('releaseLock');

		self::assertNull($this->service->importRoomHistory('100', 30));
		self::assertSame([], $this->historyStates);
	}

	public static function dataRoomWithoutImport(): array {
		return [
			'complete' => [MatrixRoom::HISTORY_COMPLETE],
			'gap' => [MatrixRoom::HISTORY_GAP],
			'pending' => [MatrixRoom::HISTORY_PENDING],
		];
	}

	#[DataProvider('dataRoomWithoutImport')]
	public function testRoomWithoutImportEndsTheJob(int $state): void {
		$this->importingRoom($state);
		$this->accountMapper->method('getById')->willReturn($this->account('first'));
		$this->roomSyncService->expects(self::never())->method('loadRoomHistory');

		self::assertNull($this->service->importRoomHistory('100', 30));
	}

	public function testRemovedRoomEndsTheJob(): void {
		$this->roomMapper->method('getById')->willThrowException(new DoesNotExistException(''));
		$this->roomSyncService->expects(self::never())->method('loadRoomHistory');

		self::assertNull($this->service->importRoomHistory('100', 30));
	}

	public function testInactiveAccountImportsLater(): void {
		$this->importingRoom();
		$this->accountMapper->method('getById')->willReturn($this->account('first', Account::STATUS_TOKEN_INVALID));
		$this->roomSyncService->expects(self::never())->method('loadRoomHistory');

		self::assertSame(1000 + SyncService::INACTIVE_DELAY, $this->service->importRoomHistory('100', 30));
	}

	public function testOneRoomOfAnAccountAtATime(): void {
		$this->importingRoom();
		$this->accountMapper->method('getById')->willReturn($this->account('first'));
		$this->exclusiveLock = $this->createMock(ExclusiveLock::class);
		$this->exclusiveLock->method('run')->with('history/7')->willThrowException(new LockedException('talk/matrix/history/7'));
		$this->roomSyncService->expects(self::never())->method('loadRoomHistory');

		self::assertSame(1000 + SyncService::SYNC_INTERVAL, $this->createService()->importRoomHistory('100', 30));
	}

	public function testRejectedTokenDuringRoomHistoryImport(): void {
		$this->importingRoom();
		$account = $this->account('first');
		$this->accountMapper->method('getById')->willReturn($account);
		$this->roomSyncService->method('loadRoomHistory')->willThrowException(new UnknownTokenException('Token expired', 401, 'M_UNKNOWN_TOKEN'));
		$this->accountService->expects(self::once())->method('markTokenInvalid')->with($account, 'Token expired');

		self::assertSame(1000 + SyncService::INACTIVE_DELAY, $this->service->importRoomHistory('100', 30));
	}

	public function testHeldRoomsAreReleasedUnderTheSyncLock(): void {
		$account = $this->account('first');
		$this->accountMapper->method('getById')->with('7')->willReturn($account);
		$this->accountMapper->expects(self::once())->method('acquireLock')->with($account, 1000, 1000 + 25 + SyncService::LOCK_SECONDS)->willReturnArgument(0);
		$this->accountMapper->expects(self::once())->method('releaseLock')->with($account);
		$this->accountMapper->expects(self::never())->method('update');
		$this->roomSyncService->expects(self::once())
			->method('releaseHeldRooms')
			->with($account, $this->client, 1025)
			->willReturn(['rooms' => 3, 'messages' => 9, 'failed' => 0, 'next' => 1000]);

		self::assertSame(1000, $this->service->releaseHeldRooms('7', 25));
	}

	public function testFailedReleaseIsShown(): void {
		$account = $this->account('first');
		$this->accountMapper->method('getById')->willReturn($account);
		$this->accountMapper->method('acquireLock')->willReturnArgument(0);
		$this->roomSyncService->method('releaseHeldRooms')->willReturn(['rooms' => 1, 'messages' => 0, 'failed' => 2, 'next' => null]);
		$this->accountMapper->expects(self::once())->method('update')->with($account);

		self::assertNull($this->service->releaseHeldRooms('7', 25));
		self::assertSame('2 rooms failed to sync again, see the log', $account->getLastError());
	}

	public function testReleaseWaitsForTheSyncLock(): void {
		$this->accountMapper->method('getById')->willReturn($this->account('first'));
		$this->accountMapper->method('acquireLock')->willReturn(null);
		$this->roomSyncService->expects(self::never())->method('releaseHeldRooms');

		self::assertSame(1000 + SyncService::SYNC_INTERVAL, $this->service->releaseHeldRooms('7', 25));
	}

	public function testReleaseOfRemovedAccountEndsTheJob(): void {
		$this->accountMapper->method('getById')->willThrowException(new DoesNotExistException(''));

		self::assertNull($this->service->releaseHeldRooms('7', 25));
	}

	public function testReleaseOfInactiveAccountWaitsForTheLogin(): void {
		$this->accountMapper->method('getById')->willReturn($this->account('first', Account::STATUS_TOKEN_INVALID));
		$this->accountMapper->expects(self::never())->method('acquireLock');

		self::assertSame(1000 + SyncService::INACTIVE_DELAY, $this->service->releaseHeldRooms('7', 25));
	}

	public function testRejectedTokenDuringRelease(): void {
		$account = $this->account('first');
		$this->accountMapper->method('getById')->willReturn($account);
		$this->accountMapper->method('acquireLock')->willReturnArgument(0);
		$this->roomSyncService->method('releaseHeldRooms')->willThrowException(new UnknownTokenException('Token expired', 401, 'M_UNKNOWN_TOKEN'));
		$this->accountService->expects(self::once())->method('markTokenInvalid')->with($account, 'Token expired');

		self::assertSame(1000 + SyncService::INACTIVE_DELAY, $this->service->releaseHeldRooms('7', 25));
	}
}
