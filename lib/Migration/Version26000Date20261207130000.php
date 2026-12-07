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
 * Encrypted Matrix rooms remember their encryption algorithm, so nothing is
 * sent to rooms with an algorithm that Talk does not support
 */
#[AddColumn(table: 'talk_matrix_rooms', name: 'encryption_algorithm', type: ColumnType::STRING, description: 'Algorithm of m.room.encryption')]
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
		if ($table->hasColumn('encryption_algorithm')) {
			return null;
		}
		$table->addColumn('encryption_algorithm', Types::STRING, ['notnull' => false, 'length' => 255]);
		return $schema;
	}
}
