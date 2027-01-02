<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2025 Nextcloud GmbH and Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\Talk\Migration;

use Closure;
use OCA\Talk\Participant;
use OCP\DB\ISchemaWrapper;
use OCP\Migration\Attributes\AddColumn;
use OCP\Migration\Attributes\ColumnType;
use OCP\Migration\Attributes\CreateTable;
use OCP\Migration\IOutput;
use OCP\Migration\SimpleMigrationStep;
use Override;

#[CreateTable(table: 'talk_threads', columns: ['id', 'room_id', 'last_message_id', 'num_replies'])]
#[CreateTable(
	table: 'talk_thread_attendees',
	columns: ['id', 'room_id', 'thread_id', 'attendee_id', 'actor_type', 'actor_id', 'notification_level', 'last_read_message', 'last_mention_message', 'last_mention_direct', 'read_privacy']
)]
#[AddColumn(table: 'talk_attendees', name: 'has_unread_threads', type: ColumnType::BOOLEAN)]
#[AddColumn(table: 'talk_attendees', name: 'has_unread_thread_mentions', type: ColumnType::BOOLEAN)]
#[AddColumn(table: 'talk_attendees', name: 'has_unread_thread_directs', type: ColumnType::BOOLEAN)]
class Version22000Date20250623142327 extends SimpleMigrationStep {
	/**
	 * @param IOutput $output
	 * @param Closure(): ISchemaWrapper $schemaClosure
	 * @param array $options
	 * @return null|ISchemaWrapper
	 */
	#[Override]
	public function changeSchema(IOutput $output, Closure $schemaClosure, array $options): ?ISchemaWrapper {
		/** @var ISchemaWrapper $schema */
		$schema = $schemaClosure();

		if ($schema->hasTable('talk_threads')) {
			return null;
		}

		$table = $schema->createTable('talk_threads');
		$table->addColumn('id', \OCP\DB\Schema\ColumnType::Bigint, [
			'notnull' => true,
			'length' => 20,
		]);
		$table->addColumn('room_id', \OCP\DB\Schema\ColumnType::Bigint, [
			'notnull' => true,
			'length' => 20,
		]);
		$table->addColumn('last_message_id', \OCP\DB\Schema\ColumnType::Bigint, [
			'default' => 0,
			'length' => 20,
		]);
		$table->addColumn('num_replies', \OCP\DB\Schema\ColumnType::Bigint, [
			'default' => 0,
			'length' => 20,
		]);

		$table->setPrimaryKey(['id']);
		$table->addIndex(['room_id'], 'tt_room_threads');

		$table = $schema->createTable('talk_thread_attendees');
		$table->addColumn('id', \OCP\DB\Schema\ColumnType::Bigint, [
			'autoincrement' => true,
			'notnull' => true,
			'length' => 20,
		]);
		$table->addColumn('room_id', \OCP\DB\Schema\ColumnType::Bigint, [
			'notnull' => true,
			'length' => 20,
		]);
		$table->addColumn('thread_id', \OCP\DB\Schema\ColumnType::Bigint, [
			'notnull' => true,
			'length' => 20,
		]);
		$table->addColumn('attendee_id', \OCP\DB\Schema\ColumnType::Bigint, [
			'notnull' => true,
			'length' => 20,
		]);
		$table->addColumn('actor_type', \OCP\DB\Schema\ColumnType::String, [
			'notnull' => true,
			'length' => 255,
		]);
		$table->addColumn('actor_id', \OCP\DB\Schema\ColumnType::String, [
			'notnull' => true,
			'length' => 255,
		]);
		$table->addColumn('notification_level', \OCP\DB\Schema\ColumnType::Integer, [
			'notnull' => false,
			'default' => Participant::NOTIFY_DEFAULT,
		]);
		$table->addColumn('last_read_message', \OCP\DB\Schema\ColumnType::Bigint, [
			'notnull' => false,
			'default' => 0,
		]);
		$table->addColumn('last_mention_message', \OCP\DB\Schema\ColumnType::Bigint, [
			'notnull' => false,
			'default' => 0,
		]);
		$table->addColumn('last_mention_direct', \OCP\DB\Schema\ColumnType::Bigint, [
			'notnull' => false,
			'default' => 0,
		]);
		$table->addColumn('read_privacy', \OCP\DB\Schema\ColumnType::Smallint, [
			'notnull' => false,
			'default' => 0,
			'unsigned' => true,
		]);

		$table->setPrimaryKey(['id']);
		/** Replaced by @see Version22001Date20250927174738 */
		// $table->addUniqueIndex(['thread_id', 'actor_type', 'actor_id'], 'tta_thread_attendee');
		$table->addIndex(['room_id', 'actor_type', 'actor_id'], 'tta_room_attendee');

		$table = $schema->getTable('talk_attendees');
		if (!$table->hasColumn('has_unread_threads')) {
			$table->addColumn('has_unread_threads', \OCP\DB\Schema\ColumnType::Boolean, [
				'default' => 0,
				'notnull' => false,
			]);
		}
		if (!$table->hasColumn('has_unread_thread_mentions')) {
			$table->addColumn('has_unread_thread_mentions', \OCP\DB\Schema\ColumnType::Boolean, [
				'default' => 0,
				'notnull' => false,
			]);
		}
		if (!$table->hasColumn('has_unread_thread_directs')) {
			$table->addColumn('has_unread_thread_directs', \OCP\DB\Schema\ColumnType::Boolean, [
				'default' => 0,
				'notnull' => false,
			]);
		}

		return $schema;
	}
}
