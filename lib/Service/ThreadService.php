<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2025 Nextcloud GmbH and Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\Talk\Service;

use OCA\Talk\Chat\ChatManager;
use OCA\Talk\Model\Attendee;
use OCA\Talk\Model\Thread;
use OCA\Talk\Model\ThreadAttendee;
use OCA\Talk\Model\ThreadAttendeeMapper;
use OCA\Talk\Model\ThreadMapper;
use OCA\Talk\Participant;
use OCA\Talk\Room;
use OCP\AppFramework\Db\DoesNotExistException;
use OCP\AppFramework\Utility\ITimeFactory;
use OCP\DB\QueryBuilder\IQueryBuilder;
use OCP\ICache;
use OCP\ICacheFactory;
use OCP\IDBConnection;

class ThreadService {

	private readonly ICache $cache;
	private const string CACHE_PREFIX = 'thread/';
	public function __construct(
		private readonly IDBConnection $connection,
		private readonly ThreadMapper $threadMapper,
		private readonly ThreadAttendeeMapper $threadAttendeeMapper,
		private readonly ITimeFactory $timeFactory,
		private readonly ICacheFactory $cacheFactory,
	) {
		$this->cache = $this->cacheFactory->createDistributed('talk.threads');
	}

	public function createThread(Room $room, int $threadId, string $title): Thread {
		if (mb_strlen($title) > 203) {
			$title = mb_substr($title, 0, 200) . '…';
		}
		$thread = new Thread();
		$thread->setId($threadId);
		$thread->setName($title);
		$thread->setRoomId($room->getId());
		$thread->setLastActivity($this->timeFactory->getDateTime());
		$thread = $this->threadMapper->insert($thread);

		$this->cache->set(self::CACHE_PREFIX . $room->getId() . '/' . $threadId, $thread->toJson(), 60 * 15);

		return $thread;
	}

	/**
	 * @param non-negative-int $roomId
	 * @param non-negative-int $threadId
	 * @throws DoesNotExistException
	 */
	public function findByThreadId(int $roomId, int $threadId): Thread {
		$row = $this->cache->get(self::CACHE_PREFIX . $roomId . '/' . $threadId);
		if (!empty($row)) {
			return Thread::fromJson($row);
		}

		// We already looked for a thread with this id, and we didn't find anything
		if ($row === '') {
			throw new DoesNotExistException('No thread found');
		}

		try {
			$thread = $this->threadMapper->findById($roomId, $threadId);
			$this->cache->set(self::CACHE_PREFIX . $roomId . '/' . $threadId, $thread->toJson(), 60 * 15);
		} catch (DoesNotExistException $e) {
			$this->cache->set(self::CACHE_PREFIX . $roomId . '/' . $threadId, '', 60 * 15);
			throw $e;
		}
		return $thread;
	}

	/**
	 * @param non-negative-int $roomId
	 * @param list<non-negative-int> $threadIds
	 * @return array<int, Thread> Map with thread id as key
	 */
	public function findByThreadIds(int $roomId, array $threadIds): array {
		$threads = $this->threadMapper->findByIds($roomId, $threadIds);
		$result = [];
		foreach ($threads as $thread) {
			$result[$thread->getId()] = $thread;
		}
		return $result;
	}

	/**
	 * @internal Warning: does not check room memberships
	 * @param list<non-negative-int> $threadIds
	 * @return array<int, Thread> Map with room id as key
	 */
	public function preloadThreadsForConversationList(array $threadIds): array {
		if (empty($threadIds)) {
			return [];
		}
		$threads = $this->threadMapper->getForIds($threadIds);
		$result = [];
		foreach ($threads as $thread) {
			$result[$thread->getRoomId()] = $thread;
		}
		return $result;
	}

	/**
	 * @throws \InvalidArgumentException When the title is empty
	 */
	public function renameThread(Thread $thread, string $title): Thread {
		if ($title === '') {
			throw new \InvalidArgumentException('name');
		}
		if (mb_strlen($title) > 203) {
			$title = mb_substr($title, 0, 200) . '…';
		}
		$thread->setName($title);
		$this->threadMapper->update($thread);

		$this->cache->set(self::CACHE_PREFIX . $thread->getRoomId() . '/' . $thread->getId(), $thread->toJson(), 60 * 15);
		return $thread;
	}

	/**
	 * @param int<1, 50> $limit
	 * @return list<Thread>
	 */
	public function getRecentByRoomId(Room $room, int $limit, ?\DateTimeInterface $notBefore = null): array {
		$limit = min(50, max(1, $limit));
		return $this->threadMapper->getRecentByRoomId($room->getId(), $limit, $notBefore);
	}

	/**
	 * Followed threads of the actor, without those from before the history
	 * they may see
	 *
	 * @param int<1, 100> $limit
	 * @param non-negative-int $offset
	 */
	public function getRecentByActor(string $actorType, string $actorId, int $limit, int $offset): array {
		$limit = min(100, max(1, $limit));

		$query = $this->connection->getQueryBuilder();
		$query->select('a.*', 't.last_message_id', 't.num_replies', 't.last_activity', 't.name')
			->selectAlias('t.id', 't_id')
			->from('talk_thread_attendees', 'a')
			->join('a', 'talk_threads', 't', $query->expr()->andX(
				$query->expr()->eq('a.thread_id', 't.id'),
				$query->expr()->eq('a.room_id', 't.room_id'),
			))
			->where($query->expr()->eq('a.actor_type', $query->createNamedParameter($actorType)))
			->andWhere($query->expr()->eq('a.actor_id', $query->createNamedParameter($actorId)))
			->andWhere($query->expr()->neq('a.notification_level', $query->createNamedParameter(Participant::NOTIFY_NEVER)))
			// FIXME ORDER BY last_activity and subscription moment of the user for better sorting?
			->orderBy('t.last_activity', 'DESC')
			// last_activity has second precision, so tie on the newest message (last_message_id is 0 until the first reply)
			->addOrderBy($query->func()->greatest('t.last_message_id', 't.id'), 'DESC')
			->setMaxResults($limit);

		foreach (array_chunk($this->getFollowedThreadIdsBeforeHistory($actorType, $actorId), IQueryBuilder::MAX_IN_PARAMETERS) as $threadIds) {
			$query->andWhere($query->expr()->notIn('t.id', $query->createNamedParameter($threadIds, IQueryBuilder::PARAM_INT_ARRAY)));
		}

		if ($offset > 0) {
			$query->setFirstResult($offset);
		}

		$results = [];
		$result = $query->executeQuery();
		while ($row = $result->fetchAssociative()) {
			$roomId = (int)$row['room_id'];
			$results[$roomId][] = [
				'thread' => Thread::createFromRow($row),
				'attendee' => ThreadAttendee::createFromRow($row),
			];
		}
		$result->closeCursor();

		return $results;
	}

	/**
	 * Followed threads whose first message is from before the history the
	 * actor may see in the conversation ({@see Attendee::getHistorySince()})
	 *
	 * @return list<int>
	 */
	private function getFollowedThreadIdsBeforeHistory(string $actorType, string $actorId): array {
		$query = $this->connection->getQueryBuilder();
		$query->select('ta.thread_id', 'a.history_since', 'c.creation_timestamp')
			->from('talk_attendees', 'a')
			->join('a', 'talk_thread_attendees', 'ta', $query->expr()->andX(
				$query->expr()->eq('ta.room_id', 'a.room_id'),
				$query->expr()->eq('ta.actor_type', 'a.actor_type'),
				$query->expr()->eq('ta.actor_id', 'a.actor_id'),
			))
			->leftJoin('ta', 'comments', 'c', $query->expr()->eq('c.id', 'ta.thread_id'))
			->where($query->expr()->eq('a.actor_type', $query->createNamedParameter($actorType)))
			->andWhere($query->expr()->eq('a.actor_id', $query->createNamedParameter($actorId)))
			->andWhere($query->expr()->gt('a.history_since', $query->createNamedParameter(0, IQueryBuilder::PARAM_INT)));

		$threadIds = [];
		$result = $query->executeQuery();
		while ($row = $result->fetchAssociative()) {
			if ($row['creation_timestamp'] === null
				|| (new \DateTime($row['creation_timestamp']))->getTimestamp() < (int)$row['history_since']) {
				$threadIds[] = (int)$row['thread_id'];
			}
		}
		$result->closeCursor();

		return $threadIds;
	}

	/**
	 * @param list<int> $threadIds
	 * @return array<int, ThreadAttendee> Key is the thread id
	 */
	public function findAttendeeByThreadIds(Attendee $attendee, array $threadIds): array {
		$attendees = $this->threadAttendeeMapper->findAttendeeByThreadIds($attendee->getActorType(), $attendee->getActorId(), $attendee->getRoomId(), $threadIds);
		$threadAttendees = [];
		foreach ($attendees as $threadAttendee) {
			$threadAttendees[$threadAttendee->getThreadId()] = $threadAttendee;
		}

		return $threadAttendees;
	}

	/**
	 * @return array<int, ThreadAttendee> Key is the attendee id
	 */
	public function findAttendeesForNotificationByThreadId(int $roomId, int $threadId): array {
		$attendees = $this->threadAttendeeMapper->findAttendeesForNotification($roomId, $threadId);
		$threadAttendees = [];
		foreach ($attendees as $threadAttendee) {
			$threadAttendees[$threadAttendee->getAttendeeId()] = $threadAttendee;
		}

		return $threadAttendees;
	}

	public function setNotificationLevel(Attendee $attendee, int $threadId, int $level): ThreadAttendee {
		try {
			$threadAttendee = $this->threadAttendeeMapper->findAttendeeByThreadId($attendee->getActorType(), $attendee->getActorId(), $attendee->getRoomId(), $threadId);
			$threadAttendee->setNotificationLevel($level);
			$this->threadAttendeeMapper->update($threadAttendee);
		} catch (DoesNotExistException) {
			$threadAttendee = new ThreadAttendee();
			$threadAttendee->setThreadId($threadId);
			$threadAttendee->setRoomId($attendee->getRoomId());

			$threadAttendee->setAttendeeId($attendee->getId());
			$threadAttendee->setActorType($attendee->getActorType());
			$threadAttendee->setActorId($attendee->getActorId());
			$threadAttendee->setNotificationLevel($level);
			$this->threadAttendeeMapper->insert($threadAttendee);
		}

		return $threadAttendee;
	}

	public function ensureIsThreadAttendee(Attendee $attendee, int $threadId): void {
		try {
			$this->threadAttendeeMapper->findAttendeeByThreadId($attendee->getActorType(), $attendee->getActorId(), $attendee->getRoomId(), $threadId);
		} catch (DoesNotExistException) {
			$threadAttendee = new ThreadAttendee();
			$threadAttendee->setThreadId($threadId);
			$threadAttendee->setRoomId($attendee->getRoomId());

			$threadAttendee->setAttendeeId($attendee->getId());
			$threadAttendee->setActorType($attendee->getActorType());
			$threadAttendee->setActorId($attendee->getActorId());
			$threadAttendee->setNotificationLevel(Participant::NOTIFY_DEFAULT);
			$this->threadAttendeeMapper->insert($threadAttendee);
		}
	}

	/**
	 * Used e.g. when a user or group is removed from a conversation
	 * @param list<int> $attendeeIds
	 */
	public function removeThreadAttendeesByAttendeeIds(array $attendeeIds): void {
		$query = $this->connection->getQueryBuilder();
		$query->delete('talk_thread_attendees')
			->where($query->expr()->in(
				'attendee_id',
				$query->createNamedParameter($attendeeIds, IQueryBuilder::PARAM_INT_ARRAY)
			));
		$query->executeStatement();
	}

	public function updateLastMessageInfoAfterReply(int $threadId, int $lastMessageId, int $roomId): bool {
		$dateTime = $this->timeFactory->getDateTime();

		$query = $this->connection->getQueryBuilder();
		$query->update('talk_threads')
			->set('num_replies', $query->func()->add('num_replies', $query->expr()->literal(1)))
			->set('last_message_id', $query->createNamedParameter($lastMessageId))
			->set('last_activity', $query->createNamedParameter($dateTime, IQueryBuilder::PARAM_DATETIME_MUTABLE))
			->where($query->expr()->eq('id', $query->createNamedParameter($threadId)))
			->andWhere($query->expr()->eq('room_id', $query->createNamedParameter($roomId)));
		$this->cache->remove(self::CACHE_PREFIX . $roomId . '/' . $threadId);
		return (bool)$query->executeStatement();
	}

	/**
	 * Recounts replies, last reply and last activity of threads from their
	 * messages, for messages written without updating the thread one by one
	 *
	 * @param list<int> $threadIds
	 */
	public function recountThreads(Room $room, array $threadIds): void {
		if ($threadIds === []) {
			return;
		}

		$select = $this->connection->getQueryBuilder();
		$select->select('topmost_parent_id')
			->selectAlias($select->func()->count('id'), 'replies')
			->selectAlias($select->func()->max('id'), 'last_id')
			->selectAlias($select->func()->max('creation_timestamp'), 'last_time')
			->from('comments')
			->where($select->expr()->in('topmost_parent_id', $select->createParameter('ids')))
			->andWhere($select->expr()->in('verb', $select->createNamedParameter([ChatManager::VERB_MESSAGE, ChatManager::VERB_OBJECT_SHARED], IQueryBuilder::PARAM_STR_ARRAY)))
			->groupBy('topmost_parent_id');

		$update = $this->connection->getQueryBuilder();
		$update->update('talk_threads')
			->set('num_replies', $update->createParameter('replies'))
			->set('last_message_id', $update->createParameter('last_id'))
			->set('last_activity', $update->createParameter('last_time'))
			->where($update->expr()->eq('id', $update->createParameter('id')))
			->andWhere($update->expr()->eq('room_id', $update->createNamedParameter($room->getId(), IQueryBuilder::PARAM_INT)));

		foreach (array_chunk($threadIds, IQueryBuilder::MAX_IN_PARAMETERS) as $chunk) {
			$select->setParameter('ids', $chunk, IQueryBuilder::PARAM_INT_ARRAY);
			$result = $select->executeQuery();
			$rows = $result->fetchAllAssociative();
			$result->closeCursor();
			foreach ($rows as $row) {
				$update->setParameter('replies', (int)$row['replies'], IQueryBuilder::PARAM_INT);
				$update->setParameter('last_id', (int)$row['last_id'], IQueryBuilder::PARAM_INT);
				$update->setParameter('last_time', (string)$row['last_time']);
				$update->setParameter('id', (int)$row['topmost_parent_id'], IQueryBuilder::PARAM_INT);
				$update->executeStatement();
				$this->cache->remove(self::CACHE_PREFIX . $room->getId() . '/' . (int)$row['topmost_parent_id']);
			}
		}
	}

	public function deleteByRoom(Room $room): void {
		/** @psalm-suppress ExpensiveMethodCall Only called when deleting a room or its history */
		$this->cache->clear(self::CACHE_PREFIX . $room->getId() . '/');
		$this->threadMapper->deleteByRoomId($room->getId());
		$this->threadAttendeeMapper->deleteByRoomId($room->getId());
	}

	public function validateThread(int $roomId, int $potentialThreadId): bool {
		try {
			$this->findByThreadId($roomId, $potentialThreadId);
			return true;
		} catch (DoesNotExistException) {
			return false;
		}
	}
}
