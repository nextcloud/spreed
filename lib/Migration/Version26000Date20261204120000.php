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
 * State of the full member list of mirrored Matrix rooms, which the lazy-loading sync does not deliver
 */
#[AddColumn(table: 'talk_matrix_rooms', name: 'members_fetched_at', type: ColumnType::BIGINT, description: 'Time of the last attempt to fetch the full member list')]
#[AddColumn(table: 'talk_matrix_rooms', name: 'members_outdated', type: ColumnType::BOOLEAN, description: 'Whether the member list has to be fetched again, e.g. after a gap in the sync')]
class Version26000Date20261204120000 extends SimpleMigrationStep {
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
		if ($table->hasColumn('members_fetched_at')) {
			return null;
		}
		$table->addColumn('members_fetched_at', SchemaColumnType::Bigint, ['notnull' => true, 'default' => 0, 'unsigned' => true, 'length' => 20]);
		// Existing rooms only know the lazy-loaded members, so they start outdated
		$table->addColumn('members_outdated', SchemaColumnType::Boolean, ['notnull' => false, 'default' => true]);
		return $schema;
	}
}
