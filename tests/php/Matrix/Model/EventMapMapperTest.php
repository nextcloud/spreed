<?php

declare(strict_types=1);
/**
 * SPDX-FileCopyrightText: 2026 Nextcloud GmbH and Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\Talk\Tests\php\Matrix\Model;

use OCA\Talk\Matrix\Model\EventMap;
use OCA\Talk\Matrix\Model\EventMapMapper;
use OCP\IDBConnection;
use OCP\Server;
use PHPUnit\Framework\Attributes\Group;
use Test\TestCase;

#[Group('DB')]
class EventMapMapperTest extends TestCase {
	protected EventMapMapper $mapper;
	protected string $matrixRoomId;
	protected string $otherRoomId;

	public function setUp(): void {
		parent::setUp();
		$this->mapper = new EventMapMapper(Server::get(IDBConnection::class));
		$this->matrixRoomId = (string)random_int(1_000_000_000, 4_000_000_000);
		$this->otherRoomId = (string)((int)$this->matrixRoomId + 1);
	}

	public function tearDown(): void {
		$this->mapper->deleteForRoom($this->matrixRoomId);
		$this->mapper->deleteForRoom($this->otherRoomId);
		parent::tearDown();
	}

	private function insert(?int $commentId, ?string $matrixRoomId = null, string $session = 'session', string $senderKey = 'bobkey', string $sender = '@bob:example.org', bool $authenticated = false): void {
		$eventMap = new EventMap();
		$eventMap->setMatrixRoomId($matrixRoomId ?? $this->matrixRoomId);
		$eventMap->setEventId('$' . bin2hex(random_bytes(8)));
		$eventMap->setEventType('m.room.message');
		$eventMap->setSender($sender);
		$eventMap->setOriginServerTs(1791460800000);
		$eventMap->setMegolmSession($session);
		$eventMap->setMegolmSenderKey($senderKey);
		$eventMap->setAuthenticated($authenticated);
		$eventMap->setCommentId($commentId);
		$this->mapper->insert($eventMap);
	}

	public function testOnlyUnauthenticatedMessagesOfTheSenderAreFound(): void {
		$this->insert(11);
		$this->insert(12);
		$this->insert(null);
		$this->insert(13, authenticated: true);
		$this->insert(14, matrixRoomId: $this->otherRoomId);
		$this->insert(15, session: 'other');
		$this->insert(16, senderKey: 'mallorykey');
		$this->insert(17, sender: '@mallory:example.org');

		$find = fn (): array => $this->mapper->findUnauthenticatedCommentIds($this->matrixRoomId, 'session', 'bobkey', '@bob:example.org');
		self::assertEqualsCanonicalizing([11, 12], $find());

		$this->mapper->markAuthenticated($this->matrixRoomId, 'session', 'bobkey', '@bob:example.org');
		self::assertSame([], $find());
	}
}
