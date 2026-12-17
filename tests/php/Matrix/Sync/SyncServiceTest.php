<?php

declare(strict_types=1);
/**
 * SPDX-FileCopyrightText: 2026 Nextcloud GmbH and Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\Talk\Tests\php\Matrix\Sync;

use OCA\Talk\Matrix\Client\Client;
use OCA\Talk\Matrix\Client\Exception\TransportException;
use OCA\Talk\Matrix\Client\Exception\UnknownTokenException;
use OCA\Talk\Matrix\Client\Model\SyncBatch;
use OCA\Talk\Matrix\Model\Account;
use OCA\Talk\Matrix\Model\AccountMapper;
use OCA\Talk\Matrix\Service\AccountService;
use OCA\Talk\Matrix\Sync\RoomSyncService;
use OCA\Talk\Matrix\Sync\SyncService;
use OCP\AppFramework\Utility\ITimeFactory;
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
		$timeFactory = $this->createMock(ITimeFactory::class);
		$timeFactory->method('getTime')->willReturn(1000);

		$this->service = new SyncService(
			$this->accountMapper,
			$this->accountService,
			$this->roomSyncService,
			$timeFactory,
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

		$this->service->syncAccount($account, 10);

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
			->with($account, $this->client, 1010)
			->willReturnCallback(static function (Account $account): array {
				$account->setFailedRoomsArray([]);
				return ['rooms' => 1, 'messages' => 3, 'failed' => 0];
			});
		$this->accountMapper->expects(self::exactly(2))->method('update')->with($account);

		self::assertSame(['batches' => 1, 'rooms' => 1, 'messages' => 3, 'failed' => 0], $this->service->syncAccount($account, 10));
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

		$this->service->syncAccount($account, 10);

		self::assertSame('1 rooms failed to sync again, see the log', $account->getLastError());
	}

	public function testHeldRoomsAreReleasedBeforeTheRetries(): void {
		$account = $this->account('first');
		$this->accountMapper->method('acquireLock')->willReturnArgument(0);
		$this->client->method('sync')->willReturn(self::batch('second', true));
		$this->roomSyncService->method('process')->willReturn(['rooms' => 0, 'messages' => 0, 'failed' => 0]);
		$this->roomSyncService->expects(self::once())
			->method('releaseHeldRooms')
			->with($account, $this->client)
			->willReturnCallback(static fn (Account $account) => $account->setFailedRoomsArray(['!room:example.org' => ['attempts' => 0, 'retryAt' => 0]]));
		$this->roomSyncService->expects(self::once())->method('retryFailedRooms')->willReturn(['rooms' => 1, 'messages' => 0, 'failed' => 0]);

		$this->service->syncAccount($account, 10);
	}

	public function testNoRetryWithoutFailedRooms(): void {
		$account = $this->account('first');
		$this->accountMapper->method('acquireLock')->willReturnArgument(0);
		$this->client->method('sync')->willReturn(self::batch('second', true));
		$this->roomSyncService->method('process')->willReturn(['rooms' => 0, 'messages' => 0, 'failed' => 0]);
		$this->roomSyncService->expects(self::never())->method('retryFailedRooms');

		$this->service->syncAccount($account, 10);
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

		$this->service->syncAccount($stale, 10);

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

		$this->service->syncAccount($account, 10);
	}

	public function testUnreachableHomeserver(): void {
		$account = $this->account('first');
		$this->accountMapper->method('acquireLock')->willReturnArgument(0);
		$this->client->method('sync')->willThrowException(new TransportException('Homeserver unreachable'));
		$this->accountService->expects(self::never())->method('markTokenInvalid');
		$this->accountMapper->expects(self::once())->method('releaseLock')->with($account);

		$this->service->syncAccount($account, 10);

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

		self::assertSame(['batches' => 0, 'rooms' => 0, 'messages' => 0, 'failed' => 1], $this->service->syncAccount($account, 10));
		self::assertSame('Database error', $account->getLastError(), 'The error of the regular sync is kept');
	}

	public function testGapsAreLoadedWithTheTimeThatIsLeft(): void {
		$account = $this->account('first');
		$this->accountMapper->method('acquireLock')->willReturnArgument(0);
		$this->client->method('sync')->willReturn(self::batch('second', true));
		$this->roomSyncService->method('process')->willReturn(['rooms' => 1, 'messages' => 1, 'failed' => 0]);
		$this->historyStats = ['rooms' => 2, 'messages' => 200, 'failed' => 0];

		self::assertSame(['batches' => 1, 'rooms' => 3, 'messages' => 201, 'failed' => 0], $this->service->syncAccount($account, 10));
		self::assertSame([1010], $this->historyDeadlines);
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

		self::assertSame(['batches' => 1, 'rooms' => 2, 'messages' => 2, 'failed' => 0], $this->service->syncAccount($account, 10, 10));
		// Before the long poll, so an open conversation is unlocked right away
		self::assertSame([RoomSyncService::GAP_STATES, ['sync'], RoomSyncService::GAP_STATES], $this->historyStates);
		self::assertSame([1000 + RoomSyncService::GAP_LOAD_SECONDS, 1010], $this->historyDeadlines);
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

		$this->service->syncAccount($this->account('first'), 10);

		self::assertSame([], $this->historyDeadlines, 'The homeserver is likely unavailable for the history as well');
	}

	public function testNoRetryWithRejectedToken(): void {
		$account = $this->account('first');
		$account->setFailedRoomsArray(['!room:example.org' => ['attempts' => 0, 'retryAt' => 900]]);
		$this->accountMapper->method('acquireLock')->willReturnArgument(0);
		$this->client->method('sync')->willThrowException(new UnknownTokenException('Token expired', 401, 'M_UNKNOWN_TOKEN'));
		$this->roomSyncService->expects(self::never())->method('retryFailedRooms');
		$this->accountService->expects(self::once())->method('markTokenInvalid');

		$this->service->syncAccount($account, 10);
	}

	public function testAccountsImportingHistory(): void {
		$account = $this->account('first');
		$this->accountMapper->expects(self::once())
			->method('getLoadingHistory')
			->with(RoomSyncService::IMPORT_STATES, 1000, 50)
			->willReturn([$account]);

		self::assertSame([$account], $this->service->getAccountsImportingHistory(50));
	}

	public function testHistoryIsImportedWithoutTheSyncLock(): void {
		$this->accountMapper->expects(self::never())->method('acquireLock');
		$this->historyStats = ['rooms' => 2, 'messages' => 200, 'failed' => 0];

		self::assertSame(['rooms' => 2, 'messages' => 200, 'failed' => 0], $this->service->importHistory($this->account('first'), 10));
		self::assertSame([1010], $this->historyDeadlines);
		self::assertSame([RoomSyncService::IMPORT_STATES], $this->historyStates);
	}

	public function testHandedOverHistoryIsFinishedWhileNoSyncRuns(): void {
		$account = $this->account('first');
		$this->roomSyncService->method('hasHistoryToLoad')->with($account, RoomSyncService::GAP_STATES)->willReturn(true);
		$this->accountMapper->expects(self::once())
			->method('acquireLock')
			->with($account, 1000, 1000 + RoomSyncService::GAP_LOAD_SECONDS + SyncService::LOCK_SECONDS)
			->willReturnArgument(0);
		$this->accountMapper->expects(self::once())->method('releaseLock')->with($account);
		$this->historyStats = ['rooms' => 1, 'messages' => 2, 'failed' => 0];

		self::assertSame(['rooms' => 2, 'messages' => 4, 'failed' => 0], $this->service->importHistory($account, 10));
		self::assertSame([RoomSyncService::IMPORT_STATES, RoomSyncService::GAP_STATES], $this->historyStates);
		self::assertSame([1010, 1000 + RoomSyncService::GAP_LOAD_SECONDS], $this->historyDeadlines);
	}

	public function testHandedOverHistoryIsLeftToTheRunningSync(): void {
		$this->roomSyncService->method('hasHistoryToLoad')->willReturn(true);
		$this->accountMapper->method('acquireLock')->willReturn(null);
		$this->accountMapper->expects(self::never())->method('releaseLock');

		$this->service->importHistory($this->account('first'), 10);

		self::assertSame([RoomSyncService::IMPORT_STATES], $this->historyStates);
	}

	public function testFailedHistoryImportIsReported(): void {
		$account = $this->account('first');
		$this->historyStats = ['rooms' => 0, 'messages' => 0, 'failed' => 1];

		$this->service->importHistory($account, 10);

		self::assertSame('1 rooms failed to load their history, see the log', $account->getLastError());
	}

	public function testInactiveAccountImportsNoHistory(): void {
		self::assertNull($this->service->importHistory($this->account('first', Account::STATUS_TOKEN_INVALID), 10));
		self::assertSame([], $this->historyDeadlines);
	}

	public function testRejectedTokenDuringHistoryImport(): void {
		$account = $this->account('first');
		$roomSyncService = $this->createMock(RoomSyncService::class);
		$roomSyncService->method('loadHistory')->willThrowException(new UnknownTokenException('Token expired', 401, 'M_UNKNOWN_TOKEN'));
		$timeFactory = $this->createMock(ITimeFactory::class);
		$service = new SyncService($this->accountMapper, $this->accountService, $roomSyncService, $timeFactory, $this->createMock(LoggerInterface::class));
		$this->accountService->expects(self::once())->method('markTokenInvalid')->with($account, 'Token expired');

		self::assertNull($service->importHistory($account, 10));
	}
}
