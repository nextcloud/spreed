<?php

declare(strict_types=1);
/**
 * SPDX-FileCopyrightText: 2019 Nextcloud GmbH and Nextcloud contributors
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

#[AddColumn(table: 'talk_rooms', name: 'lobby_state', type: ColumnType::INTEGER)]
#[AddColumn(table: 'talk_rooms', name: 'lobby_timer', type: ColumnType::DATETIME)]
class Version6099Date20190627172429 extends SimpleMigrationStep {
	/**
	 * @param IOutput $output
	 * @param Closure $schemaClosure The `\Closure` returns a `ISchemaWrapper`
	 * @param array $options
	 * @return null|ISchemaWrapper
	 */
	#[\Override]
	public function changeSchema(IOutput $output, Closure $schemaClosure, array $options) {
		/** @var ISchemaWrapper $schema */
		$schema = $schemaClosure();

		if ($schema->hasTable('talk_rooms')) {
			$table = $schema->getTable('talk_rooms');

			if (!$table->hasColumn('lobby_state')) {
				$table->addColumn('lobby_state', SchemaColumnType::Integer, [
					'notnull' => true,
					'length' => 6,
					'default' => 0,
				]);
				$table->addColumn('lobby_timer', SchemaColumnType::Datetime, [
					'notnull' => false,
				]);
			}
		}

		return $schema;
	}
}
