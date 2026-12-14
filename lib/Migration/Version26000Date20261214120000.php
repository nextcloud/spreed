<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 Nextcloud GmbH and Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\Talk\Migration;

use Closure;
use OCP\DB\ISchemaWrapper;
use OCP\DB\Types;
use OCP\Migration\Attributes\AddColumn;
use OCP\Migration\Attributes\ColumnType;
use OCP\Migration\IOutput;
use OCP\Migration\SimpleMigrationStep;
use Override;

/**
 * Room type and room summary of Matrix rooms, which incremental syncs only contain when they change
 */
#[AddColumn(table: 'talk_matrix_rooms', name: 'room_type', type: ColumnType::STRING, description: 'Type of m.room.create, rooms with a type are not mirrored')]
#[AddColumn(table: 'talk_matrix_rooms', name: 'heroes', type: ColumnType::TEXT, description: 'JSON list of the heroes of the room summary')]
#[AddColumn(table: 'talk_matrix_rooms', name: 'joined_member_count', type: ColumnType::INTEGER, description: 'Joined members of the room summary')]
#[AddColumn(table: 'talk_matrix_rooms', name: 'invited_member_count', type: ColumnType::INTEGER, description: 'Invited members of the room summary')]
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

		$table = $schema->getTable('talk_matrix_rooms');
		if ($table->hasColumn('room_type')) {
			return null;
		}
		$table->addColumn('room_type', Types::STRING, ['notnull' => false, 'length' => 255]);
		$table->addColumn('heroes', Types::TEXT, ['notnull' => false]);
		$table->addColumn('joined_member_count', Types::INTEGER, ['notnull' => false, 'unsigned' => true]);
		$table->addColumn('invited_member_count', Types::INTEGER, ['notnull' => false, 'unsigned' => true]);
		return $schema;
	}
}
