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

	private function addEvent(string $matrixRoomId, ?int $commentId, ?string $mediaKeys): EventMap {
		$eventMap = new EventMap();
		$eventMap->setMatrixRoomId($matrixRoomId);
		$eventMap->setEventId('$' . bin2hex(random_bytes(16)));
		$eventMap->setEventType('m.room.message');
		$eventMap->setSender('@bob:example.org');
		$eventMap->setCommentId($commentId);
		$eventMap->setMediaKeys($mediaKeys);
		return $this->mapper->insert($eventMap);
	}

	public function testFindWithMediaKeys(): void {
		// Longer than the text that Oracle can store in a normal column
		$longKeys = str_repeat('0123456789', 500);
		$this->addEvent($this->matrixRoomId, 1, 'keys');
		$this->addEvent($this->matrixRoomId, 2, $longKeys);
		$this->addEvent($this->matrixRoomId, 3, null);
		$this->addEvent($this->matrixRoomId, 4, 'not asked for');
		$this->addEvent($this->matrixRoomId, null, 'no message');
		$this->addEvent($this->otherRoomId, 5, 'other room');
		$redacted = $this->addEvent($this->matrixRoomId, 6, 'redacted');
		$redacted->setMediaKeys(null);
		$this->mapper->update($redacted);

		$mediaKeys = array_map(static fn (EventMap $eventMap): ?string => $eventMap->getMediaKeys(), $this->mapper->findWithMediaKeys($this->matrixRoomId, [1, 2, 3, 5, 6, 7]));
		ksort($mediaKeys);
		self::assertSame([1 => 'keys', 2 => $longKeys], $mediaKeys);
	}
}
