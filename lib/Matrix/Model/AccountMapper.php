<?php

declare(strict_types=1);
/**
 * SPDX-FileCopyrightText: 2026 Nextcloud GmbH and Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\Talk\Matrix\Model;

use OCP\AppFramework\Db\DoesNotExistException;
use OCP\AppFramework\Db\QBMapper;
use OCP\DB\QueryBuilder\IQueryBuilder;
use OCP\IDBConnection;

/**
 * @template-extends QBMapper<Account>
 */
class AccountMapper extends QBMapper {
	public function __construct(IDBConnection $db) {
		parent::__construct($db, 'talk_matrix_accounts', Account::class);
	}

	/**
	 * The verification is read and written on its own, so it is not
	 * overwritten by a sync that holds an older state of the account
	 */
	public function getVerification(string $id): ?string {
		$qb = $this->db->getQueryBuilder();
		$qb->select('verification')
			->from($this->getTableName())
			->where($qb->expr()->eq('id', $qb->createNamedParameter($id)));
		$result = $qb->executeQuery();
		$verification = $result->fetchOne();
		$result->closeCursor();
		return is_string($verification) ? $verification : null;
	}

	public function setVerification(string $id, ?string $verification): void {
		$qb = $this->db->getQueryBuilder();
		$qb->update($this->getTableName())
			->set('verification', $qb->createNamedParameter($verification))
			->where($qb->expr()->eq('id', $qb->createNamedParameter($id)));
		$qb->executeStatement();
	}

	/**
	 * @throws DoesNotExistException
	 */
	public function getById(string $id): Account {
		$qb = $this->db->getQueryBuilder();
		$qb->select('*')
			->from($this->getTableName())
			->where($qb->expr()->eq('id', $qb->createNamedParameter($id)));
		return $this->findEntity($qb);
	}

	/**
	 * @throws DoesNotExistException
	 */
	public function getByUserId(string $userId): Account {
		$qb = $this->db->getQueryBuilder();
		$qb->select('*')
			->from($this->getTableName())
			->where($qb->expr()->eq('user_id', $qb->createNamedParameter($userId)));
		return $this->findEntity($qb);
	}

	/**
	 * @throws DoesNotExistException
	 */
	public function getByMxid(string $mxid): Account {
		$qb = $this->db->getQueryBuilder();
		$qb->select('*')
			->from($this->getTableName())
			->where($qb->expr()->eq('mxid', $qb->createNamedParameter($mxid)));
		return $this->findEntity($qb);
	}

	/**
	 * @param string $offset Only return accounts of users after this user id
	 * @param string $homeserverId Only return accounts on this homeserver, empty for all
	 * @return list<Account>
	 */
	public function getAll(string $offset, int $limit, string $homeserverId): array {
		$qb = $this->db->getQueryBuilder();
		$qb->select('*')
			->from($this->getTableName())
			->orderBy('user_id', 'ASC')
			->setMaxResults($limit);
		if ($offset !== '') {
			$qb->andWhere($qb->expr()->gt('user_id', $qb->createNamedParameter($offset)));
		}
		if ($homeserverId !== '') {
			$qb->andWhere($qb->expr()->eq('homeserver_id', $qb->createNamedParameter($homeserverId)));
		}
		return $this->findEntities($qb);
	}

	/**
	 * @param list<string> $mxids
	 * @return array<string, Account> indexed by Matrix user id
	 */
	public function getByMxids(array $mxids): array {
		$accounts = [];
		foreach (array_chunk($mxids, IQueryBuilder::MAX_IN_PARAMETERS) as $chunk) {
			$qb = $this->db->getQueryBuilder();
			$qb->select('*')
				->from($this->getTableName())
				->where($qb->expr()->in('mxid', $qb->createNamedParameter($chunk, IQueryBuilder::PARAM_STR_ARRAY)));
			foreach ($this->findEntities($qb) as $account) {
				$accounts[$account->getMxid()] = $account;
			}
		}
		return $accounts;
	}

	/** @return list<Account> */
	public function getByHomeserver(string $homeserverId, int $limit): array {
		$qb = $this->db->getQueryBuilder();
		$qb->select('*')
			->from($this->getTableName())
			->where($qb->expr()->eq('homeserver_id', $qb->createNamedParameter($homeserverId)))
			->setMaxResults($limit);
		return $this->findEntities($qb);
	}

	public function hasAccountsOnHomeserver(string $homeserverId): bool {
		$qb = $this->db->getQueryBuilder();
		$qb->select('id')
			->from($this->getTableName())
			->where($qb->expr()->eq('homeserver_id', $qb->createNamedParameter($homeserverId)))
			->setMaxResults(1);
		$result = $qb->executeQuery();
		$found = $result->fetchOne() !== false;
		$result->closeCursor();
		return $found;
	}

	/**
	 * Active accounts that did not sync since the given time, longest waiting first
	 *
	 * @return list<Account>
	 */
	public function getDueForSync(int $syncedBefore, int $limit): array {
		$qb = $this->db->getQueryBuilder();
		$qb->select('*')
			->from($this->getTableName())
			->where($qb->expr()->eq('status', $qb->createNamedParameter(Account::STATUS_ACTIVE, IQueryBuilder::PARAM_INT)))
			->andWhere($qb->expr()->lt('last_sync', $qb->createNamedParameter($syncedBefore, IQueryBuilder::PARAM_INT)))
			->orderBy('last_sync', 'ASC')
			->setMaxResults($limit);
		return $this->findEntities($qb);
	}

	/**
	 * Active accounts with rooms that are due to load the next events of their history
	 *
	 * @param list<int> $states History states of the rooms
	 * @return list<Account>
	 */
	public function getLoadingHistory(array $states, int $now, int $limit): array {
		$qb = $this->db->getQueryBuilder();
		$rooms = $this->db->getQueryBuilder();
		$rooms->select('account_id')
			->from('talk_matrix_rooms')
			->where($rooms->expr()->in('history_state', $qb->createNamedParameter($states, IQueryBuilder::PARAM_INT_ARRAY)))
			->andWhere($rooms->expr()->lte('history_retry_at', $qb->createNamedParameter($now, IQueryBuilder::PARAM_INT)));
		$qb->select('*')
			->from($this->getTableName())
			->where($qb->expr()->eq('status', $qb->createNamedParameter(Account::STATUS_ACTIVE, IQueryBuilder::PARAM_INT)))
			->andWhere($qb->expr()->in('id', $qb->createFunction($rooms->getSQL())))
			->orderBy('id', 'ASC')
			->setMaxResults($limit);
		return $this->findEntities($qb);
	}

	/**
	 * Take the sync lock of the account unless another process holds an unexpired one
	 *
	 * @return ?Account The account as stored once the lock is held, as the previous holder may have changed it, null when another process holds the lock
	 * @throws DoesNotExistException
	 */
	public function acquireLock(Account $account, int $now, int $until): ?Account {
		$qb = $this->db->getQueryBuilder();
		$qb->update($this->getTableName())
			->set('lock_until', $qb->createNamedParameter($until, IQueryBuilder::PARAM_INT))
			->where($qb->expr()->eq('id', $qb->createNamedParameter((string)$account->getId())))
			->andWhere($qb->expr()->lt('lock_until', $qb->createNamedParameter($now, IQueryBuilder::PARAM_INT)));
		if ($qb->executeStatement() !== 1) {
			return null;
		}

		$qb = $this->db->getQueryBuilder();
		$qb->select('*')
			->from($this->getTableName())
			->where($qb->expr()->eq('id', $qb->createNamedParameter((string)$account->getId())));
		return $this->findEntity($qb);
	}

	public function releaseLock(Account $account): void {
		$qb = $this->db->getQueryBuilder();
		$qb->update($this->getTableName())
			->set('lock_until', $qb->createNamedParameter(0, IQueryBuilder::PARAM_INT))
			->where($qb->expr()->eq('id', $qb->createNamedParameter((string)$account->getId())));
		$qb->executeStatement();
	}
}
