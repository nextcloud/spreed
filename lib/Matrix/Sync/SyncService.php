<?php

declare(strict_types=1);
/**
 * SPDX-FileCopyrightText: 2026 Nextcloud GmbH and Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\Talk\Matrix\Sync;

use OCA\Talk\Matrix\BackgroundJob\MatrixReleaseHeldRooms;
use OCA\Talk\Matrix\BackgroundJob\MatrixRoomHistoryImport;
use OCA\Talk\Matrix\Client\Client;
use OCA\Talk\Matrix\Client\Exception\MatrixException;
use OCA\Talk\Matrix\Client\Exception\UnknownTokenException;
use OCA\Talk\Matrix\Model\Account;
use OCA\Talk\Matrix\Model\AccountMapper;
use OCA\Talk\Matrix\Model\MatrixRoomMapper;
use OCA\Talk\Matrix\Service\AccountService;
use OCA\Talk\Matrix\Service\ExclusiveLock;
use OCP\AppFramework\Db\DoesNotExistException;
use OCP\AppFramework\Utility\ITimeFactory;
use OCP\BackgroundJob\IJobList;
use OCP\Lock\LockedException;
use Psr\Log\LoggerInterface;

/**
 * Runs /sync for one account under a per-account lock and applies the
 * batches to the mirrored conversations
 */
class SyncService {
	/** Seconds between two syncs of an account */
	public const SYNC_INTERVAL = 30;
	/** Seconds a sync lock outlives the sync budget, in case the process dies */
	public const LOCK_SECONDS = 60;
	/** Seconds until the history import checks again while the account is not active */
	public const INACTIVE_DELAY = 3600;

	/**
	 * Members are lazy-loaded, an initial sync only brings the latest
	 * messages of each room, of the ephemeral events only read receipts
	 * and of the account data only the push rules
	 */
	public const FILTER = [
		'presence' => ['types' => []],
		'account_data' => ['types' => ['m.push_rules']],
		'room' => [
			'state' => ['lazy_load_members' => true],
			'timeline' => ['limit' => 10, 'lazy_load_members' => true],
			'ephemeral' => ['types' => ['m.receipt']],
			'account_data' => ['types' => []],
		],
	];

	public function __construct(
		private readonly AccountMapper $accountMapper,
		private readonly AccountService $accountService,
		private readonly RoomSyncService $roomSyncService,
		private readonly MatrixRoomMapper $roomMapper,
		private readonly ExclusiveLock $exclusiveLock,
		private readonly IJobList $jobList,
		private readonly ITimeFactory $timeFactory,
		private readonly LoggerInterface $logger,
	) {
	}

	/** @return list<Account> */
	public function getDueAccounts(int $limit): array {
		return $this->accountMapper->getDueForSync($this->timeFactory->getTime() - self::SYNC_INTERVAL, $limit);
	}

	/**
	 * Wait for news from the homeserver of the user, so Matrix conversations
	 * are live while the user has one open. The initial sync is left to the
	 * background job.
	 *
	 * @param int $timeout Seconds to wait at most
	 */
	public function foregroundSync(string $userId, int $timeout): void {
		$account = $this->accountService->getForUser($userId);
		if ($account !== null && $account->getNextBatch() !== null) {
			$this->syncAccount($account, $timeout, $timeout);
		}
	}

	/**
	 * Sync the account unless it was removed meanwhile
	 *
	 * @param int $budget Seconds to spend at most, a running request is not interrupted
	 */
	public function syncAccountById(string $accountId, int $budget): void {
		try {
			$account = $this->accountMapper->getById($accountId);
		} catch (DoesNotExistException) {
			return;
		}
		$this->syncAccount($account, $budget);
	}

	/**
	 * Sync until the budget is used up or the homeserver has nothing new
	 *
	 * @param int $budget Seconds to spend at most, a running request is not interrupted
	 * @param int $longPoll Seconds the homeserver may wait for new events in the first incremental sync
	 * @return array{batches: int, rooms: int, messages: int, failed: int}|null null when the account is not active or another process syncs it
	 */
	public function syncAccount(Account $account, int $budget, int $longPoll = 0): ?array {
		if ($account->getStatus() !== Account::STATUS_ACTIVE) {
			return null;
		}
		$start = $this->timeFactory->getTime();
		$account = $this->accountMapper->acquireLock($account, $start, $start + $budget + self::LOCK_SECONDS);
		if ($account === null) {
			return null;
		}

		$stats = ['batches' => 0, 'rooms' => 0, 'messages' => 0, 'failed' => 0];
		try {
			$client = $this->accountService->getClient($account, 60);
			$error = null;
			try {
				if ($account->getFilterId() === null) {
					$account->setFilterId($client->createFilter($account->getMxid(), self::FILTER));
					$this->accountMapper->update($account);
				}

				if ($this->roomSyncService->hasHistoryToLoad($account, RoomSyncService::GAP_STATES)) {
					$result = $this->roomSyncService->loadHistory($account, $client, min($start + RoomSyncService::GAP_LOAD_SECONDS, $start + $budget), RoomSyncService::GAP_STATES);
					$stats['rooms'] += $result['rooms'];
					$stats['messages'] += $result['messages'];
					$stats['failed'] += $result['failed'];
				}

				do {
					$since = $account->getNextBatch() ?? '';
					$batch = $client->sync($since, (string)$account->getFilterId(), $since !== '' ? $longPoll * 1000 : 0);
					$longPoll = 0;
					$result = $this->roomSyncService->process($account, $client, $batch, $since === '');
					$stats['batches']++;
					$stats['rooms'] += $result['rooms'];
					$stats['messages'] += $result['messages'];
					$stats['failed'] += $result['failed'];

					// Failed rooms are synced again on their own, the other rooms move on
					$account->setNextBatch($batch->nextBatch);
					$account->setLastSync($this->timeFactory->getTime());
					$account->setLastError($result['failed'] > 0 ? $result['failed'] . ' rooms failed to sync, see the log' : null);
					$this->accountMapper->update($account);
				} while (!$batch->isEmpty() && $this->timeFactory->getTime() - $start < $budget);
			} catch (UnknownTokenException $e) {
				throw $e;
			} catch (MatrixException|DoesNotExistException $e) {
				$error = $e->getMessage();
			} catch (\Throwable $e) {
				$this->logger->error('Matrix sync failed for ' . $account->getMxid(), ['exception' => $e]);
				$error = $e->getMessage();
			}
			if ($error !== null) {
				// The failed rooms are still synced again, they don't depend on the regular sync
				$this->recordError($account, $error);
			}

			if ($this->roomSyncService->canReleaseHeldRooms($account, $client)) {
				// The sync budget is too small for many rooms, they are mirrored by their own job
				$this->jobList->add(MatrixReleaseHeldRooms::class, MatrixReleaseHeldRooms::argument((string)$account->getId()));
			}
			if ($account->getFailedRooms() !== null) {
				$result = $this->roomSyncService->retryFailedRooms($account, $client, $start + $budget);
				$stats['rooms'] += $result['rooms'];
				$stats['messages'] += $result['messages'];
				$stats['failed'] += $result['failed'];
				if ($result['failed'] > 0 && $error === null) {
					$account->setLastError($result['failed'] . ' rooms failed to sync again, see the log');
				}
				if ($result['rooms'] + $result['failed'] > 0) {
					$this->accountMapper->update($account);
				}
			}

			// Only with the time that is left, gaps are loaded over many runs. They stay with the
			// sync, as it skips the timeline of these rooms, the history import has its own job.
			if ($error === null && $this->timeFactory->getTime() < $start + $budget) {
				$result = $this->roomSyncService->loadHistory($account, $client, $start + $budget, RoomSyncService::GAP_STATES);
				$stats['rooms'] += $result['rooms'];
				$stats['messages'] += $result['messages'];
				$stats['failed'] += $result['failed'];
				if ($result['failed'] > 0) {
					$account->setLastError($result['failed'] . ' rooms failed to load their history, see the log');
					$this->accountMapper->update($account);
				}
			}
		} catch (UnknownTokenException $e) {
			$this->accountService->markTokenInvalid($account, $e->getMessage());
		} catch (MatrixException|DoesNotExistException $e) {
			$this->recordError($account, $e->getMessage());
		} catch (\Throwable $e) {
			$this->logger->error('Matrix sync failed for ' . $account->getMxid(), ['exception' => $e]);
			$this->recordError($account, $e->getMessage());
		} finally {
			$this->accountMapper->releaseLock($account);
		}
		return $stats;
	}

	/**
	 * Mirror the encrypted rooms that were held back until the device was
	 * verified, under the sync lock as both change the account
	 *
	 * @param int $budget Seconds to spend at most, a running request is not interrupted
	 * @return ?int Time to continue at, null when no room is left to release or the account is gone
	 */
	public function releaseHeldRooms(string $accountId, int $budget): ?int {
		try {
			$account = $this->accountMapper->getById($accountId);
		} catch (DoesNotExistException) {
			return null;
		}
		$now = $this->timeFactory->getTime();
		if ($account->getStatus() !== Account::STATUS_ACTIVE) {
			// Continues once the user logged in again
			return $now + self::INACTIVE_DELAY;
		}
		$account = $this->accountMapper->acquireLock($account, $now, $now + $budget + self::LOCK_SECONDS);
		if ($account === null) {
			return $now + self::SYNC_INTERVAL;
		}

		try {
			$client = $this->accountService->getClient($account, 60);
			$result = $this->roomSyncService->releaseHeldRooms($account, $client, $now + $budget);
			if ($result['failed'] > 0) {
				$account->setLastError($result['failed'] . ' rooms failed to sync again, see the log');
				$this->accountMapper->update($account);
			}
			return $result['next'];
		} catch (UnknownTokenException $e) {
			$this->accountService->markTokenInvalid($account, $e->getMessage());
			return $now + self::INACTIVE_DELAY;
		} catch (\Throwable $e) {
			$this->logger->error('Held back Matrix rooms could not be released for ' . $account->getMxid(), ['exception' => $e]);
			return $now + RoomSyncService::FAILED_ROOM_RETRY_DELAY;
		} finally {
			$this->accountMapper->releaseLock($account);
		}
	}

	/**
	 * Search the start of the history of a new conversation and import it for a
	 * while, outside of the sync lock, so the sync is not held up by it. Only one
	 * room of an account is imported at a time, the homeserver limits the requests
	 * of the account and the room keys are shared.
	 *
	 * @param string $matrixRoomEntityId Id of the MatrixRoom entity, the mirror of the Matrix room for one account
	 * @param int $budget Seconds to spend at most, a running request is not interrupted
	 * @return ?int Time to continue at, null when the history is imported, the import failed too often or the room is gone
	 */
	public function importRoomHistory(string $matrixRoomEntityId, int $budget): ?int {
		try {
			$matrixRoom = $this->roomMapper->getById($matrixRoomEntityId);
			$account = $this->accountMapper->getById($matrixRoom->getAccountId());
		} catch (DoesNotExistException) {
			return null;
		}
		if (!in_array($matrixRoom->getHistoryState(), RoomSyncService::IMPORT_STATES, true)) {
			// Gaps are loaded by the sync
			return null;
		}
		$now = $this->timeFactory->getTime();
		if ($account->getStatus() !== Account::STATUS_ACTIVE) {
			// Continues once the user logged in again
			return $now + self::INACTIVE_DELAY;
		}
		if ($matrixRoom->getHistoryRetryAt() > $now) {
			return $matrixRoom->getHistoryRetryAt();
		}

		try {
			return $this->exclusiveLock->run('history/' . $account->getId(), function () use ($account, $matrixRoom, $budget): ?int {
				$client = $this->accountService->getClient($account, 60);
				$result = $this->roomSyncService->loadRoomHistory($account, $client, $matrixRoom, $this->timeFactory->getTime() + $budget);
				if ($result['failed']) {
					$account->setLastError('The history of a room failed to load, see the log');
					$this->accountMapper->update($account);
				}
				if (in_array($matrixRoom->getHistoryState(), RoomSyncService::IMPORT_STATES, true)) {
					if ($result['failed'] && $matrixRoom->getHistoryAttempts() > RoomSyncService::HISTORY_RETRIES) {
						return null;
					}
					return max($this->timeFactory->getTime(), $matrixRoom->getHistoryRetryAt());
				}
				$this->loadGapsWhileNoSyncRuns($account, $client);
				return null;
			});
		} catch (LockedException) {
			// Another room of the account is imported right now
			return $now + self::SYNC_INTERVAL;
		} catch (UnknownTokenException $e) {
			$this->accountService->markTokenInvalid($account, $e->getMessage());
			return $now + self::INACTIVE_DELAY;
		} catch (\Throwable $e) {
			$this->logger->error('Matrix history import of room ' . $matrixRoom->getMatrixRoomId() . ' failed for ' . $account->getMxid(), ['exception' => $e]);
			return $now + RoomSyncService::FAILED_ROOM_RETRY_DELAY;
		}
	}

	/**
	 * Continue the unfinished history imports of the account now, also the ones
	 * that stopped after too many failures
	 *
	 * @return int Number of rooms
	 */
	public function restartHistoryImports(Account $account): int {
		$matrixRooms = $this->roomMapper->getLoadingHistory((string)$account->getId(), RoomSyncService::IMPORT_STATES, PHP_INT_MAX);
		foreach ($matrixRooms as $matrixRoom) {
			$matrixRoom->setHistoryAttempts(0);
			$matrixRoom->setHistoryRetryAt(0);
			$this->roomMapper->update($matrixRoom);
			$this->jobList->scheduleAfter(MatrixRoomHistoryImport::class, $this->timeFactory->getTime(), MatrixRoomHistoryImport::argument((string)$matrixRoom->getId()));
		}
		return count($matrixRooms);
	}

	/**
	 * Imports that reached the newest event left the rest to the sync as a gap. When no
	 * sync runs, it is loaded right away under the sync lock, so the conversation is
	 * unlocked without waiting for the next sync with time to spare. Otherwise the
	 * running sync loads it.
	 *
	 * @return array{rooms: int, messages: int, failed: int}
	 * @throws UnknownTokenException
	 * @throws DoesNotExistException when the account was removed meanwhile
	 */
	protected function loadGapsWhileNoSyncRuns(Account $account, Client $client): array {
		$none = ['rooms' => 0, 'messages' => 0, 'failed' => 0];
		if (!$this->roomSyncService->hasHistoryToLoad($account, RoomSyncService::GAP_STATES)) {
			return $none;
		}
		$now = $this->timeFactory->getTime();
		$locked = $this->accountMapper->acquireLock($account, $now, $now + RoomSyncService::GAP_LOAD_SECONDS + self::LOCK_SECONDS);
		if ($locked === null) {
			return $none;
		}
		try {
			return $this->roomSyncService->loadHistory($locked, $client, $now + RoomSyncService::GAP_LOAD_SECONDS, RoomSyncService::GAP_STATES);
		} finally {
			$this->accountMapper->releaseLock($locked);
		}
	}

	/**
	 * Forget the sync position and filter, so the next sync is an initial sync
	 */
	public function resetSyncPosition(Account $account): void {
		$account->setNextBatch(null);
		$account->setFilterId(null);
		$this->accountMapper->update($account);
	}

	protected function recordError(Account $account, string $message): void {
		$account->setLastError(mb_substr($message, 0, 1000));
		$account->setLastSync($this->timeFactory->getTime());
		$this->accountMapper->update($account);
	}
}
