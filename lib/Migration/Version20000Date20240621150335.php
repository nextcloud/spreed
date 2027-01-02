<?php

declare(strict_types=1);
/**
 * SPDX-FileCopyrightText: 2023 Nextcloud GmbH and Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\Talk\Migration;

use Closure;
use OCP\DB\ISchemaWrapper;
use OCP\DB\Schema\ColumnType;
use OCP\Migration\Attributes\CreateTable;
use OCP\Migration\IOutput;
use OCP\Migration\SimpleMigrationStep;

#[CreateTable(
	table: 'talk_bans',
	columns: ['id', 'moderator_actor_type', 'moderator_actor_id', 'moderator_displayname', 'banned_actor_type', 'banned_actor_id', 'banned_displayname', 'room_id', 'banned_time', 'internal_note'],
	description: 'bans of actors from conversations'
)]
class Version20000Date20240621150335 extends SimpleMigrationStep {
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

		if (!$schema->hasTable('talk_bans')) {
			$table = $schema->createTable('talk_bans');
			$table->addColumn('id', ColumnType::Bigint, [
				'autoincrement' => true,
				'notnull' => true,
				'length' => 20,
			]);
			$table->addColumn('moderator_actor_type', ColumnType::String, [
				'notnull' => true,
				'length' => 32,
			]);
			$table->addColumn('moderator_actor_id', ColumnType::String, [
				'notnull' => true,
				'length' => 255,
			]);
			$table->addColumn('moderator_displayname', ColumnType::String, [
				'notnull' => false,
				'length' => 255,
			]);
			$table->addColumn('banned_actor_type', ColumnType::String, [
				'notnull' => true,
				'length' => 32,
			]);
			$table->addColumn('banned_actor_id', ColumnType::String, [
				'notnull' => true,
				'length' => 255,
			]);
			$table->addColumn('banned_displayname', ColumnType::String, [
				'notnull' => false,
				'length' => 255,
			]);
			$table->addColumn('room_id', ColumnType::Bigint, [
				'unsigned' => true,
			]);
			$table->addColumn('banned_time', ColumnType::Datetime, [
				'notnull' => false,
			]);
			$table->addColumn('internal_note', ColumnType::Text, [
				'notnull' => false,
			]);

			$table->setPrimaryKey(['id']);
			//A user should not be banned from the same room more than once
			$table->addUniqueIndex(['banned_actor_type', 'banned_actor_id', 'room_id'], 'talk_room_bans');
			$table->addIndex(['room_id']);
			return $schema;
		}

		return null;
	}
}
