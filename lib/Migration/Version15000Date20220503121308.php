<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2022 Nextcloud GmbH and Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\Talk\Migration;

use Closure;
use OCP\DB\ISchemaWrapper;
use OCP\Migration\Attributes\CreateTable;
use OCP\Migration\IOutput;
use OCP\Migration\SimpleMigrationStep;

#[CreateTable(
	table: 'talk_polls',
	columns: ['id', 'room_id', 'question', 'options', 'votes', 'num_voters', 'actor_type', 'actor_id', 'display_name', 'status', 'result_mode', 'max_votes'],
	description: 'polls in conversations'
)]
#[CreateTable(
	table: 'talk_poll_votes',
	columns: ['id', 'poll_id', 'room_id', 'actor_type', 'actor_id', 'display_name', 'option_id'],
	description: 'votes of polls'
)]
class Version15000Date20220503121308 extends SimpleMigrationStep {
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

		if (!$schema->hasTable('talk_polls')) {
			$table = $schema->createTable('talk_polls');

			$table->addColumn('id', \OCP\DB\Schema\ColumnType::Bigint, [
				'autoincrement' => true,
				'notnull' => true,
				'length' => 20,
			]);
			$table->addColumn('room_id', \OCP\DB\Schema\ColumnType::Bigint, [
				'notnull' => true,
				'length' => 20,
			]);
			$table->addColumn('question', \OCP\DB\Schema\ColumnType::Text, [
				'notnull' => false,
				'length' => null,
			]);
			$table->addColumn('options', \OCP\DB\Schema\ColumnType::Text, [
				'notnull' => false,
				'length' => null,
			]);
			$table->addColumn('votes', \OCP\DB\Schema\ColumnType::Text, [
				'notnull' => false,
				'length' => null,
			]);
			$table->addColumn('num_voters', \OCP\DB\Schema\ColumnType::Bigint, [
				'notnull' => false,
				'length' => 20,
				'default' => 0,
			]);
			$table->addColumn('actor_type', \OCP\DB\Schema\ColumnType::String, [
				'notnull' => true,
				'length' => 64,
			]);
			$table->addColumn('actor_id', \OCP\DB\Schema\ColumnType::String, [
				'notnull' => true,
				'length' => 64,
			]);
			$table->addColumn('display_name', \OCP\DB\Schema\ColumnType::String, [
				'notnull' => false,
				'length' => 255,
			]);
			$table->addColumn('status', \OCP\DB\Schema\ColumnType::Smallint, [
				'notnull' => false,
				'default' => 0,
			]);
			$table->addColumn('result_mode', \OCP\DB\Schema\ColumnType::Smallint, [
				'notnull' => false,
				'default' => 0,
			]);
			$table->addColumn('max_votes', \OCP\DB\Schema\ColumnType::Integer, [
				'notnull' => true,
				'default' => 0,
			]);

			$table->setPrimaryKey(['id']);
			$table->addIndex(['room_id'], 'talk_poll_room');
		}

		if (!$schema->hasTable('talk_poll_votes')) {
			$table = $schema->createTable('talk_poll_votes');

			$table->addColumn('id', \OCP\DB\Schema\ColumnType::Bigint, [
				'autoincrement' => true,
				'notnull' => true,
				'length' => 20,
			]);
			$table->addColumn('poll_id', \OCP\DB\Schema\ColumnType::Bigint, [
				'notnull' => true,
				'length' => 20,
			]);
			$table->addColumn('room_id', \OCP\DB\Schema\ColumnType::Bigint, [
				'notnull' => true,
				'length' => 20,
			]);
			$table->addColumn('actor_type', \OCP\DB\Schema\ColumnType::String, [
				'notnull' => true,
				'length' => 64,
			]);
			$table->addColumn('actor_id', \OCP\DB\Schema\ColumnType::String, [
				'notnull' => true,
				'length' => 64,
			]);
			$table->addColumn('display_name', \OCP\DB\Schema\ColumnType::String, [
				'notnull' => false,
				'length' => 255,
			]);
			$table->addColumn('option_id', \OCP\DB\Schema\ColumnType::Integer, [
				'notnull' => true,
				'length' => 6,
			]);

			$table->setPrimaryKey(['id']);
			$table->addIndex(['poll_id', 'actor_type', 'actor_id'], 'talk_poll_vote');
			$table->addIndex(['room_id'], 'talk_vote_room');
		}

		return $schema;
	}
}
