<?php

declare(strict_types=1);
/**
 * SPDX-FileCopyrightText: 2026 Nextcloud GmbH and Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\Talk\Migration;

use Closure;
use OCA\Talk\Matrix\Model\AccountMapper;
use OCA\Talk\Matrix\Service\AccountService;
use OCP\DB\ISchemaWrapper;
use OCP\IDBConnection;
use OCP\Migration\Attributes\AddIndex;
use OCP\Migration\Attributes\DropIndex;
use OCP\Migration\Attributes\IndexType;
use OCP\Migration\IOutput;
use OCP\Migration\SimpleMigrationStep;
use Override;

/**
 * A Matrix user can only be linked by one user.
 */
#[AddIndex(table: 'talk_matrix_accounts', type: IndexType::UNIQUE, description: 'A Matrix user is linked by one user only')]
#[DropIndex(table: 'talk_matrix_accounts', type: IndexType::INDEX, description: 'Covered by the new unique index')]
class Version26000Date20261201130000 extends SimpleMigrationStep {
	public function __construct(
		protected IDBConnection $connection,
		protected AccountMapper $accountMapper,
		protected AccountService $accountService,
	) {
	}

	/**
	 * @param IOutput $output
	 * @param Closure(): ISchemaWrapper $schemaClosure
	 * @param array $options
	 */
	#[Override]
	public function preSchemaChange(IOutput $output, Closure $schemaClosure, array $options): void {
		/** @var ISchemaWrapper $schema */
		$schema = $schemaClosure();
		if (!$schema->hasTable('talk_matrix_accounts') || $schema->getTable('talk_matrix_accounts')->hasIndex('tma_mxid_unique')) {
			return;
		}

		$query = $this->connection->getQueryBuilder();
		$query->select('id', 'mxid')
			->from('talk_matrix_accounts')
			->orderBy('id', 'ASC');
		$result = $query->executeQuery();
		$seen = [];
		$duplicates = [];
		while ($row = $result->fetch()) {
			if (isset($seen[$row['mxid']])) {
				$duplicates[] = (string)$row['id'];
			}
			$seen[$row['mxid']] = true;
		}
		$result->closeCursor();

		foreach ($duplicates as $id) {
			$this->accountService->unlink($this->accountMapper->getById($id));
		}
	}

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

		$table = $schema->getTable('talk_matrix_accounts');
		if ($table->hasIndex('tma_mxid_unique')) {
			return null;
		}
		if ($table->hasIndex('tma_mxid')) {
			$table->dropIndex('tma_mxid');
		}
		$table->addUniqueIndex(['mxid'], 'tma_mxid_unique');
		return $schema;
	}
}
