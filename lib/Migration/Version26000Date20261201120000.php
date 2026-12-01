<?php

declare(strict_types=1);
/**
 * SPDX-FileCopyrightText: 2026 Nextcloud GmbH and Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\Talk\Migration;

use Closure;
use OCA\Talk\Exceptions\RoomNotFoundException;
use OCA\Talk\Manager;
use OCA\Talk\Service\RoomService;
use OCP\DB\ISchemaWrapper;
use OCP\DB\QueryBuilder\IQueryBuilder;
use OCP\DB\Types;
use OCP\IDBConnection;
use OCP\Migration\Attributes\AddColumn;
use OCP\Migration\Attributes\AddIndex;
use OCP\Migration\Attributes\ColumnType;
use OCP\Migration\Attributes\DropIndex;
use OCP\Migration\Attributes\IndexType;
use OCP\Migration\IOutput;
use OCP\Migration\SimpleMigrationStep;
use OCP\Notification\IManager as INotificationManager;
use Override;

/**
 * Mirror Matrix rooms once per linked account instead of once per instance,
 * so users only see messages their own account could decrypt.
 */
#[AddColumn(table: 'talk_matrix_rooms', name: 'account_id', type: ColumnType::BIGINT)]
#[AddIndex(table: 'talk_matrix_rooms', type: IndexType::UNIQUE, description: 'One mirror per account and Matrix room')]
#[DropIndex(table: 'talk_matrix_rooms', type: IndexType::UNIQUE, description: 'One mirror per Matrix room')]
#[AddIndex(table: 'talk_matrix_events', type: IndexType::UNIQUE, description: 'Events are unique per mirrored room')]
#[DropIndex(table: 'talk_matrix_events', type: IndexType::UNIQUE, description: 'Events were unique per instance')]
#[DropIndex(table: 'talk_matrix_events', type: IndexType::INDEX, description: 'Covered by the new unique index')]
class Version26000Date20261201120000 extends SimpleMigrationStep {
	public function __construct(
		protected IDBConnection $connection,
		protected Manager $manager,
		protected RoomService $roomService,
		protected INotificationManager $notificationManager,
	) {
	}

	/**
	 * @param IOutput $output
	 * @param Closure(): ISchemaWrapper $schemaClosure
	 * @param array $options
	 */
	#[Override]
	public function preSchemaChange(IOutput $output, Closure $schemaClosure, array $options): void {
		/** @var ISchemaWrapper $schema */
		$schema = $schemaClosure();
		if (!$schema->hasTable('talk_matrix_rooms') || $schema->getTable('talk_matrix_rooms')->hasColumn('account_id')) {
			return;
		}

		$query = $this->connection->getQueryBuilder();
		$query->select('room_id')
			->from('talk_matrix_rooms')
			->where($query->expr()->neq('room_id', $query->createNamedParameter(0, IQueryBuilder::PARAM_INT)));
		$result = $query->executeQuery();
		while ($row = $result->fetch()) {
			try {
				$this->roomService->deleteRoom($this->manager->getRoomById((int)$row['room_id']));
			} catch (RoomNotFoundException) {
			}
		}
		$result->closeCursor();

		// The invites are notified again by the next sync, with the id of the new mirror
		$query = $this->connection->getQueryBuilder();
		$query->select('m.matrix_room_id', 'a.user_id')
			->from('talk_matrix_members', 'm')
			->innerJoin('m', 'talk_matrix_accounts', 'a', $query->expr()->eq('m.account_id', 'a.id'))
			->where($query->expr()->eq('m.membership', $query->createNamedParameter('invite')));
		$result = $query->executeQuery();
		while ($row = $result->fetch()) {
			$notification = $this->notificationManager->createNotification();
			$notification->setApp('spreed')
				->setUser((string)$row['user_id'])
				->setObject('matrix_invite', (string)$row['matrix_room_id']);
			$this->notificationManager->markProcessed($notification);
		}
		$result->closeCursor();

		foreach (['talk_matrix_events', 'talk_matrix_members', 'talk_matrix_rooms'] as $table) {
			$this->connection->getQueryBuilder()->delete($table)->executeStatement();
		}

		$update = $this->connection->getQueryBuilder();
		$update->update('talk_matrix_accounts')
			->set('next_batch', $update->createNamedParameter(null, IQueryBuilder::PARAM_NULL))
			->set('filter_id', $update->createNamedParameter(null, IQueryBuilder::PARAM_NULL));
		$update->executeStatement();
	}

	/**
	 * @param IOutput $output
	 * @param Closure(): ISchemaWrapper $schemaClosure
	 * @param array $options
	 * @return null|ISchemaWrapper
	 */
	#[Override]
	public function changeSchema(IOutput $output, Closure $schemaClosure, array $options): ?ISchemaWrapper {
		/** @var ISchemaWrapper $schema */
		$schema = $schemaClosure();

		$changed = false;
		$table = $schema->getTable('talk_matrix_rooms');
		if (!$table->hasColumn('account_id')) {
			$table->addColumn('account_id', Types::BIGINT, ['notnull' => true, 'default' => 0, 'unsigned' => true, 'length' => 20]);
			$changed = true;
		}
		if ($table->hasIndex('tmr_matrix_room')) {
			$table->dropIndex('tmr_matrix_room');
			$changed = true;
		}
		if (!$table->hasIndex('tmr_account_room')) {
			$table->addUniqueIndex(['account_id', 'matrix_room_id'], 'tmr_account_room');
			$changed = true;
		}

		$table = $schema->getTable('talk_matrix_events');
		if ($table->hasIndex('tme_event_id')) {
			$table->dropIndex('tme_event_id');
			$changed = true;
		}
		if ($table->hasIndex('tme_room')) {
			$table->dropIndex('tme_room');
			$changed = true;
		}
		if (!$table->hasIndex('tme_room_event')) {
			$table->addUniqueIndex(['matrix_room_id', 'event_id'], 'tme_room_event');
			$changed = true;
		}

		return $changed ? $schema : null;
	}
}
