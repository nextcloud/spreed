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

#[CreateTable(
	table: 'talk_reminders',
	columns: ['id', 'user_id', 'token', 'message_id', 'date_time'],
	description: 'message reminders'
)]
class Version18000Date20230808120823 extends SimpleMigrationStep {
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

		if (!$schema->hasTable('talk_reminders')) {
			$table = $schema->createTable('talk_reminders');
			$table->addColumn('id', \OCP\DB\Schema\ColumnType::Bigint, [
				'autoincrement' => true,
				'notnull' => true,
				'length' => 20,
			]);
			$table->addColumn('user_id', \OCP\DB\Schema\ColumnType::String, [
				'length' => 64,
			]);
			$table->addColumn('token', \OCP\DB\Schema\ColumnType::String, [
				'length' => 64,
			]);
			$table->addColumn('message_id', \OCP\DB\Schema\ColumnType::Bigint, [
				'notnull' => true,
				'unsigned' => true,
			]);
			$table->addColumn('date_time', \OCP\DB\Schema\ColumnType::Datetime, [
				'notnull' => false,
			]);

			$table->setPrimaryKey(['id']);
			$table->addUniqueIndex(['user_id', 'message_id'], 'talk_reminder_user_msg');
			$table->addIndex(['date_time'], 'talk_reminder_exectime');
			return $schema;
		}

		return null;
	}
}
