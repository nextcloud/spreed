<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 Nextcloud GmbH and Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\Talk\Migration;

use Closure;
use OCP\DB\ISchemaWrapper;
use OCP\DB\Schema\ColumnType as SchemaColumnType;
use OCP\Migration\Attributes\AddColumn;
use OCP\Migration\Attributes\ColumnType;
use OCP\Migration\IOutput;
use OCP\Migration\SimpleMigrationStep;
use Override;

#[AddColumn(table: 'talk_matrix_rooms', name: 'history_state', type: ColumnType::SMALLINT, description: 'Whether the history or a gap is being loaded')]
#[AddColumn(table: 'talk_matrix_rooms', name: 'history_token', type: ColumnType::TEXT, description: 'Pagination token to load the next events from, none to start at the first visible event')]
#[AddColumn(table: 'talk_matrix_rooms', name: 'history_attempts', type: ColumnType::SMALLINT, description: 'Failed attempts to load the next events')]
#[AddColumn(table: 'talk_matrix_rooms', name: 'history_retry_at', type: ColumnType::BIGINT, description: 'Time after which loading is tried again after a failure')]
class Version26000Date20261214200000 extends SimpleMigrationStep {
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

		$table = $schema->getTable('talk_matrix_rooms');
		if ($table->hasColumn('history_state')) {
			return null;
		}
		$table->addColumn('history_state', SchemaColumnType::Smallint, ['notnull' => true, 'default' => 0, 'unsigned' => true]);
		$table->addColumn('history_token', SchemaColumnType::Text, ['notnull' => false]);
		$table->addColumn('history_attempts', SchemaColumnType::Smallint, ['notnull' => true, 'default' => 0, 'unsigned' => true]);
		$table->addColumn('history_retry_at', SchemaColumnType::Bigint, ['notnull' => true, 'default' => 0, 'unsigned' => true]);
		return $schema;
	}
}
