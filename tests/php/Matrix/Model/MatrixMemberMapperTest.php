<?php

declare(strict_types=1);
/**
 * SPDX-FileCopyrightText: 2026 Nextcloud GmbH and Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\Talk\Tests\php\Matrix\Model;

use OCA\Talk\Matrix\Model\MatrixMember;
use OCA\Talk\Matrix\Model\MatrixMemberMapper;
use OCP\IDBConnection;
use OCP\Server;
use PHPUnit\Framework\Attributes\Group;
use Test\TestCase;

#[Group('DB')]
class MatrixMemberMapperTest extends TestCase {
	protected MatrixMemberMapper $mapper;
	protected string $matrixRoomId;

	public function setUp(): void {
		parent::setUp();
		$this->mapper = new MatrixMemberMapper(Server::get(IDBConnection::class));
		$this->matrixRoomId = (string)random_int(1_000_000, 9_000_000);
	}

	public function tearDown(): void {
		$this->mapper->deleteForRoom($this->matrixRoomId);
		parent::tearDown();
	}

	public function testInsertIfNew(): void {
		$create = function (string $displayName): MatrixMember {
			$member = new MatrixMember();
			$member->setMatrixRoomId($this->matrixRoomId);
			$member->setMxid('@bob:hs');
			$member->setMembership('leave');
			$member->setDisplayName($displayName);
			return $member;
		};

		self::assertTrue($this->mapper->insertIfNew($create('Bob')));
		self::assertFalse($this->mapper->insertIfNew($create('Bobby')));
		self::assertSame('Bob', $this->mapper->getDisplayName($this->matrixRoomId, '@bob:hs'));
	}

	public function testGetDisplayName(): void {
		foreach (['@bob:hs' => 'Bob', '@carol:hs' => null, '@dave:hs' => ' '] as $mxid => $displayName) {
			$member = new MatrixMember();
			$member->setMatrixRoomId($this->matrixRoomId);
			$member->setMxid($mxid);
			$member->setMembership('leave');
			$member->setDisplayName($displayName);
			$this->mapper->insert($member);
		}

		self::assertSame('Bob', $this->mapper->getDisplayName($this->matrixRoomId, '@bob:hs'));
		self::assertNull($this->mapper->getDisplayName($this->matrixRoomId, '@carol:hs'), 'Without a name');
		self::assertNull($this->mapper->getDisplayName($this->matrixRoomId, '@dave:hs'), 'With an empty name');
		self::assertNull($this->mapper->getDisplayName($this->matrixRoomId, '@erin:hs'), 'Unknown');
	}
}
