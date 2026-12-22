<?php

declare(strict_types=1);
/**
 * SPDX-FileCopyrightText: 2026 Nextcloud GmbH and Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\Talk\Tests\php\Team;

use OCA\Talk\Config;
use OCA\Talk\Exceptions\RoomNotFoundException;
use OCA\Talk\Manager;
use OCA\Talk\Room;
use OCA\Talk\Service\AvatarService;
use OCA\Talk\Service\InvitationService;
use OCA\Talk\Service\ParticipantService;
use OCA\Talk\Service\RoomService;
use OCA\Talk\Team\TalkTeamResourceProvider;
use OCP\IL10N;
use OCP\IURLGenerator;
use OCP\IUserManager;
use OCP\IUserSession;
use PHPUnit\Framework\MockObject\MockObject;
use Test\TestCase;

class TalkTeamResourceProviderTest extends TestCase {
	private Manager&MockObject $manager;
	private TalkTeamResourceProvider $provider;

	public function setUp(): void {
		parent::setUp();

		$this->manager = $this->createMock(Manager::class);
		$this->provider = new TalkTeamResourceProvider(
			$this->createStub(ParticipantService::class),
			$this->manager,
			$this->createStub(Config::class),
			$this->createStub(AvatarService::class),
			$this->createStub(InvitationService::class),
			$this->createStub(RoomService::class),
			$this->createStub(IL10N::class),
			$this->createStub(IURLGenerator::class),
			$this->createStub(IUserManager::class),
			$this->createStub(IUserSession::class),
		);
	}

	public function testGetOwningTeamIdUsesActivityRoomId(): void {
		$room = $this->createStub(Room::class);
		$room->method('getObjectType')->willReturn(Room::OBJECT_TYPE_TEAM);
		$room->method('getObjectId')->willReturn('team-id');
		$this->manager->expects($this->once())
			->method('getRoomById')
			->with(123)
			->willReturn($room);

		self::assertSame('team-id', $this->provider->getOwningTeamId('room', '123'));
	}

	public function testGetOwningTeamIdRejectsAlphanumericRoomToken(): void {
		$this->manager->expects($this->never())->method('getRoomById');
		$this->manager->expects($this->never())->method('getRoomByToken');

		self::assertNull($this->provider->getOwningTeamId('room', '123abcde'));
	}

	public function testGetOwningTeamIdIgnoresOtherActivityTypes(): void {
		$this->manager->expects($this->never())->method('getRoomById');

		self::assertNull($this->provider->getOwningTeamId('files', '123'));
	}

	public function testGetOwningTeamIdReturnsNullForNonTeamRoom(): void {
		$room = $this->createStub(Room::class);
		$room->method('getObjectType')->willReturn(Room::OBJECT_TYPE_FILE);
		$this->manager->expects($this->once())
			->method('getRoomById')
			->with(123)
			->willReturn($room);

		self::assertNull($this->provider->getOwningTeamId('room', '123'));
	}

	public function testGetOwningTeamIdReturnsNullForMissingRoom(): void {
		$this->manager->expects($this->once())
			->method('getRoomById')
			->with(123)
			->willThrowException(new RoomNotFoundException());

		self::assertNull($this->provider->getOwningTeamId('room', '123'));
	}
}
