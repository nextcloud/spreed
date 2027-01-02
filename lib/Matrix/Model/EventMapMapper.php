<?php

declare(strict_types=1);
/**
 * SPDX-FileCopyrightText: 2026 Nextcloud GmbH and Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\Talk\Matrix\Model;

use OCP\AppFramework\Db\DoesNotExistException;
use OCP\AppFramework\Db\QBMapper;
use OCP\DB\Exception;
use OCP\DB\QueryBuilder\IQueryBuilder;
use OCP\IDBConnection;

/**
 * @template-extends QBMapper<EventMap>
 */
class EventMapMapper extends QBMapper {
	public function __construct(IDBConnection $db) {
		parent::__construct($db, 'talk_matrix_events', EventMap::class);
	}

	/**
	 * Event ids are unique across rooms, the room is checked so events can
	 * not reference messages of other conversations
	 */
	public function findByEventId(string $matrixRoomId, string $eventId): ?EventMap {
		$qb = $this->db->getQueryBuilder();
		$qb->select('*')
			->from($this->getTableName())
			->where($qb->expr()->eq('event_id', $qb->createNamedParameter($eventId)))
			->andWhere($qb->expr()->eq('matrix_room_id', $qb->createNamedParameter($matrixRoomId)));
		try {
			return $this->findEntity($qb);
		} catch (DoesNotExistException) {
			return null;
		}
	}

	/**
	 * The event that was mirrored last, ids grow with every claimed event
	 */
	public function findNewest(string $matrixRoomId): ?EventMap {
		$qb = $this->db->getQueryBuilder();
		$qb->select('*')
			->from($this->getTableName())
			->where($qb->expr()->eq('matrix_room_id', $qb->createNamedParameter($matrixRoomId)))
			->orderBy('id', \SortDirection::Descending)
			->setMaxResults(1);
		try {
			return $this->findEntity($qb);
		} catch (DoesNotExistException) {
			return null;
		}
	}

	/**
	 * @throws DoesNotExistException
	 */
	public function getById(string $id): EventMap {
		$qb = $this->db->getQueryBuilder();
		$qb->select('*')
			->from($this->getTableName())
			->where($qb->expr()->eq('id', $qb->createNamedParameter($id)));
		return $this->findEntity($qb);
	}

	public function findByCommentId(string $matrixRoomId, int $commentId): ?EventMap {
		$qb = $this->db->getQueryBuilder();
		$qb->select('*')
			->from($this->getTableName())
			->where($qb->expr()->eq('comment_id', $qb->createNamedParameter($commentId, IQueryBuilder::PARAM_INT)))
			->andWhere($qb->expr()->eq('matrix_room_id', $qb->createNamedParameter($matrixRoomId)))
			->setMaxResults(1);
		try {
			return $this->findEntity($qb);
		} catch (DoesNotExistException) {
			return null;
		}
	}

	/**
	 * Whether the senders of the decrypted messages are confirmed, keyed by message id.
	 * Unencrypted messages, messages still waiting for their key and other ids are left out.
	 *
	 * @param list<int> $commentIds
	 * @return array<int, bool>
	 */
	public function getAuthenticatedByCommentIds(string $matrixRoomId, array $commentIds): array {
		$qb = $this->db->getQueryBuilder();
		$qb->select('comment_id', 'authenticated')
			->from($this->getTableName())
			->where($qb->expr()->eq('matrix_room_id', $qb->createNamedParameter($matrixRoomId)))
			->andWhere($qb->expr()->in('comment_id', $qb->createParameter('commentIds')))
			->andWhere($qb->expr()->isNotNull('megolm_session'))
			->andWhere($qb->expr()->isNull('ciphertext'));

		$authenticated = [];
		$commentsChunks = array_chunk($commentIds, IQueryBuilder::MAX_IN_PARAMETERS);
		foreach ($commentsChunks as $chunk) {
			$qb->setParameter('commentIds', $chunk, IQueryBuilder::PARAM_INT_ARRAY);
			$result = $qb->executeQuery();
			while ($row = $result->fetch()) {
				$commentId = (int)$row['comment_id'];
				$authenticated[$commentId] = ($authenticated[$commentId] ?? true) && (bool)$row['authenticated'];
			}
			$result->closeCursor();
		}
		return $authenticated;
	}

	/**
	 * Whether another event of the sender in the room was decrypted with the
	 * same Megolm message index, which means it is a replay of that event.
	 * Other users may have shared a copy of the session from their own devices,
	 * their events do not use up the index of the real one.
	 */
	public function isMegolmIndexUsed(string $matrixRoomId, string $eventId, string $sender, string $megolmSession, int $megolmIndex): bool {
		$qb = $this->db->getQueryBuilder();
		$qb->select('id')
			->from($this->getTableName())
			->where($qb->expr()->eq('matrix_room_id', $qb->createNamedParameter($matrixRoomId)))
			->andWhere($qb->expr()->eq('megolm_session', $qb->createNamedParameter($megolmSession)))
			->andWhere($qb->expr()->eq('sender', $qb->createNamedParameter($sender)))
			->andWhere($qb->expr()->eq('megolm_index', $qb->createNamedParameter($megolmIndex, IQueryBuilder::PARAM_INT)))
			->andWhere($qb->expr()->neq('event_id', $qb->createNamedParameter($eventId)))
			->setMaxResults(1);
		$result = $qb->executeQuery();
		$used = $result->fetchOne() !== false;
		$result->closeCursor();
		return $used;
	}

	/**
	 * Events of the room that could not be decrypted yet
	 *
	 * @return list<EventMap>
	 */
	public function findWaitingForKey(string $matrixRoomId): array {
		$qb = $this->db->getQueryBuilder();
		$qb->select('*')
			->from($this->getTableName())
			->where($qb->expr()->eq('matrix_room_id', $qb->createNamedParameter($matrixRoomId)))
			->andWhere($qb->expr()->isNotNull('ciphertext'));
		return $this->findEntities($qb);
	}

	/**
	 * Claim the event, fails when it was already applied, for example by the
	 * sync of another account in the same room
	 *
	 * @return bool Whether the event was new
	 */
	public function insertIfNew(EventMap $eventMap): bool {
		try {
			$this->insert($eventMap);
			return true;
		} catch (Exception $e) {
			if ($e->getReason() === Exception::REASON_UNIQUE_CONSTRAINT_VIOLATION) {
				return false;
			}
			throw $e;
		}
	}

	/**
	 * Mark the events of the sender decrypted with the session as authenticated,
	 * once the device that created the session sent it itself. Events of other
	 * users decrypted with a copy stay as they are.
	 */
	public function markAuthenticated(string $matrixRoomId, string $megolmSession, string $megolmSenderKey, string $sender): void {
		$qb = $this->db->getQueryBuilder();
		$qb->update($this->getTableName())
			->set('authenticated', $qb->createNamedParameter(true, IQueryBuilder::PARAM_BOOL))
			->where($qb->expr()->eq('matrix_room_id', $qb->createNamedParameter($matrixRoomId)))
			->andWhere($qb->expr()->eq('megolm_session', $qb->createNamedParameter($megolmSession)))
			->andWhere($qb->expr()->eq('megolm_sender_key', $qb->createNamedParameter($megolmSenderKey)))
			->andWhere($qb->expr()->eq('sender', $qb->createNamedParameter($sender)));
		$qb->executeStatement();
	}

	public function deleteForRoom(string $matrixRoomId): void {
		$qb = $this->db->getQueryBuilder();
		$qb->delete($this->getTableName())
			->where($qb->expr()->eq('matrix_room_id', $qb->createNamedParameter($matrixRoomId)));
		$qb->executeStatement();
	}
}
