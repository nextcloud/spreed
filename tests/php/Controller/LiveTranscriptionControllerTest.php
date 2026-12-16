<?php

declare(strict_types=1);
/**
 * SPDX-FileCopyrightText: 2026 Nextcloud GmbH and Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\Talk\Tests\php\Controller;

use OCA\Talk\Controller\LiveTranscriptionController;
use OCA\Talk\Participant;
use OCA\Talk\Room;
use OCA\Talk\Service\LiveTranscriptionService;
use OCP\AppFramework\Http;
use OCP\IRequest;
use Test\TestCase;

class LiveTranscriptionControllerTest extends TestCase {
	public function testEnablingInMatrixConversationIsRefused(): void {
		$service = $this->createMock(LiveTranscriptionService::class);
		$controller = new LiveTranscriptionController('spreed', $this->createMock(IRequest::class), $service);
		$room = $this->createMock(Room::class);
		$room->method('getObjectType')->willReturn(Room::OBJECT_TYPE_MATRIX);
		$controller->setRoom($room);
		$controller->setParticipant($this->createMock(Participant::class));
		$service->expects(self::never())->method(self::anything());

		$response = $controller->enable();

		self::assertSame(Http::STATUS_NOT_ACCEPTABLE, $response->getStatus());
	}
}
