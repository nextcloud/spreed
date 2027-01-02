<?php

declare(strict_types=1);
/**
 * SPDX-FileCopyrightText: 2017 Nextcloud GmbH and Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\Talk\Migration;

use OCP\DB\ISchemaWrapper;
use OCP\DB\Schema\ColumnType;
use OCP\Migration\Attributes\CreateTable;
use OCP\Migration\IOutput;
use OCP\Migration\SimpleMigrationStep;

#[CreateTable(table: 'spreedme_messages', columns: ['id', 'sender', 'recipient', 'sessionId', 'object', 'timestamp'])]
#[CreateTable(table: 'spreedme_rooms', columns: ['id', 'name', 'token', 'type'])]
#[CreateTable(table: 'spreedme_room_participants', columns: ['userId', 'roomId', 'lastPing', 'sessionId'])]
class Version2000Date20170707093535 extends SimpleMigrationStep {
	/**
	 * @param IOutput $output
	 * @param \Closure $schemaClosure The `\Closure` returns a `ISchemaWrapper`
	 * @param array $options
	 * @return null|ISchemaWrapper
	 * @since 13.0.0
	 */
	#[\Override]
	public function changeSchema(IOutput $output, \Closure $schemaClosure, array $options): ?ISchemaWrapper {
		/** @var ISchemaWrapper $schema */
		$schema = $schemaClosure();

		if (!$schema->hasTable('spreedme_messages')) {
			$table = $schema->createTable('spreedme_messages');

			$table->addColumn('id', ColumnType::Integer, [
				'autoincrement' => true,
				'notnull' => true,
				'length' => 11,
			]);
			$table->addColumn('sender', ColumnType::String, [
				'notnull' => true,
				'length' => 255,
			]);
			$table->addColumn('recipient', ColumnType::String, [
				'notnull' => true,
				'length' => 255,
			]);
			$table->addColumn('sessionId', ColumnType::String, [
				'notnull' => true,
				'length' => 255,
			]);
			$table->addColumn('object', ColumnType::Text, [
				'notnull' => true,
			]);
			$table->addColumn('timestamp', ColumnType::Integer, [
				'notnull' => true,
				'length' => 11,
			]);

			$table->setPrimaryKey(['id']);
		}

		if (!$schema->hasTable('spreedme_rooms')) {
			$table = $schema->createTable('spreedme_rooms');

			$table->addColumn('id', ColumnType::Integer, [
				'autoincrement' => true,
				'notnull' => true,
				'length' => 11,
			]);
			$table->addColumn('name', ColumnType::String, [
				'notnull' => false,
				'length' => 255,
				'default' => '',
			]);
			$table->addColumn('token', ColumnType::String, [
				'notnull' => false,
				'length' => 32,
				'default' => '',
			]);
			$table->addColumn('type', ColumnType::Integer, [
				'notnull' => true,
				'length' => 11,
			]);

			$table->setPrimaryKey(['id']);
			// FIXME: Couldn't make it unique because the migration only ran afterwards on updates
			$table->addIndex(['token'], 'unique_token');
		}

		if (!$schema->hasTable('spreedme_room_participants')) {
			$table = $schema->createTable('spreedme_room_participants');

			$table->addColumn('userId', ColumnType::String, [
				'notnull' => false,
				'length' => 255,
			]);
			$table->addColumn('roomId', ColumnType::Integer, [
				'notnull' => true,
				'length' => 11,
			]);
			$table->addColumn('lastPing', ColumnType::Integer, [
				'notnull' => true,
				'length' => 11,
			]);
			$table->addColumn('sessionId', ColumnType::String, [
				'notnull' => true,
				'length' => 255,
			]);
		}

		return $schema;
	}
}
