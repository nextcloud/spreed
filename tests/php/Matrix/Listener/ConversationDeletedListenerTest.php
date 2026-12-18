<?php

declare(strict_types=1);
/**
 * SPDX-FileCopyrightText: 2026 Nextcloud GmbH and Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\Talk\Tests\php\Matrix\Listener;

use OCA\Talk\Events\RoomDeletedEvent;
use OCA\Talk\Matrix\Listener\ConversationDeletedListener;
use OCA\Talk\Matrix\Model\Account;
use OCA\Talk\Matrix\Model\AccountMapper;
use OCA\Talk\Matrix\Model\MatrixRoom;
use OCA\Talk\Matrix\Model\MatrixRoomMapper;
use OCA\Talk\Matrix\Sync\RoomSyncService;
use OCA\Talk\Room;
use OCP\AppFramework\Db\DoesNotExistException;
use PHPUnit\Framework\MockObject\MockObject;
use Test\TestCase;

class ConversationDeletedListenerTest extends TestCase {
	private MatrixRoomMapper&MockObject $roomMapper;
	private AccountMapper&MockObject $accountMapper;
	private RoomSyncService&MockObject $roomSyncService;
	private ConversationDeletedListener $listener;

	protected function setUp(): void {
		parent::setUp();
		$this->roomMapper = $this->createMock(MatrixRoomMapper::class);
		$this->accountMapper = $this->createMock(AccountMapper::class);
		$this->roomSyncService = $this->createMock(RoomSyncService::class);
		$this->listener = new ConversationDeletedListener($this->roomMapper, $this->accountMapper, $this->roomSyncService);
	}

	private function event(string $objectType, int $roomId = 23): RoomDeletedEvent {
		$room = $this->createMock(Room::class);
		$room->method('getObjectType')->willReturn($objectType);
		$room->method('getObjectId')->willReturn('100');
		$room->method('getId')->willReturn($roomId);
		return new RoomDeletedEvent($room);
	}

	private function matrixRoom(): MatrixRoom {
		return MatrixRoom::fromRow(['id' => '100', 'account_id' => '7', 'room_id' => 23, 'matrix_room_id' => '!room:example.org']);
	}

	public function testMirrorIsForgotten(): void {
		$matrixRoom = $this->matrixRoom();
		$account = Account::fromRow(['id' => '7', 'user_id' => 'alice', 'mxid' => '@alice:example.org']);
		$this->roomMapper->method('getById')->with('100')->willReturn($matrixRoom);
		$this->accountMapper->method('getById')->with('7')->willReturn($account);
		$this->roomSyncService->expects(self::once())->method('forgetMirror')->with($account, $matrixRoom);
		$this->accountMapper->expects(self::once())->method('update')->with($account);

		$this->listener->handle($this->event(Room::OBJECT_TYPE_MATRIX));
	}

	public function testOtherConversationsAreIgnored(): void {
		$this->roomMapper->expects(self::never())->method('getById');
		$this->roomSyncService->expects(self::never())->method('forgetMirror');

		$this->listener->handle($this->event(''));
	}

	public function testMirrorDeletedAlready(): void {
		$this->roomMapper->method('getById')->willThrowException(new DoesNotExistException(''));
		$this->roomSyncService->expects(self::never())->method('forgetMirror');
		$this->accountMapper->expects(self::never())->method('update');

		$this->listener->handle($this->event(Room::OBJECT_TYPE_MATRIX));
	}

	public function testMirrorOfAnotherConversationIsKept(): void {
		$this->roomMapper->method('getById')->willReturn($this->matrixRoom());
		$this->accountMapper->method('getById')->willReturn(Account::fromRow(['id' => '7']));
		$this->roomSyncService->expects(self::never())->method('forgetMirror');

		$this->listener->handle($this->event(Room::OBJECT_TYPE_MATRIX, 42));
	}
}
