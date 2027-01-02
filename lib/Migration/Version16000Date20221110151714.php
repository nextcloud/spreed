<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2022 Nextcloud GmbH and Nextcloud contributors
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
 * Breakout rooms configuration
 */
#[AddColumn(table: 'talk_rooms', name: 'breakout_room_mode', type: ColumnType::INTEGER)]
#[AddColumn(table: 'talk_rooms', name: 'breakout_room_status', type: ColumnType::INTEGER)]
class Version16000Date20221110151714 extends SimpleMigrationStep {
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

		$table = $schema->getTable('talk_rooms');

		if (!$table->hasColumn('breakout_room_mode')) {
			$table->addColumn('breakout_room_mode', SchemaColumnType::Integer, [
				'default' => 0,
			]);
			$table->addColumn('breakout_room_status', SchemaColumnType::Integer, [
				'default' => 0,
			]);
			return $schema;
		}

		return null;
	}
}
