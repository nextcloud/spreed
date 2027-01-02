<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2025 Nextcloud GmbH and Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\Talk\Migration;

use Closure;
use OCP\DB\ISchemaWrapper;
use OCP\DB\Types;
use OCP\Migration\Attributes\AddColumn;
use OCP\Migration\Attributes\ColumnType;
use OCP\Migration\Attributes\CreateTable;
use OCP\Migration\IOutput;
use OCP\Migration\SimpleMigrationStep;
use Override;

#[CreateTable(
	table: 'talk_scheduled_msg',
	columns: ['id', 'room_id', 'actor_id', 'actor_type', 'message', 'message_type', 'meta_data', 'thread_id', 'parent_id', 'send_at'],
	description: 'scheduled chat messages'
)]
#[AddColumn(table: 'talk_attendees', name: 'has_scheduled_messages', type: ColumnType::BOOLEAN)]
class Version23000Date20251105125333 extends SimpleMigrationStep {
	/**
	 * @param IOutput $output
	 * @param Closure(): ISchemaWrapper $schemaClosure
	 * @param array $options
	 * @return null|ISchemaWrapper
	 */
	#[Override]
	public function changeSchema(IOutput $output, Closure $schemaClosure, array $options): ?ISchemaWrapper {
		$schema = $schemaClosure();
		if (!$schema->hasTable('talk_scheduled_msg')) {
			$table = $schema->createTable('talk_scheduled_msg');
			$table->addColumn('id', \OCP\DB\Schema\ColumnType::Bigint, [
				'notnull' => true,
				'unsigned' => true,
				'length' => 20
			]);
			$table->addColumn('room_id', \OCP\DB\Schema\ColumnType::Bigint, [
				'notnull' => true,
				'length' => 20,
			]);
			$table->addColumn('actor_id', \OCP\DB\Schema\ColumnType::String, [
				'notnull' => true,
				'length' => 64,
			]);
			$table->addColumn('actor_type', \OCP\DB\Schema\ColumnType::String, [
				'notnull' => true,
				'length' => 64,
			]);
			$table->addColumn('message', \OCP\DB\Schema\ColumnType::Text, [
				'notnull' => false,
				'default' => '',
			]);
			$table->addColumn('message_type', \OCP\DB\Schema\ColumnType::String, [
				'notnull' => true,
				'length' => 64,
			]);
			$table->addColumn('meta_data', \OCP\DB\Schema\ColumnType::Text, [
				'notnull' => false,
			]);
			$table->addColumn('thread_id', \OCP\DB\Schema\ColumnType::Bigint, [
				'notnull' => true,
				'default' => 0,
			]);
			$table->addColumn('parent_id', \OCP\DB\Schema\ColumnType::Bigint, [
				'notnull' => false,
				'default' => null,
			]);
			/** Removed in @see Version23000Date20260107162758 */
			// $table->addColumn('created_at', Types::DATETIME, [
			// 'notnull' => false,
			// 'default' => null,
			// ]);
			$table->addColumn('send_at', \OCP\DB\Schema\ColumnType::Datetime, [
				'notnull' => false,
				'default' => null,
			]);
			$table->setPrimaryKey(['id']);
			$table->addIndex(['room_id'], 'tt_room_sched');
			$table->addIndex(['room_id', 'actor_type', 'actor_id'], 'tt_actor_room_sched');
			$table->addIndex(['send_at'], 'tt_send_at_sched');
		}

		$table = $schema->getTable('talk_attendees');
		if (!$table->hasColumn('has_scheduled_messages')) {
			$table->addColumn('has_scheduled_messages', \OCP\DB\Schema\ColumnType::Boolean, [
				'notnull' => true,
				'default' => false,
			]);
		}

		return $schema;
	}
}
