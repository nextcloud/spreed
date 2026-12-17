<?php

declare(strict_types=1);
/**
 * SPDX-FileCopyrightText: 2026 Nextcloud GmbH and Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\Talk\Tests\php;

use OCA\Talk\Manager;
use OCA\Talk\Room;
use OCP\DB\QueryBuilder\IQueryBuilder;
use OCP\IDBConnection;
use OCP\Server;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Group;
use Test\TestCase;

#[Group('DB')]
class ManagerTest extends TestCase {
	private IDBConnection $db;
	/** @var array<string, int> Room ids by name */
	private array $rooms = [];

	public function setUp(): void {
		parent::setUp();
		$this->db = Server::get(IDBConnection::class);
	}

	public function tearDown(): void {
		if ($this->rooms === []) {
			parent::tearDown();
			return;
		}
		$delete = $this->db->getQueryBuilder();
		$delete->delete('talk_rooms')
			->where($delete->expr()->in('id', $delete->createNamedParameter(array_values($this->rooms), IQueryBuilder::PARAM_INT_ARRAY)));
		$delete->executeStatement();
		parent::tearDown();
	}

	/**
	 * Inserted like Manager::createRoom() and createRemoteRoom() do, without their events
	 *
	 * @param ?string $objectType null like rooms of older versions, and every empty string on Oracle
	 */
	private function createRoom(string $name, int $type, \DateTime $lastActivity, int $readOnly = Room::READ_WRITE, ?string $remoteServer = null, ?string $objectType = ''): void {
		$insert = $this->db->getQueryBuilder();
		$insert->insert('talk_rooms')
			->values([
				'name' => $insert->createNamedParameter($name),
				'type' => $insert->createNamedParameter($type, IQueryBuilder::PARAM_INT),
				'token' => $insert->createNamedParameter(substr('t' . bin2hex(random_bytes(16)), 0, 30)),
				'password' => $insert->createNamedParameter(''),
				'read_only' => $insert->createNamedParameter($readOnly, IQueryBuilder::PARAM_INT),
				'last_activity' => $insert->createNamedParameter($lastActivity, IQueryBuilder::PARAM_DATETIME_MUTABLE),
				'object_type' => $insert->createNamedParameter($objectType),
				'object_id' => $insert->createNamedParameter($objectType === Room::OBJECT_TYPE_MATRIX ? '42' : ''),
			]);
		if ($remoteServer !== null) {
			$insert->setValue('remote_server', $insert->createNamedParameter($remoteServer))
				->setValue('remote_token', $insert->createNamedParameter('remote'));
		}
		$insert->executeStatement();
		$this->rooms[$name] = $insert->getLastInsertId();
	}

	public static function dataGetInactiveRooms(): array {
		return [
			'old group' => [Room::TYPE_GROUP, '-10 days', Room::READ_WRITE, null, true],
			'old public' => [Room::TYPE_PUBLIC, '-10 days', Room::READ_WRITE, null, true],
			'old group without object type' => [Room::TYPE_GROUP, '-10 days', Room::READ_WRITE, null, true, null],
			'recent group' => [Room::TYPE_GROUP, '-1 day', Room::READ_WRITE, null, false],
			'old file conversation' => [Room::TYPE_GROUP, '-10 days', Room::READ_WRITE, null, true, Room::OBJECT_TYPE_FILE],

			// Excluded due to other constraints (object type, federation, lock state, …)
			'old read-only group' => [Room::TYPE_GROUP, '-10 days', Room::READ_ONLY, null, false],
			'old one-to-one' => [Room::TYPE_ONE_TO_ONE, '-10 days', Room::READ_WRITE, null, false],
			'old federated group' => [Room::TYPE_GROUP, '-10 days', Room::READ_WRITE, 'https://remote.example.org', false],
			'old matrix room' => [Room::TYPE_GROUP, '-10 days', Room::READ_WRITE, null, false, Room::OBJECT_TYPE_MATRIX],
			'recent matrix room' => [Room::TYPE_GROUP, '-1 days', Room::READ_WRITE, null, false, Room::OBJECT_TYPE_MATRIX],
		];
	}

	#[DataProvider('dataGetInactiveRooms')]
	public function testGetInactiveRooms(int $type, string $lastActivity, int $readOnly, ?string $remoteServer, bool $expected, ?string $objectType = ''): void {
		$this->createRoom('room', $type, new \DateTime($lastActivity), $readOnly, $remoteServer, $objectType);

		$inactive = Server::get(Manager::class)->getInactiveRooms(new \DateTime('-5 days'));

		// The database may contain other conversations
		$ids = array_map(static fn (Room $room): int => $room->getId(), $inactive);
		$this->assertSame($expected, in_array($this->rooms['room'], $ids, true));
	}
}
