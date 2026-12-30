<?php

declare(strict_types=1);
/**
 * SPDX-FileCopyrightText: 2026 Nextcloud GmbH and Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\Talk\Tests\php\Listener;

use OCA\Talk\Listener\AddMissingIndicesListener;
use OCP\DB\Events\AddMissingIndicesEvent;
use OCP\IDBConnection;
use PHPUnit\Framework\Attributes\DataProvider;
use Test\TestCase;

class AddMissingIndicesListenerTest extends TestCase {
	public static function dataCommonReadIndex(): array {
		return [
			[IDBConnection::PLATFORM_MYSQL, true],
			[IDBConnection::PLATFORM_ORACLE, true],
			[IDBConnection::PLATFORM_SQLITE, true],
			[IDBConnection::PLATFORM_POSTGRES, false],
		];
	}

	#[DataProvider('dataCommonReadIndex')]
	public function testCommonReadIndex(string $platform, bool $expected): void {
		$connection = $this->createMock(IDBConnection::class);
		$connection->method('getDatabaseProvider')
			->willReturn($platform);

		$event = new AddMissingIndicesEvent();
		(new AddMissingIndicesListener($connection))->handle($event);

		$indexNames = array_column($event->getMissingIndices(), 'indexName');
		self::assertContains('tr_room_object', $indexNames);
		self::assertSame($expected, in_array('ta_common_read', $indexNames, true));
	}
}
