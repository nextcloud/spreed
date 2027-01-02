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

/**
 * Auto-generated migration step: Please modify to your needs!
 */
#[CreateTable(
	table: 'talk_invitations',
	columns: ['id', 'user_id', 'state', 'local_room_id', 'access_token', 'remote_server_url', 'remote_token', 'remote_attendee_id'],
	description: 'federation invitations'
)]
class Version18000Date20231024141627 extends SimpleMigrationStep {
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

		if (!$schema->hasTable('talk_invitations')) {
			$table = $schema->createTable('talk_invitations');
			$table->addColumn('id', \OCP\DB\Schema\ColumnType::Bigint, [
				'autoincrement' => true,
				'notnull' => true,
			]);
			$table->addColumn('user_id', \OCP\DB\Schema\ColumnType::String, [
				'notnull' => true,
				'length' => 255,
			]);
			$table->addColumn('state', \OCP\DB\Schema\ColumnType::Smallint, [
				'default' => 0,
				'unsigned' => true,
			]);
			$table->addColumn('local_room_id', \OCP\DB\Schema\ColumnType::Bigint, [
				'notnull' => true,
				'unsigned' => true,
			]);
			$table->addColumn('access_token', \OCP\DB\Schema\ColumnType::String, [
				'notnull' => true,
				'length' => 64,
			]);
			$table->addColumn('remote_server_url', \OCP\DB\Schema\ColumnType::String, [
				'notnull' => true,
				'length' => 512,
			]);
			$table->addColumn('remote_token', \OCP\DB\Schema\ColumnType::String, [
				'notnull' => true,
				'length' => 32,
			]);
			$table->addColumn('remote_attendee_id', \OCP\DB\Schema\ColumnType::Bigint, [
				'notnull' => true,
				'unsigned' => true,
			]);

			$table->setPrimaryKey(['id']);

			$table->addIndex(['local_room_id'], 'talk_fedinv_lri');
			$table->addUniqueIndex(['remote_server_url', 'remote_attendee_id'], 'talk_fedinv_remote');
			return $schema;
		}
		return null;
	}
}
