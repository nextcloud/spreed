<?php

declare(strict_types=1);
/**
 * SPDX-FileCopyrightText: 2026 Nextcloud GmbH and Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\Talk\Matrix\Model;

use OCP\AppFramework\Db\DoesNotExistException;
use OCP\AppFramework\Db\QBMapper;
use OCP\IDBConnection;

/**
 * @template-extends QBMapper<InboundGroupSession>
 */
class InboundGroupSessionMapper extends QBMapper {
	public function __construct(IDBConnection $db) {
		parent::__construct($db, 'talk_matrix_megolm_in', InboundGroupSession::class);
	}

	/**
	 * Session from the device with the identity key, as the signing key it claims. Copies of a
	 * session claiming other signing keys are kept apart, whoever can write to the key backup
	 * can claim any keys.
	 */
	public function find(string $accountId, string $roomId, string $senderKey, string $sessionId, string $claimedEd25519): ?InboundGroupSession {
		$qb = $this->db->getQueryBuilder();
		$qb->select('*')
			->from($this->getTableName())
			->where($qb->expr()->eq('account_id', $qb->createNamedParameter($accountId)))
			->andWhere($qb->expr()->eq('room_id', $qb->createNamedParameter($roomId)))
			->andWhere($qb->expr()->eq('sender_key', $qb->createNamedParameter($senderKey)))
			->andWhere($qb->expr()->eq('session_id', $qb->createNamedParameter($sessionId)))
			->andWhere($qb->expr()->eq('claimed_ed25519', $qb->createNamedParameter($claimedEd25519)));
		try {
			return $this->findEntity($qb);
		} catch (DoesNotExistException) {
			return null;
		}
	}

	/**
	 * Sessions with the id from all devices that claim it, authenticated ones first
	 *
	 * @return list<InboundGroupSession>
	 */
	public function findBySessionId(string $accountId, string $roomId, string $sessionId): array {
		$qb = $this->db->getQueryBuilder();
		$qb->select('*')
			->from($this->getTableName())
			->where($qb->expr()->eq('account_id', $qb->createNamedParameter($accountId)))
			->andWhere($qb->expr()->eq('room_id', $qb->createNamedParameter($roomId)))
			->andWhere($qb->expr()->eq('session_id', $qb->createNamedParameter($sessionId)))
			->orderBy('authenticated', \SortDirection::Descending)
			->addOrderBy('id', \SortDirection::Ascending);
		return $this->findEntities($qb);
	}

	public function deleteForAccount(string $accountId): void {
		$qb = $this->db->getQueryBuilder();
		$qb->delete($this->getTableName())
			->where($qb->expr()->eq('account_id', $qb->createNamedParameter($accountId)));
		$qb->executeStatement();
	}
}
