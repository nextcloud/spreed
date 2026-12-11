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
use OCP\Migration\Attributes\AddIndex;
use OCP\Migration\Attributes\ColumnType;
use OCP\Migration\Attributes\DropIndex;
use OCP\Migration\Attributes\IndexType;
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
/**
 * Megolm sessions are told apart by the device that created them and the
 * signing key they claim, and it is remembered whether a session and the messages decrypted with it are known
 * to come from that device. Olm sessions belong to the user of the other
 * device, the identity key alone does not tell because other users may
 * publish it too.
 */
#[AddColumn(table: 'talk_matrix_megolm_in', name: 'claimed_ed25519', type: ColumnType::STRING, description: 'Signing key of the device the session claims to come from')]
#[AddColumn(table: 'talk_matrix_megolm_in', name: 'authenticated', type: ColumnType::BOOLEAN, description: 'Whether the device sent the session itself over Olm')]
#[DropIndex(table: 'talk_matrix_megolm_in', type: IndexType::UNIQUE, description: 'Sessions were unique by their id')]
#[AddIndex(table: 'talk_matrix_megolm_in', type: IndexType::UNIQUE, description: 'Sessions are unique by their id, the device that created them and the signing key they claim')]
#[AddColumn(table: 'talk_matrix_events', name: 'megolm_sender_key', type: ColumnType::STRING, description: 'Device of the Megolm session the event was decrypted with')]
#[AddColumn(table: 'talk_matrix_events', name: 'authenticated', type: ColumnType::BOOLEAN, description: 'Whether the event was decrypted with an authenticated session')]
#[AddColumn(table: 'talk_matrix_olm_sessions', name: 'mxid', type: ColumnType::STRING, description: 'User of the other device')]
#[DropIndex(table: 'talk_matrix_olm_sessions', type: IndexType::UNIQUE, description: 'Sessions were unique by the identity key of the other device')]
#[AddIndex(table: 'talk_matrix_olm_sessions', type: IndexType::UNIQUE, description: 'Sessions are unique by the user and identity key of the other device')]
class Version26000Date20261207120000 extends SimpleMigrationStep {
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
			$table->addColumn('encryption_algorithm', Types::STRING, ['notnull' => false, 'length' => 255]);
		}

		$table = $schema->getTable('talk_matrix_accounts');
		if (!$table->hasColumn('master_key')) {
			$table->addColumn('master_key', Types::STRING, ['notnull' => false, 'length' => 64]);
		}

		$changed = false;

		$table = $schema->getTable('talk_matrix_megolm_in');
		if (!$table->hasColumn('authenticated')) {
			$table->addColumn('claimed_ed25519', Types::STRING, ['notnull' => false, 'length' => 64]);
			$table->addColumn('authenticated', Types::BOOLEAN, ['notnull' => false, 'default' => false]);

			$events = $schema->getTable('talk_matrix_events');
			$events->addColumn('megolm_sender_key', Types::STRING, ['notnull' => false, 'length' => 64]);
			$events->addColumn('authenticated', Types::BOOLEAN, ['notnull' => false, 'default' => false]);
			$changed = true;
		}
		if (!$table->hasIndex('tmmi_claimed_session')) {
			foreach (['tmmi_session', 'tmmi_sender_session'] as $index) {
				if ($table->hasIndex($index)) {
					$table->dropIndex($index);
				}
			}
			$table->addUniqueIndex(['account_id', 'room_id', 'sender_key', 'session_id', 'claimed_ed25519'], 'tmmi_claimed_session');
			$changed = true;
		}

		$table = $schema->getTable('talk_matrix_olm_sessions');
		if (!$table->hasColumn('mxid')) {
			$table->addColumn('mxid', Types::STRING, ['notnull' => false, 'length' => 255]);
			if ($table->hasIndex('tmos_session')) {
				$table->dropIndex('tmos_session');
			}
			$table->addUniqueIndex(['account_id', 'mxid', 'sender_key', 'session_id'], 'tmos_user_session');
			$changed = true;
		}

		return $changed ? $schema : null;
	}
}
