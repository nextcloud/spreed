<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2023 Nextcloud GmbH and Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\Talk\Migration;

use Closure;
use OCP\DB\ISchemaWrapper;
use OCP\Migration\Attributes\CreateTable;
use OCP\Migration\IOutput;
use OCP\Migration\SimpleMigrationStep;

#[CreateTable(table: 'talk_consent', columns: ['id', 'token', 'actor_type', 'actor_id', 'date_time'], description: 'recording consent')]
class Version18000Date20231018065816 extends SimpleMigrationStep {
	/**
	 * @param IOutput $output
	 * @param Closure $schemaClosure The `\Closure` returns a `ISchemaWrapper`
	 * @param array $options
	 * @return null|ISchemaWrapper
	 */
	#[\Override]
	public function changeSchema(IOutput $output, Closure $schemaClosure, array $options): ?ISchemaWrapper {
		/** @var ISchemaWrapper $schema */
		$schema = $schemaClosure();

		if (!$schema->hasTable('talk_consent')) {
			$table = $schema->createTable('talk_consent');
			$table->addColumn('id', \OCP\DB\Schema\ColumnType::Bigint, [
				'autoincrement' => true,
				'notnull' => true,
			]);
			$table->addColumn('token', \OCP\DB\Schema\ColumnType::String, [
				'notnull' => true,
				'length' => 64,
			]);
			$table->addColumn('actor_type', \OCP\DB\Schema\ColumnType::String, [
				'notnull' => true,
				'length' => 64,
			]);
			$table->addColumn('actor_id', \OCP\DB\Schema\ColumnType::String, [
				'notnull' => true,
				'length' => 64,
			]);
			$table->addColumn('date_time', \OCP\DB\Schema\ColumnType::Datetime, [
				'notnull' => false,
			]);

			$table->setPrimaryKey(['id']);

			$table->addIndex(['token'], 'talk_reccons_token');
			$table->addIndex(['actor_id', 'actor_type'], 'talk_reccons_actor');

			return $schema;
		}
		return null;
	}
}
