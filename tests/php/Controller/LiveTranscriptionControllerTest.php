<?php

declare(strict_types=1);
/**
 * SPDX-FileCopyrightText: 2026 Nextcloud GmbH and Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\Talk\Tests\php\Controller;

use OCA\Talk\Controller\LiveTranscriptionController;
use OCA\Talk\Exceptions\LiveTranscriptionAppNotEnabledException;
use OCA\Talk\Exceptions\LiveTranscriptionHistoryNotSupportedException;
use OCA\Talk\Middleware\Exceptions\MatrixUnsupportedFeatureException;
use OCA\Talk\Model\Attendee;
use OCA\Talk\Model\Session;
use OCA\Talk\Participant;
use OCA\Talk\Room;
use OCA\Talk\Service\LiveTranscriptionService;
use OCP\AppFramework\Http;
use OCP\IRequest;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\MockObject\MockObject;
use Test\TestCase;

class LiveTranscriptionControllerTest extends TestCase {
	protected LiveTranscriptionService&MockObject $liveTranscriptionService;
	protected Room&MockObject $room;
	protected LiveTranscriptionController $controller;

	public function setUp(): void {
		parent::setUp();

		$this->liveTranscriptionService = $this->createMock(LiveTranscriptionService::class);
		$this->room = $this->createMock(Room::class);

		$this->controller = new LiveTranscriptionController(
			'spreed',
			$this->createMock(IRequest::class),
			$this->liveTranscriptionService,
		);
		$this->controller->setRoom($this->room);
		$this->controller->setParticipant(new Participant($this->room, new Attendee(), null));
	}

	protected function setCall(bool $classified, int $callFlag, ?int $sessionInCall): void {
		$this->room->method('getObjectType')
			->willReturn('');
		$this->room->method('isClassified')
			->willReturn($classified);
		$this->room->method('getCallFlag')
			->willReturn($callFlag);

		$session = null;
		if ($sessionInCall !== null) {
			$session = new Session();
			$session->setInCall($sessionInCall);
		}
		$this->controller->setParticipant(new Participant($this->room, new Attendee(), $session));
	}

	public function testGetHistory(): void {
		$this->setCall(false, Participant::FLAG_IN_CALL, Participant::FLAG_IN_CALL);

		$history = ['entries' => [], 'head' => 0];
		$this->liveTranscriptionService->expects($this->once())
			->method('getHistory')
			->with($this->room, 23)
			->willReturn($history);

		$response = $this->controller->getHistory(23);

		$this->assertSame(Http::STATUS_OK, $response->getStatus());
		$this->assertSame($history, $response->getData());
	}

	public static function dataGetHistoryRefused(): array {
		return [
			'classified' => [true, Participant::FLAG_IN_CALL, Participant::FLAG_IN_CALL, 'classified'],
			'no call' => [false, Participant::FLAG_DISCONNECTED, Participant::FLAG_IN_CALL, 'in-call'],
			'no session' => [false, Participant::FLAG_IN_CALL, null, 'in-call'],
			'session not in the call' => [false, Participant::FLAG_IN_CALL, Participant::FLAG_DISCONNECTED, 'in-call'],
		];
	}

	#[DataProvider('dataGetHistoryRefused')]
	public function testGetHistoryRefused(bool $classified, int $callFlag, ?int $sessionInCall, string $error): void {
		$this->setCall($classified, $callFlag, $sessionInCall);

		$this->liveTranscriptionService->expects($this->never())
			->method('getHistory');

		$response = $this->controller->getHistory(0);

		$this->assertSame(Http::STATUS_BAD_REQUEST, $response->getStatus());
		$this->assertSame(['error' => $error], $response->getData());
	}

	public static function dataGetHistoryProviderUnavailable(): array {
		return [
			'app not enabled' => [new LiveTranscriptionAppNotEnabledException(), 'app'],
			'history not supported' => [new LiveTranscriptionHistoryNotSupportedException(), 'history'],
		];
	}

	#[DataProvider('dataGetHistoryProviderUnavailable')]
	public function testGetHistoryProviderUnavailable(\Exception $exception, string $error): void {
		$this->setCall(false, Participant::FLAG_IN_CALL, Participant::FLAG_IN_CALL);

		$this->liveTranscriptionService->method('getHistory')
			->willThrowException($exception);

		$response = $this->controller->getHistory(0);

		$this->assertSame(Http::STATUS_BAD_REQUEST, $response->getStatus());
		$this->assertSame(['error' => $error], $response->getData());
	}

	public function testGetHistoryMatrix(): void {
		$this->room->method('getObjectType')
			->willReturn(Room::OBJECT_TYPE_MATRIX);

		$this->liveTranscriptionService->expects($this->never())
			->method('getHistory');

		$this->expectException(MatrixUnsupportedFeatureException::class);
		$this->controller->getHistory(0);
	}
}
