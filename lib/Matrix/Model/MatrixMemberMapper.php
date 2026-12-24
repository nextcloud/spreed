<?php

declare(strict_types=1);
/**
 * SPDX-FileCopyrightText: 2026 Nextcloud GmbH and Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\Talk\Matrix\Model;

use OCP\AppFramework\Db\QBMapper;
use OCP\DB\Exception;
use OCP\IDBConnection;

/**
 * @template-extends QBMapper<MatrixMember>
 */
class MatrixMemberMapper extends QBMapper {
	public function __construct(IDBConnection $db) {
		parent::__construct($db, 'talk_matrix_members', MatrixMember::class);
	}

	/** @return array<string, MatrixMember> indexed by Matrix user id */
	public function getForRoom(string $matrixRoomId): array {
		$qb = $this->db->getQueryBuilder();
		$qb->select('*')
			->from($this->getTableName())
			->where($qb->expr()->eq('matrix_room_id', $qb->createNamedParameter($matrixRoomId)));

		$members = [];
		foreach ($this->findEntities($qb) as $member) {
			$members[$member->getMxid()] = $member;
		}
		return $members;
	}

	/** @return list<MatrixMember> */
	public function getForAccount(string $accountId): array {
		$qb = $this->db->getQueryBuilder();
		$qb->select('*')
			->from($this->getTableName())
			->where($qb->expr()->eq('account_id', $qb->createNamedParameter($accountId)));
		return $this->findEntities($qb);
	}

	public function getDisplayName(string $matrixRoomId, string $mxid): ?string {
		$qb = $this->db->getQueryBuilder();
		$qb->select('display_name')
			->from($this->getTableName())
			->where($qb->expr()->eq('matrix_room_id', $qb->createNamedParameter($matrixRoomId)))
			->andWhere($qb->expr()->eq('mxid', $qb->createNamedParameter($mxid)));
		$result = $qb->executeQuery();
		$name = mb_trim((string)$result->fetchOne());
		$result->closeCursor();
		return $name !== '' ? $name : null;
	}

	/**
	 * @return bool Whether the member was new
	 * @throws Exception
	 */
	public function insertIfNew(MatrixMember $member): bool {
		try {
			$this->insert($member);
			return true;
		} catch (Exception $e) {
			if ($e->getReason() === Exception::REASON_UNIQUE_CONSTRAINT_VIOLATION) {
				return false;
			}
			throw $e;
		}
	}

	public function setMembership(string $matrixRoomId, string $mxid, string $membership): void {
		$qb = $this->db->getQueryBuilder();
		$qb->update($this->getTableName())
			->set('membership', $qb->createNamedParameter($membership))
			->where($qb->expr()->eq('matrix_room_id', $qb->createNamedParameter($matrixRoomId)))
			->andWhere($qb->expr()->eq('mxid', $qb->createNamedParameter($mxid)));
		$qb->executeStatement();
	}

	public function deleteForRoom(string $matrixRoomId): void {
		$qb = $this->db->getQueryBuilder();
		$qb->delete($this->getTableName())
			->where($qb->expr()->eq('matrix_room_id', $qb->createNamedParameter($matrixRoomId)));
		$qb->executeStatement();
	}
}
