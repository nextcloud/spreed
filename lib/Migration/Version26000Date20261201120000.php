<?php

declare(strict_types=1);
/**
 * SPDX-FileCopyrightText: 2026 Nextcloud GmbH and Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\Talk\Migration;

use Closure;
use OCA\Talk\Manager;
use OCA\Talk\Service\RoomService;
use OCP\DB\ISchemaWrapper;
use OCP\DB\QueryBuilder\IQueryBuilder;
use OCP\DB\Schema\ColumnType as SchemaColumnType;
use OCP\IDBConnection;
use OCP\Migration\Attributes\AddColumn;
use OCP\Migration\Attributes\AddIndex;
use OCP\Migration\Attributes\ColumnType;
use OCP\Migration\Attributes\DropIndex;
use OCP\Migration\Attributes\IndexType;
use OCP\Migration\IOutput;
use OCP\Migration\SimpleMigrationStep;
use OCP\Server;
use Override;

/**
 * One room per matrix user, clear all matrix data for this split
 */
#[AddColumn(table: 'talk_matrix_rooms', name: 'account_id', type: ColumnType::BIGINT)]
#[AddIndex(table: 'talk_matrix_rooms', type: IndexType::UNIQUE, description: 'One mirror per account and Matrix room')]
#[DropIndex(table: 'talk_matrix_rooms', type: IndexType::UNIQUE, description: 'One mirror per Matrix room')]
#[AddIndex(table: 'talk_matrix_events', type: IndexType::UNIQUE, description: 'Events are unique per mirrored room')]
#[DropIndex(table: 'talk_matrix_events', type: IndexType::UNIQUE, description: 'Events were unique per instance')]
#[DropIndex(table: 'talk_matrix_events', type: IndexType::INDEX, description: 'Covered by the new unique index')]
#[AddIndex(table: 'talk_matrix_accounts', type: IndexType::UNIQUE, description: 'A Matrix user is linked by one user only')]
#[DropIndex(table: 'talk_matrix_accounts', type: IndexType::INDEX, description: 'Covered by the new unique index')]
class Version26000Date20261201120000 extends SimpleMigrationStep {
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
	public function preSchemaChange(IOutput $output, Closure $schemaClosure, array $options): void {
		/** @var ISchemaWrapper $schema */
		$schema = $schemaClosure();
		if (!$schema->hasTable('talk_matrix_rooms')) {
			return;
		}

		$query = $this->connection->getQueryBuilder();
		$query->select('room_id')
			->from('talk_matrix_rooms')
			->where($query->expr()->neq('room_id', $query->createNamedParameter(0, IQueryBuilder::PARAM_INT)));
		$result = $query->executeQuery();
		$roomService = null;
		$manager = null;
		while ($row = $result->fetchAssociative()) {
			try {
				$roomService ??= Server::get(RoomService::class);
				$manager ??= Server::get(Manager::class);
				$roomService->deleteRoom($manager->getRoomById((int)$row['room_id']));
			} catch (\Throwable) {
			}
		}
		$result->closeCursor();

		foreach (['talk_matrix_accounts', 'talk_matrix_devices', 'talk_matrix_events', 'talk_matrix_homeservers', 'talk_matrix_megolm_in', 'talk_matrix_megolm_out', 'talk_matrix_members', 'talk_matrix_olm_sessions', 'talk_matrix_rooms'] as $table) {
			$qb = $this->connection->getQueryBuilder();
			$query = $qb->delete($table);
			$query->executeStatement();
		}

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
			$table->addColumn('account_id', SchemaColumnType::Bigint, ['notnull' => true, 'default' => 0, 'unsigned' => true, 'length' => 20]);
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

		$table = $schema->getTable('talk_matrix_accounts');
		if (!$table->hasIndex('tma_mxid_unique')) {
			if ($table->hasIndex('tma_mxid')) {
				$table->dropIndex('tma_mxid');
			}
			$table->addUniqueIndex(['mxid'], 'tma_mxid_unique');
			$changed = true;
		}

		return $changed ? $schema : null;
	}
}
