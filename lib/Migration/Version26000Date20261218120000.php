<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 Nextcloud GmbH and Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\Talk\Migration;

use Closure;
use OCP\DB\ISchemaWrapper;
use OCP\DB\Types;
use OCP\Migration\Attributes\AddColumn;
use OCP\Migration\Attributes\ColumnType;
use OCP\Migration\Attributes\CreateTable;
use OCP\Migration\IOutput;
use OCP\Migration\SimpleMigrationStep;
use Override;

#[CreateTable(table: 'talk_matrix_history', columns: ['id', 'matrix_room_id', 'event_id', 'event'], description: 'Events found while searching the start of the history of a Matrix room, until they are mirrored')]
#[AddColumn(table: 'talk_matrix_rooms', name: 'history_resume_token', type: ColumnType::TEXT, description: 'Pagination token of the newest event when the search of the history started, the import continues there after the found events')]
class Version26000Date20261218120000 extends SimpleMigrationStep {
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

		if (!$schema->hasTable('talk_matrix_history')) {
			$table = $schema->createTable('talk_matrix_history');
			$table->addColumn('id', Types::BIGINT, ['notnull' => true, 'unsigned' => true, 'length' => 20]);
			$table->addColumn('matrix_room_id', Types::BIGINT, ['notnull' => true, 'unsigned' => true, 'length' => 20]);
			$table->addColumn('event_id', Types::STRING, ['notnull' => true, 'length' => 255]);
			$table->addColumn('event', Types::TEXT, ['notnull' => false]);
			$table->setPrimaryKey(['id']);
			$table->addIndex(['matrix_room_id', 'event_id'], 'tmh_room_event');
			$changed = true;
		}

		$table = $schema->getTable('talk_matrix_rooms');
		if (!$table->hasColumn('history_resume_token')) {
			$table->addColumn('history_resume_token', Types::TEXT, ['notnull' => false]);
			$changed = true;
		}

		return $changed ? $schema : null;
	}
}
