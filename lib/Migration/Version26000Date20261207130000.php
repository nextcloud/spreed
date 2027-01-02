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
 * Encrypted Matrix rooms remember their encryption algorithm, so nothing is
 * sent to rooms with an algorithm that Talk does not support
 */
#[AddColumn(table: 'talk_matrix_rooms', name: 'encryption_algorithm', type: ColumnType::STRING, description: 'Algorithm of m.room.encryption')]
/**
 * The master cross-signing key of a linked account is pinned when another
 * device of the user verified it, the verification status trusts no other
 * master key
 */
#[AddColumn(table: 'talk_matrix_accounts', name: 'master_key', type: ColumnType::STRING, description: 'Public master cross-signing key, verified with another device of the user')]
class Version26000Date20261207130000 extends SimpleMigrationStep {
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
		if (!$table->hasColumn('encryption_algorithm')) {
			$table->addColumn('encryption_algorithm', SchemaColumnType::String, ['notnull' => false, 'length' => 255]);
		}

		$table = $schema->getTable('talk_matrix_accounts');
		if (!$table->hasColumn('master_key')) {
			$table->addColumn('master_key', SchemaColumnType::String, ['notnull' => false, 'length' => 64]);
		}

		return $schema;
	}
}
