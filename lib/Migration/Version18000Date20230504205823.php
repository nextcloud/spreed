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

#[CreateTable(
	table: 'talk_bots_server',
	columns: ['id', 'name', 'url', 'url_hash', 'description', 'secret', 'error_count', 'last_error_date', 'last_error_message', 'state'],
	description: 'bots installed on the server'
)]
#[CreateTable(
	table: 'talk_bots_conversation',
	columns: ['id', 'bot_id', 'token', 'state'],
	description: 'bots enabled in conversations'
)]
class Version18000Date20230504205823 extends SimpleMigrationStep {

	/**
	 * @param IOutput $output
	 * @param Closure(): ISchemaWrapper $schemaClosure
	 * @param array $options
	 * @return ?ISchemaWrapper
	 */
	#[\Override]
	public function changeSchema(IOutput $output, Closure $schemaClosure, array $options): ?ISchemaWrapper {
		/** @var ISchemaWrapper $schema */
		$schema = $schemaClosure();

		if (!$schema->hasTable('talk_bots_server')) {
			$table = $schema->createTable('talk_bots_server');
			$table->addColumn('id', \OCP\DB\Schema\ColumnType::Bigint, [
				'autoincrement' => true,
				'notnull' => true,
				'length' => 20,
			]);
			$table->addColumn('name', \OCP\DB\Schema\ColumnType::String, [
				'length' => 64,
			]);
			$table->addColumn('url', \OCP\DB\Schema\ColumnType::String, [
				'length' => 4000,
			]);
			$table->addColumn('url_hash', \OCP\DB\Schema\ColumnType::String, [
				'length' => 64,
			]);
			$table->addColumn('description', \OCP\DB\Schema\ColumnType::String, [
				'length' => 4000,
				'notnull' => false,
			]);
			$table->addColumn('secret', \OCP\DB\Schema\ColumnType::String, [
				'length' => 128,
			]);
			$table->addColumn('error_count', \OCP\DB\Schema\ColumnType::Bigint, [
				'default' => 0,
				'unsigned' => true,
			]);
			$table->addColumn('last_error_date', \OCP\DB\Schema\ColumnType::Datetime, [
				'notnull' => false,
			]);
			$table->addColumn('last_error_message', \OCP\DB\Schema\ColumnType::String, [
				'length' => 4000,
				'notnull' => false,
			]);
			$table->addColumn('state', \OCP\DB\Schema\ColumnType::Smallint, [
				'default' => 0,
				'notnull' => false,
				'unsigned' => true,
			]);

			$table->setPrimaryKey(['id']);
			$table->addIndex(['state'], 'talk_bots_server_state');
			$table->addUniqueIndex(['url_hash'], 'talk_bots_server_urlhash');
			$table->addUniqueIndex(['secret'], 'talk_bots_server_secret');

			$table = $schema->createTable('talk_bots_conversation');
			$table->addColumn('id', \OCP\DB\Schema\ColumnType::Bigint, [
				'autoincrement' => true,
				'notnull' => true,
				'length' => 20,
			]);
			$table->addColumn('bot_id', \OCP\DB\Schema\ColumnType::Bigint, [
				'default' => 0,
				'unsigned' => true,
			]);
			$table->addColumn('token', \OCP\DB\Schema\ColumnType::String, [
				'length' => 64,
				'notnull' => false,
			]);
			$table->addColumn('state', \OCP\DB\Schema\ColumnType::Smallint, [
				'default' => 0,
				'notnull' => false,
				'unsigned' => true,
			]);

			$table->setPrimaryKey(['id']);
			$table->addIndex(['token', 'state'], 'talk_bots_convo_token');
			//$table->addIndex(['bot_id'], 'talk_bots_convo_id'); Removed in Version20000Date20240717180417
			$table->addUniqueIndex(['bot_id', 'token'], 'talk_bots_convo_uniq');
			return $schema;
		}

		return null;
	}
}
