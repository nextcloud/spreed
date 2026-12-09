<?php

declare(strict_types=1);
/**
 * SPDX-FileCopyrightText: 2026 Nextcloud GmbH and Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\Talk\Model;

use OCP\AppFramework\Db\DoesNotExistException;
use OCP\AppFramework\Db\QBMapper;
use OCP\DB\QueryBuilder\IQueryBuilder;
use OCP\IDBConnection;

/**
 * @method UploadLink mapRowToEntity(array $row)
 * @method UploadLink findEntity(IQueryBuilder $query)
 * @method list<UploadLink> findEntities(IQueryBuilder $query)
 * @template-extends QBMapper<UploadLink>
 */
class UploadLinkMapper extends QBMapper {
	public function __construct(
		IDBConnection $db,
	) {
		parent::__construct($db, 'talk_upload_links', UploadLink::class);
	}

	/**
	 * @throws DoesNotExistException
	 */
	public function findByFolderId(int $folderId): UploadLink {
		$query = $this->db->getQueryBuilder();
		$query->select('*')
			->from($this->getTableName())
			->where($query->expr()->eq('folder_id', $query->createNamedParameter($folderId, IQueryBuilder::PARAM_INT)));

		return $this->findEntity($query);
	}

	/**
	 * @param list<int>|null $attendeeIds Only the links of these attendees, all of the room when null
	 * @return list<UploadLink>
	 */
	public function findByRoom(int $roomId, ?array $attendeeIds = null): array {
		$query = $this->db->getQueryBuilder();
		$query->select('*')
			->from($this->getTableName())
			->where($query->expr()->eq('room_id', $query->createNamedParameter($roomId, IQueryBuilder::PARAM_INT)));

		if ($attendeeIds === null) {
			return $this->findEntities($query);
		}

		$query->andWhere($query->expr()->in('attendee_id', $query->createParameter('attendeeIds')));
		$links = [];
		foreach (array_chunk($attendeeIds, IQueryBuilder::MAX_IN_PARAMETERS) as $chunk) {
			$query->setParameter('attendeeIds', $chunk, IQueryBuilder::PARAM_INT_ARRAY);
			$links[] = $this->findEntities($query);
		}
		return array_merge(...$links);
	}

	/**
	 * @return list<UploadLink>
	 */
	public function findExpired(\DateTimeInterface $now, int $limit): array {
		$query = $this->db->getQueryBuilder();
		$query->select('*')
			->from($this->getTableName())
			->where($query->expr()->lt('expires_at', $query->createNamedParameter($now, IQueryBuilder::PARAM_DATETIME_MUTABLE)))
			->setMaxResults($limit);

		return $this->findEntities($query);
	}
}
