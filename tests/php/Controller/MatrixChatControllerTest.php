<?php

declare(strict_types=1);
/**
 * SPDX-FileCopyrightText: 2026 Nextcloud GmbH and Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\Talk\Tests\php\Controller;

use OCA\Talk\Controller\MatrixChatController;
use OCA\Talk\Matrix\Model\EventMapMapper;
use OCA\Talk\Room;
use OCP\AppFramework\Http;
use OCP\IRequest;
use PHPUnit\Framework\MockObject\MockObject;
use Test\TestCase;

class MatrixChatControllerTest extends TestCase {
	private EventMapMapper&MockObject $eventMapMapper;
	private Room&MockObject $room;
	private MatrixChatController $controller;

	public function setUp(): void {
		parent::setUp();
		$this->eventMapMapper = $this->createMock(EventMapMapper::class);
		$this->room = $this->createMock(Room::class);
		$this->controller = new MatrixChatController('spreed', $this->createMock(IRequest::class), $this->eventMapMapper);
		$this->controller->setRoom($this->room);
	}

	public function testAuthenticated(): void {
		$this->room->method('getObjectType')->willReturn(Room::OBJECT_TYPE_MATRIX);
		$this->room->method('getObjectId')->willReturn('100');
		$this->eventMapMapper->expects(self::once())
			->method('getAuthenticatedByCommentIds')
			->with('100', [11, 12])
			->willReturn([11 => true, 12 => false]);

		$response = $this->controller->getMessageAuthenticated(['11', '12', '11', '0']);

		self::assertSame(Http::STATUS_OK, $response->getStatus());
		self::assertSame([['messageId' => 11, 'authenticated' => true], ['messageId' => 12, 'authenticated' => false]], $response->getData());
	}

	public function testOtherConversationsHaveNoAuthenticity(): void {
		$this->room->method('getObjectType')->willReturn('');
		$this->eventMapMapper->expects(self::never())->method('getAuthenticatedByCommentIds');

		$response = $this->controller->getMessageAuthenticated([11]);

		self::assertSame(Http::STATUS_OK, $response->getStatus());
		self::assertSame([], $response->getData());
	}

	public static function dataInvalidMessages(): array {
		return [
			'none' => [[]],
			'no valid id' => [['0', 'abc']],
			'too many' => [range(1, MatrixChatController::MAX_MESSAGES + 1)],
		];
	}

	#[\PHPUnit\Framework\Attributes\DataProvider('dataInvalidMessages')]
	public function testInvalidMessages(array $messageIds): void {
		$this->eventMapMapper->expects(self::never())->method('getAuthenticatedByCommentIds');

		$response = $this->controller->getMessageAuthenticated($messageIds);

		self::assertSame(Http::STATUS_BAD_REQUEST, $response->getStatus());
		self::assertSame(['error' => 'messages'], $response->getData());
	}
}
