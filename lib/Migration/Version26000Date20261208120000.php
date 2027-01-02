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
use OCP\Migration\Attributes\CreateTable;
use OCP\Migration\IOutput;
use OCP\Migration\SimpleMigrationStep;
use Override;

#[AddColumn(table: 'talk_rooms', name: 'guests_folder_id', type: ColumnType::BIGINT)]
#[AddColumn(table: 'talk_rooms', name: 'guests_folder_owner', type: ColumnType::STRING)]
#[CreateTable(
	table: 'talk_upload_links',
	columns: ['id', 'room_id', 'attendee_id', 'owner_id', 'share_id', 'folder_id', 'expires_at'],
	description: 'temporary upload links of participants without storage'
)]
class Version26000Date20261208120000 extends SimpleMigrationStep {
	/**
	 * @param IOutput $output
	 * @param Closure(): ISchemaWrapper $schemaClosure
	 * @param array $options
	 * @return null|ISchemaWrapper
	 */
	#[Override]
	public function changeSchema(IOutput $output, Closure $schemaClosure, array $options): ?ISchemaWrapper {
		$schema = $schemaClosure();

		$table = $schema->getTable('talk_rooms');
		if (!$table->hasColumn('guests_folder_id')) {
			$table->addColumn('guests_folder_id', \OCP\DB\Schema\ColumnType::Bigint, [
				'notnull' => true,
				'default' => 0,
			]);
		}
		if (!$table->hasColumn('guests_folder_owner')) {
			$table->addColumn('guests_folder_owner', \OCP\DB\Schema\ColumnType::String, [
				'notnull' => false,
				'length' => 64,
			]);
		}

		if (!$schema->hasTable('talk_upload_links')) {
			$table = $schema->createTable('talk_upload_links');
			$table->addColumn('id', \OCP\DB\Schema\ColumnType::Bigint, [
				'notnull' => true,
				'unsigned' => true,
				'length' => 20,
			]);
			$table->addColumn('room_id', \OCP\DB\Schema\ColumnType::Bigint, [
				'notnull' => true,
				'length' => 20,
			]);
			$table->addColumn('attendee_id', \OCP\DB\Schema\ColumnType::Bigint, [
				'notnull' => true,
				'length' => 20,
			]);
			$table->addColumn('owner_id', \OCP\DB\Schema\ColumnType::String, [
				'notnull' => true,
				'length' => 64,
			]);
			$table->addColumn('share_id', \OCP\DB\Schema\ColumnType::String, [
				'notnull' => true,
				'length' => 64,
			]);
			$table->addColumn('folder_id', \OCP\DB\Schema\ColumnType::Bigint, [
				'notnull' => true,
				'length' => 20,
			]);
			$table->addColumn('expires_at', \OCP\DB\Schema\ColumnType::Datetime, [
				'notnull' => true,
			]);
			$table->setPrimaryKey(['id']);
			$table->addUniqueIndex(['folder_id'], 'tul_folder');
			$table->addIndex(['room_id', 'attendee_id'], 'tul_room_attendee');
			$table->addIndex(['expires_at'], 'tul_expires');
		}

		return $schema;
	}
}
