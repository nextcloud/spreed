<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2025 Nextcloud GmbH and Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\Talk\Migration;

use Closure;
use OCP\DB\ISchemaWrapper;
use OCP\Migration\Attributes\CreateTable;
use OCP\Migration\IOutput;
use OCP\Migration\SimpleMigrationStep;

#[CreateTable(table: 'talk_phone_numbers', columns: ['id', 'phone_number', 'actor_id'], description: 'mapping of phone numbers to actors')]
class Version21001Date20250417141337 extends SimpleMigrationStep {
	/**
	 * @param IOutput $output
	 * @param Closure(): ISchemaWrapper $schemaClosure
	 * @param array $options
	 * @return null|ISchemaWrapper
	 */
	#[\Override]
	public function changeSchema(IOutput $output, Closure $schemaClosure, array $options): ?ISchemaWrapper {
		/** @var ISchemaWrapper $schema */
		$schema = $schemaClosure();

		if ($schema->hasTable('talk_phone_numbers')) {
			return null;
		}

		$table = $schema->createTable('talk_phone_numbers');
		$table->addColumn('id', \OCP\DB\Schema\ColumnType::Bigint, [
			'autoincrement' => true,
			'notnull' => true,
			'length' => 20,
		]);
		$table->addColumn('phone_number', \OCP\DB\Schema\ColumnType::String, [
			'notnull' => true,
			'length' => 255,
		]);
		$table->addColumn('actor_id', \OCP\DB\Schema\ColumnType::String, [
			'notnull' => true,
			'length' => 255,
		]);

		$table->setPrimaryKey(['id']);
		$table->addUniqueIndex(['phone_number']);
		$table->addIndex(['actor_id']);
		return $schema;
	}
}
