<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 Nextcloud GmbH and Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\Talk\Migration;

use Closure;
use OCA\Talk\Model\Attendee;
use OCA\Talk\Participant;
use OCA\Talk\Room;
use OCP\DB\ISchemaWrapper;
use OCP\DB\QueryBuilder\IQueryBuilder;
use OCP\IDBConnection;
use OCP\Migration\IOutput;
use OCP\Migration\SimpleMigrationStep;
use Override;

/**
 * Remove guests and self-joined users that were not removed
 * when a public conversation was made private
 */
class Version26000Date20261127120000 extends SimpleMigrationStep {
	public function __construct(
		protected IDBConnection $connection,
	) {
	}

	/**
	 * @param IOutput $output
	 * @param Closure(): ISchemaWrapper $schemaClosure
	 * @param array $options
	 */
	#[Override]
	public function postSchemaChange(IOutput $output, Closure $schemaClosure, array $options): void {
		$query = $this->connection->getQueryBuilder();
		$query->select('a.id')
			->from('talk_attendees', 'a')
			->innerJoin('a', 'talk_rooms', 'r', $query->expr()->eq('a.room_id', 'r.id'))
			->where($query->expr()->eq('r.type', $query->createNamedParameter(Room::TYPE_GROUP, IQueryBuilder::PARAM_INT)))
			->andWhere($query->expr()->in('a.participant_type', $query->createNamedParameter([Participant::GUEST, Participant::GUEST_MODERATOR, Participant::USER_SELF_JOINED], IQueryBuilder::PARAM_INT_ARRAY)))
			->andWhere($query->expr()->neq('a.actor_type', $query->createNamedParameter(Attendee::ACTOR_EMAILS)));

		$result = $query->executeQuery();
		$attendeeIds = [];
		while ($row = $result->fetchAssociative()) {
			$attendeeIds[] = (int)$row['id'];
		}
		$result->closeCursor();

		if (empty($attendeeIds)) {
			return;
		}

		$delete = $this->connection->getQueryBuilder();
		$delete->delete('talk_attendees')
			->where($delete->expr()->in('id', $delete->createParameter('ids')));

		$deleteSessions = $this->connection->getQueryBuilder();
		$deleteSessions->delete('talk_sessions')
			->where($deleteSessions->expr()->in('attendee_id', $deleteSessions->createParameter('ids')));

		foreach (array_chunk($attendeeIds, IQueryBuilder::MAX_IN_PARAMETERS) as $chunk) {
			$deleteSessions->setParameter('ids', $chunk, IQueryBuilder::PARAM_INT_ARRAY);
			$deleteSessions->executeStatement();
			$delete->setParameter('ids', $chunk, IQueryBuilder::PARAM_INT_ARRAY);
			$delete->executeStatement();
		}
	}
}
