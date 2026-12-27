<?php

declare(strict_types=1);
/**
 * SPDX-FileCopyrightText: 2020 Nextcloud GmbH and Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\Talk\Migration;

use Closure;
use Doctrine\DBAL\Platforms\PostgreSQLPlatform;
use OCP\DB\ISchemaWrapper;
use OCP\DB\Types;
use OCP\Migration\Attributes\AddColumn;
use OCP\Migration\Attributes\AddIndex;
use OCP\Migration\Attributes\ColumnType;
use OCP\Migration\Attributes\IndexType;
use OCP\Migration\IOutput;
use OCP\Migration\SimpleMigrationStep;

#[AddColumn(table: 'talk_attendees', name: 'read_privacy', type: ColumnType::SMALLINT)]
#[AddIndex(table: 'talk_attendees', type: IndexType::INDEX, description: 'not on PostgreSQL')]
class Version11000Date20201204110210 extends SimpleMigrationStep {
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

		if ($schema->hasTable('talk_attendees')) {
			$table = $schema->getTable('talk_attendees');
			if (!$table->hasColumn('read_privacy')) {
				$table->addColumn('read_privacy', Types::SMALLINT, [
					'notnull' => false,
					'default' => 0,
					'unsigned' => true,
				]);
				if (!$schema->getDatabasePlatform() instanceof PostgreSQLPlatform) {
					$table->addIndex(['room_id', 'actor_type', 'read_privacy', 'last_read_message'], 'ta_common_read');
				}
				return $schema;
			}
		}

		return null;
	}
}
