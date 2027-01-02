<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2025 Nextcloud GmbH and Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\Talk\Migration;

use Closure;
use OCP\DB\ISchemaWrapper;
use OCP\DB\Schema\ColumnType as SchemaColumnType;
use OCP\Migration\Attributes\AddColumn;
use OCP\Migration\Attributes\AddIndex;
use OCP\Migration\Attributes\ColumnType;
use OCP\Migration\Attributes\DropColumn;
use OCP\Migration\Attributes\IndexType;
use OCP\Migration\IOutput;
use OCP\Migration\SimpleMigrationStep;
use Override;

/**
 * Add the last activity (for sorting) and thread name for future feature to name a thread
 */
#[AddColumn(table: 'talk_threads', name: 'last_activity', type: ColumnType::DATETIME)]
#[AddColumn(table: 'talk_threads', name: 'name', type: ColumnType::STRING)]
#[AddIndex(table: 'talk_threads', type: IndexType::INDEX, description: 'index on last activity')]
#[DropColumn(table: 'talk_thread_attendees', name: 'last_read_message')]
#[DropColumn(table: 'talk_thread_attendees', name: 'last_mention_message')]
#[DropColumn(table: 'talk_thread_attendees', name: 'last_mention_direct')]
#[DropColumn(table: 'talk_thread_attendees', name: 'read_privacy')]
class Version22000Date20250710124258 extends SimpleMigrationStep {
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

		$table = $schema->getTable('talk_threads');
		if (!$table->hasColumn('last_activity')) {
			$table->addColumn('last_activity', SchemaColumnType::Datetime, [
				'notnull' => false,
			]);
			$table->addColumn('name', SchemaColumnType::String, [
				'notnull' => false,
				'length' => 255,
				'default' => '',
			]);

			$table->addIndex(['last_activity'], 'talkthread_lastactive');
		}

		$table = $schema->getTable('talk_thread_attendees');
		if ($table->hasColumn('last_read_message')) {
			$table->dropColumn('last_read_message');
		}
		if ($table->hasColumn('last_mention_message')) {
			$table->dropColumn('last_mention_message');
		}
		if ($table->hasColumn('last_mention_direct')) {
			$table->dropColumn('last_mention_direct');
		}
		if ($table->hasColumn('read_privacy')) {
			$table->dropColumn('read_privacy');
		}

		return $schema;
	}
}
