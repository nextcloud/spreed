<?php

declare(strict_types=1);
/**
 * SPDX-FileCopyrightText: 2026 Nextcloud GmbH and Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\Talk\Tests\php\Matrix\Listener;

use OCA\Talk\Events\BeforeAttendeesAddedEvent;
use OCA\Talk\Events\BeforeGuestJoinedRoomEvent;
use OCA\Talk\Events\BeforeUserJoinedRoomEvent;
use OCA\Talk\Exceptions\ForbiddenException;
use OCA\Talk\Matrix\Listener\LinkedUserOnlyListener;
use OCA\Talk\Matrix\Model\Account;
use OCA\Talk\Matrix\Model\AccountMapper;
use OCA\Talk\Matrix\Model\MatrixRoom;
use OCA\Talk\Matrix\Model\MatrixRoomMapper;
use OCA\Talk\Model\Attendee;
use OCA\Talk\Room;
use OCP\AppFramework\Db\DoesNotExistException;
use OCP\IUser;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\MockObject\MockObject;
use Test\TestCase;

class LinkedUserOnlyListenerTest extends TestCase {
	private MatrixRoomMapper&MockObject $roomMapper;
	private AccountMapper&MockObject $accountMapper;
	private LinkedUserOnlyListener $listener;

	protected function setUp(): void {
		parent::setUp();
		$this->roomMapper = $this->createMock(MatrixRoomMapper::class);
		$this->roomMapper->method('getById')->with('100')->willReturn(MatrixRoom::fromRow(['id' => '100', 'account_id' => '7', 'room_id' => 23, 'matrix_room_id' => '!room:example.org']));
		$this->accountMapper = $this->createMock(AccountMapper::class);
		$this->accountMapper->method('getById')->with('7')->willReturn(Account::fromRow(['id' => '7', 'user_id' => 'alice', 'mxid' => '@alice:example.org']));
		$this->listener = new LinkedUserOnlyListener($this->roomMapper, $this->accountMapper);
	}

	private function room(string $objectType = Room::OBJECT_TYPE_MATRIX): Room&MockObject {
		$room = $this->createMock(Room::class);
		$room->method('getObjectType')->willReturn($objectType);
		$room->method('getObjectId')->willReturn('100');
		return $room;
	}

	private static function attendee(string $actorType, string $actorId): Attendee {
		return Attendee::fromRow(['actor_type' => $actorType, 'actor_id' => $actorId]);
	}

	private function userJoins(Room $room, string $userId): BeforeUserJoinedRoomEvent {
		$user = $this->createMock(IUser::class);
		$user->method('getUID')->willReturn($userId);
		$event = new BeforeUserJoinedRoomEvent($room, $user, '', false);
		$this->listener->handle($event);
		return $event;
	}

	public function testLinkedUserAndMatrixActorsCanBeAdded(): void {
		$this->listener->handle(new BeforeAttendeesAddedEvent($this->room(), [
			self::attendee(Attendee::ACTOR_USERS, 'alice'),
			self::attendee(Attendee::ACTOR_MATRIX, '@bob:example.org'),
		]));
		$this->addToAssertionCount(1);
	}

	public static function dataOthersCanNotBeAdded(): array {
		return [
			'other user' => [Attendee::ACTOR_USERS, 'bob'],
			'group' => [Attendee::ACTOR_GROUPS, 'admin'],
			'email' => [Attendee::ACTOR_EMAILS, 'bob@example.org'],
			'federated user' => [Attendee::ACTOR_FEDERATED_USERS, 'bob@cloud.example.org'],
		];
	}

	#[DataProvider('dataOthersCanNotBeAdded')]
	public function testOthersCanNotBeAdded(string $actorType, string $actorId): void {
		$this->expectException(ForbiddenException::class);
		$this->listener->handle(new BeforeAttendeesAddedEvent($this->room(), [
			self::attendee(Attendee::ACTOR_MATRIX, '@carol:example.org'),
			self::attendee($actorType, $actorId),
		]));
	}

	public function testNobodyCanBeAddedWithoutMirror(): void {
		$roomMapper = $this->createMock(MatrixRoomMapper::class);
		$roomMapper->method('getById')->willThrowException(new DoesNotExistException(''));
		$listener = new LinkedUserOnlyListener($roomMapper, $this->accountMapper);

		$this->expectException(ForbiddenException::class);
		$listener->handle(new BeforeAttendeesAddedEvent($this->room(), [self::attendee(Attendee::ACTOR_USERS, 'alice')]));
	}

	public function testOtherConversationsAreIgnored(): void {
		$this->roomMapper->expects(self::never())->method('getById');
		$this->listener->handle(new BeforeAttendeesAddedEvent($this->room(''), [self::attendee(Attendee::ACTOR_USERS, 'bob')]));
		self::assertFalse($this->userJoins($this->room(''), 'bob')->getCancelJoin());
	}

	public function testOnlyLinkedUserCanJoin(): void {
		self::assertFalse($this->userJoins($this->room(), 'alice')->getCancelJoin());
		self::assertTrue($this->userJoins($this->room(), 'bob')->getCancelJoin());
	}

	public function testGuestsCanNotJoin(): void {
		$event = new BeforeGuestJoinedRoomEvent($this->room(), '', false);
		$this->listener->handle($event);
		self::assertTrue($event->getCancelJoin());
	}
}
