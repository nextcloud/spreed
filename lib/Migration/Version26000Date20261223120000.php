<?php

declare(strict_types=1);
/**
 * SPDX-FileCopyrightText: 2026 Nextcloud GmbH and Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\Talk\Migration;

use Closure;
use OCP\DB\ISchemaWrapper;
use OCP\Migration\Attributes\ColumnType;
use OCP\Migration\Attributes\ModifyColumn;
use OCP\Migration\IOutput;
use OCP\Migration\SimpleMigrationStep;
use Override;

/**
 * The user a forwarded or backed up Megolm session belongs to is only known
 * once a message was decrypted with it.
 */
#[ModifyColumn(table: 'talk_matrix_megolm_in', name: 'sender', type: ColumnType::STRING, description: 'Nullable, not known yet for forwarded and backed up sessions')]
class Version26000Date20261223120000 extends SimpleMigrationStep {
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

		$column = $schema->getTable('talk_matrix_megolm_in')->getColumn('sender');
		if (!$column->getNotnull()) {
			return null;
		}
		$column->setNotnull(false);
		return $schema;
	}
}
