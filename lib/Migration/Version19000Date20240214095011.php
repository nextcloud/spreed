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
 * Add inviter information to the invites for rendering them outside of notifications later
 */
#[AddColumn(table: 'talk_attendees', name: 'invited_cloud_id', type: ColumnType::STRING)]
#[AddColumn(table: 'talk_invitations', name: 'local_cloud_id', type: ColumnType::STRING)]
class Version19000Date20240214095011 extends SimpleMigrationStep {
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

		$changed = false;

		$table = $schema->getTable('talk_attendees');
		if (!$table->hasColumn('invited_cloud_id')) {
			$table->addColumn('invited_cloud_id', SchemaColumnType::String, [
				'notnull' => false,
				'length' => 255,
			]);
			$changed = true;
		}

		$table = $schema->getTable('talk_invitations');
		if (!$table->hasColumn('local_cloud_id')) {
			$table->addColumn('local_cloud_id', SchemaColumnType::String, [
				'notnull' => false,
				'length' => 255,
			]);
			$changed = true;
		}

		return $changed ? $schema : null;
	}
}
