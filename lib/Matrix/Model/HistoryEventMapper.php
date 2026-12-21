<?php

declare(strict_types=1);
/**
 * SPDX-FileCopyrightText: 2026 Nextcloud GmbH and Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\Talk\Matrix\Model;

use OCA\Talk\Matrix\Client\Model\Event;
use OCP\AppFramework\Db\QBMapper;
use OCP\DB\QueryBuilder\IQueryBuilder;
use OCP\IDBConnection;

/**
 * Events are stored in the order the backward search found them, newest first,
 * so the oldest event is the one stored last.
 *
 * @template-extends QBMapper<HistoryEvent>
 */
class HistoryEventMapper extends QBMapper {
	public function __construct(IDBConnection $db) {
		parent::__construct($db, 'talk_matrix_history', HistoryEvent::class);
	}

	/**
	 * @param list<Event> $events Newest first, like a backward page
	 * @throws \JsonException
	 */
	public function add(string $matrixRoomId, array $events): void {
		foreach ($events as $event) {
			$historyEvent = new HistoryEvent();
			$historyEvent->setMatrixRoomId($matrixRoomId);
			$historyEvent->setEventId($event->eventId);
			$historyEvent->setEvent(json_encode($event->toArray(), JSON_THROW_ON_ERROR));
			$this->insert($historyEvent);
		}
	}

	/**
	 * @return list<HistoryEvent> Oldest first
	 */
	public function getOldest(string $matrixRoomId, int $limit): array {
		$qb = $this->db->getQueryBuilder();
		$qb->select('*')
			->from($this->getTableName())
			->where($qb->expr()->eq('matrix_room_id', $qb->createNamedParameter($matrixRoomId)))
			->orderBy('id', 'DESC')
			->setMaxResults($limit);
		return $this->findEntities($qb);
	}

	/**
	 * @param list<string> $eventIds
	 * @return list<HistoryEvent>
	 */
	public function getByEventIds(string $matrixRoomId, array $eventIds): array {
		$qb = $this->db->getQueryBuilder();
		$qb->select('*')
			->from($this->getTableName())
			->where($qb->expr()->eq('matrix_room_id', $qb->createNamedParameter($matrixRoomId)))
			->andWhere($qb->expr()->in('event_id', $qb->createParameter('eventIds')));
		$historyEvents = [];
		foreach (array_chunk($eventIds, IQueryBuilder::MAX_IN_PARAMETERS) as $chunk) {
			$qb->setParameter('eventIds', $chunk, IQueryBuilder::PARAM_STR_ARRAY);
			$historyEvents[] = $this->findEntities($qb);
		}
		return array_merge(...$historyEvents);
	}

	/**
	 * Delete the given event and the older ones, after they were mirrored
	 */
	public function deleteUpTo(string $matrixRoomId, HistoryEvent $newest): void {
		$qb = $this->db->getQueryBuilder();
		$qb->delete($this->getTableName())
			->where($qb->expr()->eq('matrix_room_id', $qb->createNamedParameter($matrixRoomId)))
			->andWhere($qb->expr()->gte('id', $qb->createNamedParameter((int)$newest->getId(), IQueryBuilder::PARAM_INT)));
		$qb->executeStatement();
	}

	public function deleteForRoom(string $matrixRoomId): void {
		$qb = $this->db->getQueryBuilder();
		$qb->delete($this->getTableName())
			->where($qb->expr()->eq('matrix_room_id', $qb->createNamedParameter($matrixRoomId)));
		$qb->executeStatement();
	}
}
