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
	 */
	private function createRoom(string $name, int $type, \DateTime $lastActivity, int $readOnly = Room::READ_WRITE, ?string $remoteServer = null): void {
		$insert = $this->db->getQueryBuilder();
		$insert->insert('talk_rooms')
			->values([
				'name' => $insert->createNamedParameter($name),
				'type' => $insert->createNamedParameter($type, IQueryBuilder::PARAM_INT),
				'token' => $insert->createNamedParameter(substr('t' . bin2hex(random_bytes(16)), 0, 30)),
				'password' => $insert->createNamedParameter(''),
				'read_only' => $insert->createNamedParameter($readOnly, IQueryBuilder::PARAM_INT),
				'last_activity' => $insert->createNamedParameter($lastActivity, IQueryBuilder::PARAM_DATETIME_MUTABLE),
			]);
		if ($remoteServer !== null) {
			$insert->setValue('remote_server', $insert->createNamedParameter($remoteServer))
				->setValue('remote_token', $insert->createNamedParameter('remote'));
		}
		$insert->executeStatement();
		$this->rooms[$name] = $insert->getLastInsertId();
	}

	public function testGetInactiveRooms(): void {
		$old = new \DateTime('-10 days');
		$this->createRoom('old group', Room::TYPE_GROUP, $old);
		$this->createRoom('old public', Room::TYPE_PUBLIC, $old);
		$this->createRoom('recent group', Room::TYPE_GROUP, new \DateTime('-1 day'));
		$this->createRoom('old read-only group', Room::TYPE_GROUP, $old, Room::READ_ONLY);
		$this->createRoom('old one-to-one', Room::TYPE_ONE_TO_ONE, $old);
		$this->createRoom('old federated group', Room::TYPE_GROUP, $old, remoteServer: 'https://remote.example.org');

		$inactive = Server::get(Manager::class)->getInactiveRooms(new \DateTime('-5 days'));

		// The database may contain other conversations
		$ids = array_map(static fn (Room $room): int => $room->getId(), $inactive);
		$names = array_keys(array_filter($this->rooms, static fn (int $id): bool => in_array($id, $ids, true)));
		$this->assertSame(['old group', 'old public'], $names);
	}
}
