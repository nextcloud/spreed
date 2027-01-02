<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2024 Nextcloud GmbH and Nextcloud contributors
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

/**
 * Add creation datetime and meta-data columns to the proxy cache
 */
#[AddColumn(table: 'talk_proxy_messages', name: 'creation_datetime', type: ColumnType::DATETIME)]
#[AddColumn(table: 'talk_proxy_messages', name: 'meta_data', type: ColumnType::TEXT)]
class Version19000Date20240305115243 extends SimpleMigrationStep {
	/**
	 * @param IOutput $output
	 * @param Closure(): ISchemaWrapper $schemaClosure
	 * @param array $options
	 * @return null|ISchemaWrapper
	 */
	#[\Override]
	public function changeSchema(IOutput $output, Closure $schemaClosure, array $options): ?ISchemaWrapper {
		/** @var ISchemaWrapper $schema */
		$schema = $schemaClosure();

		$table = $schema->getTable('talk_proxy_messages');
		if (!$table->hasColumn('creation_datetime')) {
			$table->addColumn('creation_datetime', SchemaColumnType::Datetime, [
				'notnull' => false,
			]);
			$table->addColumn('meta_data', SchemaColumnType::Text, [
				'notnull' => false,
			]);

			return $schema;
		}

		return null;
	}
}
