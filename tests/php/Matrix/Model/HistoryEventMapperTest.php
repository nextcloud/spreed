<?php

declare(strict_types=1);
/**
 * SPDX-FileCopyrightText: 2026 Nextcloud GmbH and Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\Talk\Tests\php\Matrix\Model;

use OCA\Talk\Matrix\Client\Model\Event;
use OCA\Talk\Matrix\Model\HistoryEvent;
use OCA\Talk\Matrix\Model\HistoryEventMapper;
use OCP\IDBConnection;
use OCP\Server;
use PHPUnit\Framework\Attributes\Group;
use Test\TestCase;

#[Group('DB')]
class HistoryEventMapperTest extends TestCase {
	protected HistoryEventMapper $mapper;
	protected string $matrixRoomId;
	protected string $otherRoomId;

	public function setUp(): void {
		parent::setUp();
		$this->mapper = new HistoryEventMapper(Server::get(IDBConnection::class));
		$this->matrixRoomId = (string)random_int(1_000_000_000, 4_000_000_000);
		$this->otherRoomId = (string)((int)$this->matrixRoomId + 1);
	}

	public function tearDown(): void {
		$this->mapper->deleteForRoom($this->matrixRoomId);
		$this->mapper->deleteForRoom($this->otherRoomId);
		parent::tearDown();
	}

	private static function message(string $eventId): Event {
		return Event::fromArray(['event_id' => $eventId, 'type' => 'm.room.message', 'sender' => '@bob:example.org', 'content' => ['body' => $eventId], 'origin_server_ts' => 1]);
	}

	/**
	 * @param list<HistoryEvent> $historyEvents
	 * @return list<string>
	 */
	private static function eventIds(array $historyEvents): array {
		return array_map(static fn (HistoryEvent $historyEvent): string => Event::fromArray(json_decode($historyEvent->getEvent(), true, 512, JSON_THROW_ON_ERROR))->eventId, $historyEvents);
	}

	public function testFoundEventsAreReturnedOldestFirst(): void {
		// Backward pages, newest first
		$this->mapper->add($this->matrixRoomId, [self::message('$6'), self::message('$5'), self::message('$4')]);
		$this->mapper->add($this->matrixRoomId, [self::message('$3'), self::message('$2'), self::message('$1')]);
		$this->mapper->add($this->otherRoomId, [self::message('$other')]);

		$oldest = $this->mapper->getOldest($this->matrixRoomId, 4);
		self::assertSame(['$1', '$2', '$3', '$4'], self::eventIds($oldest));

		$this->mapper->deleteUpTo($this->matrixRoomId, $oldest[3]);
		self::assertSame(['$5', '$6'], self::eventIds($this->mapper->getOldest($this->matrixRoomId, 4)));
		self::assertSame(['$other'], self::eventIds($this->mapper->getOldest($this->otherRoomId, 4)));
	}

	public function testFoundEventsByEventId(): void {
		$this->mapper->add($this->matrixRoomId, [self::message('$2'), self::message('$1')]);
		$this->mapper->add($this->otherRoomId, [self::message('$other')]);

		$found = $this->mapper->getByEventIds($this->matrixRoomId, ['$1', '$other', '$missing']);
		self::assertSame(['$1'], array_map(static fn (HistoryEvent $historyEvent): string => $historyEvent->getEventId(), $found));
	}

	public function testEventIsStoredAsReceived(): void {
		$event = Event::fromArray(['event_id' => '$redaction', 'type' => 'm.room.redaction', 'sender' => '@bob:example.org', 'content' => [], 'origin_server_ts' => 5, 'redacts' => '$1']);
		$state = new Event('$name', 'm.room.name', '@bob:example.org', ['name' => 'Room'], '', 6);
		$this->mapper->add($this->matrixRoomId, [$state, $event]);

		$stored = array_map(static fn (HistoryEvent $historyEvent): Event => Event::fromArray(json_decode($historyEvent->getEvent(), true, 512, JSON_THROW_ON_ERROR)), $this->mapper->getOldest($this->matrixRoomId, 10));
		self::assertEquals([$event, $state], $stored);
	}
}
