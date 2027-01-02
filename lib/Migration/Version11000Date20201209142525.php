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

#[CreateTable(table: 'talk_internalsignaling', columns: ['id', 'sender', 'recipient', 'message', 'timestamp'])]
#[CreateTable(table: 'talk_guestnames', columns: ['id', 'session_hash', 'display_name'])]
class Version11000Date20201209142525 extends SimpleMigrationStep {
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

		$changedSchema = false;
		if (!$schema->hasTable('talk_internalsignaling')) {
			$table = $schema->createTable('talk_internalsignaling');

			// Auto increment id
			$table->addColumn('id', \OCP\DB\Schema\ColumnType::Bigint, [
				'autoincrement' => true,
				'notnull' => true,
			]);

			$table->addColumn('sender', \OCP\DB\Schema\ColumnType::String, [
				'notnull' => true,
				'length' => 255,
			]);
			$table->addColumn('recipient', \OCP\DB\Schema\ColumnType::String, [
				'notnull' => true,
				'length' => 255,
			]);
			$table->addColumn('message', \OCP\DB\Schema\ColumnType::Text, [
				'notnull' => true,
			]);
			$table->addColumn('timestamp', \OCP\DB\Schema\ColumnType::Integer, [
				'notnull' => true,
				'length' => 11,
			]);

			$table->setPrimaryKey(['id']);
			$table->addIndex(['recipient', 'timestamp'], 'tis_recipient_time');

			$changedSchema = true;
		}

		if (!$schema->hasTable('talk_guestnames')) {
			$table = $schema->createTable('talk_guestnames');

			// Auto increment id
			$table->addColumn('id', \OCP\DB\Schema\ColumnType::Bigint, [
				'autoincrement' => true,
				'notnull' => true,
			]);

			$table->addColumn('session_hash', \OCP\DB\Schema\ColumnType::String, [
				'notnull' => false,
				'length' => 64,
			]);
			$table->addColumn('display_name', \OCP\DB\Schema\ColumnType::String, [
				'notnull' => false,
				'length' => 64,
				'default' => '',
			]);

			$table->setPrimaryKey(['id']);
			$table->addUniqueIndex(['session_hash'], 'tgn_session_hash');
			$changedSchema = true;
		}

		return $changedSchema ? $schema : null;
	}
}
