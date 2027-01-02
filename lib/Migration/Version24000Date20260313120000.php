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

#[CreateTable(table: 'talk_conversation_tags', columns: ['id', 'user_id', 'name', 'sort_order', 'collapsed', 'type'], description: 'user defined conversation tags')]
#[AddColumn(table: 'talk_attendees', name: 'tag_ids', type: ColumnType::TEXT)]
class Version24000Date20260313120000 extends SimpleMigrationStep {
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

		if (!$schema->hasTable('talk_conversation_tags')) {
			$table = $schema->createTable('talk_conversation_tags');
			$table->addColumn('id', \OCP\DB\Schema\ColumnType::Bigint, [
				'notnull' => true,
				'unsigned' => true,
				'length' => 20,
			]);
			$table->addColumn('user_id', \OCP\DB\Schema\ColumnType::String, [
				'notnull' => true,
				'length' => 64,
			]);
			$table->addColumn('name', \OCP\DB\Schema\ColumnType::String, [
				'notnull' => true,
				'length' => 255,
			]);
			$table->addColumn('sort_order', \OCP\DB\Schema\ColumnType::Integer, [
				'notnull' => true,
				'default' => 0,
			]);
			$table->addColumn('collapsed', \OCP\DB\Schema\ColumnType::Boolean, [
				'notnull' => false,
				'default' => 0,
			]);
			$table->addColumn('type', \OCP\DB\Schema\ColumnType::String, [
				'notnull' => true,
				'length' => 16,
				'default' => 'custom',
			]);
			$table->setPrimaryKey(['id']);
			$table->addIndex(['user_id'], 'tct_user_id');
			// Uniqueness guards:
			//  - For built-ins (type in favorites/other), name equals the type → a second
			//    insert of the same built-in for the same user collides here.
			//  - For custom tags, prevents a user from creating two tags with the same name.
			$table->addUniqueIndex(['user_id', 'type', 'name'], 'tct_user_type_name');
		}

		$attendeesTable = $schema->getTable('talk_attendees');
		if (!$attendeesTable->hasColumn('tag_ids')) {
			$attendeesTable->addColumn('tag_ids', \OCP\DB\Schema\ColumnType::Text, [
				'notnull' => false,
				'default' => null,
			]);
		}

		return $schema;
	}
}
