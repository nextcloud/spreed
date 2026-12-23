<?php

declare(strict_types=1);
/**
 * SPDX-FileCopyrightText: 2026 Nextcloud GmbH and Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\Talk\Tests\php\Matrix\Model;

use OCA\Talk\Matrix\Model\InboundGroupSession;
use OCA\Talk\Matrix\Model\InboundGroupSessionMapper;
use OCP\IDBConnection;
use OCP\Server;
use PHPUnit\Framework\Attributes\Group;
use Test\TestCase;

#[Group('DB')]
class InboundGroupSessionMapperTest extends TestCase {
	protected InboundGroupSessionMapper $mapper;
	protected string $accountId;

	protected function setUp(): void {
		parent::setUp();
		$this->mapper = new InboundGroupSessionMapper(Server::get(IDBConnection::class));
		$this->accountId = (string)random_int(1_000_000_000, 4_000_000_000);
	}

	protected function tearDown(): void {
		$this->mapper->deleteForAccount($this->accountId);
		parent::tearDown();
	}

	public function testSenderIsStoredOnceKnown(): void {
		$session = new InboundGroupSession();
		$session->setAccountId($this->accountId);
		$session->setRoomId('!room:example.org');
		$session->setSessionId('session');
		$session->setSenderKey('senderkey');
		$session->setClaimedEd25519('ed25519');
		$session->setPickle('pickle');
		$this->mapper->insert($session);

		$stored = $this->mapper->find($this->accountId, '!room:example.org', 'senderkey', 'session', 'ed25519');
		self::assertNotNull($stored);
		self::assertNull($stored->getSender());

		$stored->setSender('@bob:example.org');
		$this->mapper->update($stored);
		self::assertSame('@bob:example.org', $this->mapper->findBySessionId($this->accountId, '!room:example.org', 'session')[0]->getSender());
	}
}
