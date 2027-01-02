<?php

declare(strict_types=1);
/**
 * SPDX-FileCopyrightText: 2020 Nextcloud GmbH and Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\Talk\Migration;

use Closure;
use OCP\DB\ISchemaWrapper;
use OCP\Migration\Attributes\CreateTable;
use OCP\Migration\IOutput;
use OCP\Migration\SimpleMigrationStep;

#[CreateTable(table: 'talk_bridges', columns: ['id', 'room_id', 'json_values'])]
class Version10000Date20200819121721 extends SimpleMigrationStep {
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

		if (!$schema->hasTable('talk_bridges')) {
			$table = $schema->createTable('talk_bridges');
			$table->addColumn('id', \OCP\DB\Schema\ColumnType::Bigint, [
				'autoincrement' => true,
				'notnull' => true,
			]);
			$table->addColumn('room_id', \OCP\DB\Schema\ColumnType::Bigint, [
				'notnull' => true,
				'unsigned' => true,
			]);
			$table->addColumn('json_values', \OCP\DB\Schema\ColumnType::Text, [
				'notnull' => true,
			]);
			$table->addUniqueIndex(['room_id'], 'tbr_room_id');

			$table->setPrimaryKey(['id']);
		}

		return $schema;
	}
}
