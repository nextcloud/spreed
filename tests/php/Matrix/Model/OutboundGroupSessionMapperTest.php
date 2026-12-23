<?php

declare(strict_types=1);
/**
 * SPDX-FileCopyrightText: 2026 Nextcloud GmbH and Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\Talk\Tests\php\Matrix\Model;

use OCA\Talk\Matrix\Model\OutboundGroupSession;
use OCA\Talk\Matrix\Model\OutboundGroupSessionMapper;
use OCP\IDBConnection;
use OCP\Server;
use PHPUnit\Framework\Attributes\Group;
use Test\TestCase;

#[Group('DB')]
class OutboundGroupSessionMapperTest extends TestCase {
	protected OutboundGroupSessionMapper $mapper;
	protected string $accountId;

	protected function setUp(): void {
		parent::setUp();
		$this->mapper = new OutboundGroupSessionMapper(Server::get(IDBConnection::class));
		$this->accountId = (string)random_int(1_000_000_000, 4_000_000_000);
	}

	protected function tearDown(): void {
		$this->mapper->deleteForAccount($this->accountId);
		parent::tearDown();
	}

	public function testSessionThatIsNotShared(): void {
		$session = new OutboundGroupSession();
		$session->setAccountId($this->accountId);
		$session->setRoomId('!room:example.org');
		$session->setPickle('pickle');
		$session->setSharedWith('[]');
		$this->mapper->insert($session);

		self::assertSame('[]', $this->mapper->find($this->accountId, '!room:example.org')?->getSharedWith());
	}
}
