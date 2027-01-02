<?php

declare(strict_types=1);
/**
 * SPDX-FileCopyrightText: 2026 Nextcloud GmbH and Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\Talk\Migration;

use Closure;
use OCP\DB\ISchemaWrapper;
use OCP\DB\Schema\ColumnType as SchemaColumnType;
use OCP\Migration\Attributes\AddColumn;
use OCP\Migration\Attributes\ColumnType;
use OCP\Migration\IOutput;
use OCP\Migration\SimpleMigrationStep;
use Override;

/**
 * Avatars of mirrored Matrix rooms and their members
 */
#[AddColumn(table: 'talk_matrix_rooms', name: 'avatar_url', type: ColumnType::STRING)]
#[AddColumn(table: 'talk_matrix_members', name: 'avatar_url', type: ColumnType::STRING)]
class Version26000Date20261009140000 extends SimpleMigrationStep {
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
		foreach (['talk_matrix_rooms', 'talk_matrix_members'] as $tableName) {
			$table = $schema->getTable($tableName);
			if (!$table->hasColumn('avatar_url')) {
				$table->addColumn('avatar_url', SchemaColumnType::String, ['notnull' => false, 'length' => 255]);
				$changed = true;
			}
		}
		return $changed ? $schema : null;
	}
}
