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

	public function setUp(): void {
		parent::setUp();
		$this->mapper = new EventMapMapper(Server::get(IDBConnection::class));
		$this->matrixRoomId = (string)random_int(1_000_000_000, 9_000_000_000);
	}

	public function tearDown(): void {
		$this->mapper->deleteForRoom($this->matrixRoomId);
		$this->mapper->deleteForRoom($this->matrixRoomId . '1');
		parent::tearDown();
	}

	protected function event(string $eventId, int $commentId, ?string $session, bool $authenticated, ?string $ciphertext = null, ?string $matrixRoomId = null): void {
		$eventMap = new EventMap();
		$eventMap->setMatrixRoomId($matrixRoomId ?? $this->matrixRoomId);
		$eventMap->setEventId($eventId);
		$eventMap->setEventType('m.room.message');
		$eventMap->setSender('@bob:example.org');
		$eventMap->setCommentId($commentId);
		$eventMap->setMegolmSession($session);
		$eventMap->setAuthenticated($authenticated);
		$eventMap->setCiphertext($ciphertext);
		$this->mapper->insert($eventMap);
	}

	public function testAuthenticatedByCommentIds(): void {
		$this->event('$confirmed', 11, 'session', true);
		$this->event('$forwarded', 12, 'session', false);
		$this->event('$plain', 13, null, false);
		$this->event('$waiting', 14, 'session', false, '{}');
		// A message can show several events, e.g. a file with its caption
		$this->event('$part1', 15, 'session', true);
		$this->event('$part2', 15, 'session', false);
		$this->event('$other', 16, 'session', false, null, $this->matrixRoomId . '1');

		$result = $this->mapper->getAuthenticatedByCommentIds($this->matrixRoomId, [11, 12, 13, 14, 15, 16, 17]);
		ksort($result);

		self::assertSame([11 => true, 12 => false, 15 => false], $result);
	}
}
