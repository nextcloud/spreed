<?php

declare(strict_types=1);
/**
 * SPDX-FileCopyrightText: 2026 Nextcloud GmbH and Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\Talk\Tests\php\Flow;

use OCA\Talk\Chat\ChatManager;
use OCA\Talk\Flow\Operation;
use OCA\Talk\Manager;
use OCA\Talk\Room;
use OCA\Talk\Service\ParticipantService;
use OCP\EventDispatcher\Event;
use OCP\IL10N;
use OCP\IURLGenerator;
use OCP\IUser;
use OCP\IUserSession;
use OCP\WorkflowEngine\IRuleMatcher;
use PHPUnit\Framework\MockObject\MockObject;
use Test\TestCase;

class OperationTest extends TestCase {
	private Manager&MockObject $talkManager;
	private IUserSession&MockObject $session;
	private ChatManager&MockObject $chatManager;
	private Operation $operation;

	public function setUp(): void {
		parent::setUp();
		$this->talkManager = $this->createMock(Manager::class);
		$this->session = $this->createMock(IUserSession::class);
		$this->chatManager = $this->createMock(ChatManager::class);
		$this->operation = new Operation(
			$this->createMock(IL10N::class),
			$this->createMock(IURLGenerator::class),
			$this->talkManager,
			$this->createMock(ParticipantService::class),
			$this->session,
			$this->chatManager,
		);

		$room = $this->createMock(Room::class);
		$room->method('getObjectType')->willReturn(Room::OBJECT_TYPE_MATRIX);
		$room->method('getReadOnly')->willReturn(Room::READ_WRITE);
		$this->talkManager->method('getRoomForUserByToken')->with('matrix', 'alice')->willReturn($room);
	}

	public function testMatrixConversationCannotBeConfigured(): void {
		$user = $this->createMock(IUser::class);
		$user->method('getUID')->willReturn('alice');
		$this->session->method('getUser')->willReturn($user);

		$this->expectException(\UnexpectedValueException::class);
		$this->operation->validateOperation('', [], json_encode(['m' => Operation::MESSAGE_MODES['NO_MENTION'], 't' => 'matrix'], JSON_THROW_ON_ERROR));
	}

	public function testNothingIsPostedToMatrixConversation(): void {
		$ruleMatcher = $this->createMock(IRuleMatcher::class);
		$ruleMatcher->method('getFlows')->willReturn([[
			'operation' => json_encode(['m' => Operation::MESSAGE_MODES['NO_MENTION'], 't' => 'matrix'], JSON_THROW_ON_ERROR),
			'scope_actor_id' => 'alice',
		]]);
		// Bot messages can not be mirrored to the Matrix room
		$this->chatManager->expects(self::never())->method('sendMessage');

		$this->operation->onEvent('event', new Event(), $ruleMatcher);
	}
}
