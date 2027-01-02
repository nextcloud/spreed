<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 Nextcloud GmbH and Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\Talk\Migration;

use Closure;
use OCP\DB\ISchemaWrapper;
use OCP\Migration\Attributes\AddColumn;
use OCP\Migration\Attributes\ColumnType;
use OCP\Migration\IOutput;
use OCP\Migration\SimpleMigrationStep;
use Override;

/**
 * Room type and room summary of Matrix rooms, which incremental syncs only
 * contain when they change, encrypted rooms held back until the device is
 * verified, the rooms that failed to sync, which are synced again on their
 * own, and the time of events, which encrypted events waiting for their key
 * need to order late edits
 */
#[AddColumn(table: 'talk_matrix_rooms', name: 'room_type', type: ColumnType::STRING, description: 'Type of m.room.create, rooms with a type are not mirrored')]
#[AddColumn(table: 'talk_matrix_rooms', name: 'heroes', type: ColumnType::TEXT, description: 'JSON list of the heroes of the room summary')]
#[AddColumn(table: 'talk_matrix_rooms', name: 'joined_member_count', type: ColumnType::INTEGER, description: 'Joined members of the room summary')]
#[AddColumn(table: 'talk_matrix_rooms', name: 'invited_member_count', type: ColumnType::INTEGER, description: 'Invited members of the room summary')]
#[AddColumn(table: 'talk_matrix_rooms', name: 'held_back', type: ColumnType::BOOLEAN, description: 'Whether the encrypted room is only mirrored once the device is verified')]
#[AddColumn(table: 'talk_matrix_events', name: 'origin_server_ts', type: ColumnType::BIGINT, description: 'Time of the event on the homeserver in milliseconds')]
#[AddColumn(table: 'talk_matrix_accounts', name: 'failed_rooms', type: ColumnType::TEXT, description: 'JSON map of Matrix rooms to sync again, with attempts and time of the next retry')]
class Version26000Date20261214120000 extends SimpleMigrationStep {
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

		$changed = false;
		$table = $schema->getTable('talk_matrix_rooms');
		if (!$table->hasColumn('room_type')) {
			$table->addColumn('room_type', \OCP\DB\Schema\ColumnType::String, ['notnull' => false, 'length' => 255]);
			$table->addColumn('heroes', \OCP\DB\Schema\ColumnType::Text, ['notnull' => false]);
			$table->addColumn('joined_member_count', \OCP\DB\Schema\ColumnType::Integer, ['notnull' => false, 'unsigned' => true]);
			$table->addColumn('invited_member_count', \OCP\DB\Schema\ColumnType::Integer, ['notnull' => false, 'unsigned' => true]);
			$changed = true;
		}
		if (!$table->hasColumn('held_back')) {
			$table->addColumn('held_back', \OCP\DB\Schema\ColumnType::Boolean, ['notnull' => false, 'default' => false]);
			$changed = true;
		}

		$table = $schema->getTable('talk_matrix_accounts');
		if (!$table->hasColumn('failed_rooms')) {
			$table->addColumn('failed_rooms', \OCP\DB\Schema\ColumnType::Text, ['notnull' => false]);
			$changed = true;
		}
		$table = $schema->getTable('talk_matrix_events');
		if (!$table->hasColumn('origin_server_ts')) {
			$table->addColumn('origin_server_ts', \OCP\DB\Schema\ColumnType::Bigint, ['notnull' => true, 'default' => 0, 'unsigned' => true]);
			$changed = true;
		}
		return $changed ? $schema : null;
	}
}
