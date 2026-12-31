<?php

declare(strict_types=1);
/**
 * SPDX-FileCopyrightText: 2022 Nextcloud GmbH and Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\Talk\Model;

use OCP\AppFramework\Db\QBMapper;
use OCP\AppFramework\Db\TTransactional;
use OCP\Comments\ICommentsManager;
use OCP\DB\QueryBuilder\IQueryBuilder;
use OCP\IDBConnection;

/**
 * @method Attachment mapRowToEntity(array $row)
 * @method Attachment findEntity(IQueryBuilder $query)
 * @method list<Attachment> findEntities(IQueryBuilder $query)
 * @template-extends QBMapper<Attachment>
 */
class AttachmentMapper extends QBMapper {
	use TTransactional;

	public function __construct(IDBConnection $db) {
		parent::__construct($db, 'talk_attachments', Attachment::class);
	}

	public function createAttachmentFromRow(array $row): Attachment {
		return $this->mapRowToEntity([
			'id' => (int)$row['id'],
			'room_id' => (int)$row['room_id'],
			'message_id' => (int)$row['message_id'],
			'message_time' => (int)$row['message_time'],
			'object_type' => (string)$row['object_type'],
			'actor_type' => (string)$row['actor_type'],
			'actor_id' => (string)$row['actor_id'],
		]);
	}

	/**
	 * @param int $notBefore Unix time; only attachments of messages from this time on
	 * @return list<Attachment>
	 * @throws \OCP\DB\Exception
	 */
	public function getAttachmentsByType(int $roomId, string $objectType, int $offset, int $limit, int $notBefore = 0): array {
		$query = $this->db->getQueryBuilder();
		$query->select('*')
			->from($this->getTableName())
			->where($query->expr()->eq('room_id', $query->createNamedParameter($roomId, IQueryBuilder::PARAM_INT)))
			->andWhere($query->expr()->eq('object_type', $query->createNamedParameter($objectType)))
			->setMaxResults($limit)
			->orderBy('message_id', 'DESC');

		if ($offset > 0) {
			$query->andWhere($query->expr()->lt('message_id', $query->createNamedParameter($offset)));
		}

		if ($notBefore > 0) {
			$query->andWhere($query->expr()->gte('message_time', $query->createNamedParameter($notBefore, IQueryBuilder::PARAM_INT)));
		}

		return $this->findEntities($query);
	}

	public function deleteExpired(\DateTime $dateTime): void {
		$query = $this->db->getQueryBuilder();
		$query->delete($this->getTableName())
			->where($query->expr()->lte('expire_date', $query->createNamedParameter($dateTime, IQueryBuilder::PARAM_DATETIME_MUTABLE)));

		$query->executeStatement();
	}

	public function deleteByMessageId(int $messageId): void {
		$query = $this->db->getQueryBuilder();
		$query->delete($this->getTableName())
			->where($query->expr()->eq('message_id', $query->createNamedParameter($messageId, IQueryBuilder::PARAM_INT)));

		$query->executeStatement();
	}

	public function deleteByMessageIdAndType(int $messageId, string $objectType): void {
		$query = $this->db->getQueryBuilder();
		$query->delete($this->getTableName())
			->where($query->expr()->eq('message_id', $query->createNamedParameter($messageId, IQueryBuilder::PARAM_INT)))
			->andWhere($query->expr()->eq('object_type', $query->createNamedParameter($objectType)));

		$query->executeStatement();
	}

	/**
	 * @param list<int> $messageIds
	 */
	public function deleteByMessageIds(int $roomId, array $messageIds): void {
		$query = $this->db->getQueryBuilder();
		$query->delete($this->getTableName())
			->where($query->expr()->eq('room_id', $query->createNamedParameter($roomId, IQueryBuilder::PARAM_INT)))
			->andWhere($query->expr()->in('message_id', $query->createParameter('ids')));

		foreach (array_chunk($messageIds, IQueryBuilder::MAX_IN_PARAMETERS) as $chunk) {
			$query->setParameter('ids', $chunk, IQueryBuilder::PARAM_INT_ARRAY);
			$query->executeStatement();
		}
	}

	public function updateMessageInfo(int $roomId, int $messageId, int $messageTime, string $actorType, string $actorId): void {
		$query = $this->db->getQueryBuilder();
		$query->update($this->getTableName())
			->set('message_time', $query->createNamedParameter($messageTime, IQueryBuilder::PARAM_INT))
			->set('actor_type', $query->createNamedParameter($actorType))
			->set('actor_id', $query->createNamedParameter($actorId))
			->where($query->expr()->eq('room_id', $query->createNamedParameter($roomId, IQueryBuilder::PARAM_INT)))
			->andWhere($query->expr()->eq('message_id', $query->createNamedParameter($messageId, IQueryBuilder::PARAM_INT)));
		$query->executeStatement();
	}

	public function deleteByRoomId(int $roomId): void {
		$query = $this->db->getQueryBuilder();
		$query->delete($this->getTableName())
			->where($query->expr()->eq('room_id', $query->createNamedParameter($roomId, IQueryBuilder::PARAM_INT)));

		$this->atomic(static function () use ($query): void {
			$query->executeStatement();
		}, $this->db);
	}

	public function neutralizeDeletedUser(string $actorType, string $actorId): void {
		$update = $this->db->getQueryBuilder();
		$update->update($this->getTableName())
			->set('actor_type', $update->createNamedParameter(ICommentsManager::DELETED_USER))
			->set('actor_id', $update->createNamedParameter(ICommentsManager::DELETED_USER))
			->where($update->expr()->eq('actor_type', $update->createNamedParameter($actorType)))
			->andWhere($update->expr()->eq('actor_id', $update->createNamedParameter($actorId)));
		$update->executeStatement();
	}
}
