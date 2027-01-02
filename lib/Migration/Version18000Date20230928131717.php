<?php

declare(strict_types=1);
/**
 * SPDX-FileCopyrightText: 2023 Nextcloud GmbH and Nextcloud contributors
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

#[AddColumn(table: 'talk_attendees', name: 'phone_number', type: ColumnType::STRING)]
#[AddColumn(table: 'talk_attendees', name: 'call_id', type: ColumnType::STRING)]
class Version18000Date20230928131717 extends SimpleMigrationStep {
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

		$table = $schema->getTable('talk_attendees');
		if (!$table->hasColumn('phone_number')) {
			$table->addColumn('phone_number', SchemaColumnType::String, [
				'notnull' => false,
				'default' => '',
				'length' => 255,
			]);
			$table->addColumn('call_id', SchemaColumnType::String, [
				'notnull' => false,
				'default' => '',
				'length' => 255,
			]);
			return $schema;
		}
		return null;
	}
}
