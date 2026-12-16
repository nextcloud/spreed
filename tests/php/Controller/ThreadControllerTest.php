<?php

declare(strict_types=1);
/**
 * SPDX-FileCopyrightText: 2026 Nextcloud GmbH and Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\Talk\Tests\php\Controller;

use OCA\Talk\Chat\ChatManager;
use OCA\Talk\Chat\MessageParser;
use OCA\Talk\Controller\ThreadController;
use OCA\Talk\Manager;
use OCA\Talk\Middleware\Exceptions\MatrixUnsupportedFeatureException;
use OCA\Talk\Participant;
use OCA\Talk\Room;
use OCA\Talk\Service\ParticipantService;
use OCA\Talk\Service\ThreadService;
use OCA\Talk\Share\Helper\Preloader;
use OCP\AppFramework\Utility\ITimeFactory;
use OCP\IL10N;
use OCP\IRequest;
use PHPUnit\Framework\MockObject\MockObject;
use Test\TestCase;

class ThreadControllerTest extends TestCase {
	private ChatManager&MockObject $chatManager;
	private ThreadService&MockObject $threadService;
	private ThreadController $controller;

	public function setUp(): void {
		parent::setUp();
		$this->chatManager = $this->createMock(ChatManager::class);
		$this->threadService = $this->createMock(ThreadService::class);
		$this->controller = new ThreadController(
			'spreed',
			$this->createMock(IRequest::class),
			$this->createMock(Manager::class),
			$this->chatManager,
			$this->createMock(Preloader::class),
			$this->createMock(MessageParser::class),
			$this->createMock(ParticipantService::class),
			$this->threadService,
			$this->createMock(ITimeFactory::class),
			$this->createMock(IL10N::class),
			'alice',
		);
	}

	public function testRenamingThreadOfMatrixConversationIsRefused(): void {
		$room = $this->createMock(Room::class);
		$room->method('getObjectType')->willReturn(Room::OBJECT_TYPE_MATRIX);
		$this->controller->setRoom($room);
		$this->controller->setParticipant($this->createMock(Participant::class));
		// Matrix has no thread titles
		$this->threadService->expects(self::never())->method('renameThread');
		$this->chatManager->expects(self::never())->method('addSystemMessage');

		$this->expectException(MatrixUnsupportedFeatureException::class);
		$this->controller->renameThread(42, 'New title');
	}
}
