<?php

declare(strict_types=1);
/**
 * SPDX-FileCopyrightText: 2026 Nextcloud GmbH and Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\Talk\Tests\php\Controller;

use OCA\Talk\Config;
use OCA\Talk\Controller\MatterbridgeController;
use OCA\Talk\MatterbridgeManager;
use OCA\Talk\Room;
use OCP\AppFramework\Http;
use OCP\AppFramework\Http\Attribute\ApiRoute;
use OCP\AppFramework\Services\IAppConfig;
use OCP\IRequest;
use PHPUnit\Framework\MockObject\MockObject;
use Test\TestCase;

class MatterbridgeControllerTest extends TestCase {
	protected IRequest&MockObject $request;
	protected IAppConfig&MockObject $appConfig;
	protected MatterbridgeManager&MockObject $bridgeManager;
	protected MatterbridgeController $controller;

	public function setUp(): void {
		parent::setUp();

		$this->request = $this->createMock(IRequest::class);
		$this->appConfig = $this->createMock(IAppConfig::class);
		$this->bridgeManager = $this->createMock(MatterbridgeManager::class);

		$this->controller = new MatterbridgeController(
			'spreed',
			$this->request,
			$this->appConfig,
			$this->bridgeManager,
			'participant1',
		);
	}

	protected function setRoom(bool $classified, bool $matterbridgeEnabled = true): Room&MockObject {
		$this->appConfig->method('getAppValueBool')
			->with(Config::MATTERBRIDGE_ENABLED)
			->willReturn($matterbridgeEnabled);

		$room = $this->createMock(Room::class);
		$room->method('isClassified')->willReturn($classified);
		$this->controller->setRoom($room);
		return $room;
	}

	public function testEditBridgeWhenMatterbridgeDisabledIsRejected(): void {
		$this->setRoom(false, false);

		$this->bridgeManager->expects($this->never())
			->method('editBridgeOfRoom');

		$response = $this->controller->editBridgeOfRoom(true, [['type' => 'nctalk']]);

		$this->assertSame(Http::STATUS_NOT_FOUND, $response->getStatus());
		$this->assertSame(['error' => 'disabled'], $response->getData());
	}

	public function testEditBridgeOfClassifiedRoomIsRejected(): void {
		$this->setRoom(true);

		$this->bridgeManager->expects($this->never())
			->method('editBridgeOfRoom');

		$response = $this->controller->editBridgeOfRoom(true, [['type' => 'nctalk']]);

		$this->assertSame(Http::STATUS_NOT_ACCEPTABLE, $response->getStatus());
		$this->assertSame(['error' => 'classified'], $response->getData());
	}

	public function testEditBridgeOfRegularRoomIsAllowed(): void {
		$room = $this->setRoom(false);

		$this->bridgeManager->expects($this->once())
			->method('editBridgeOfRoom')
			->with($room, 'participant1', true, [['type' => 'nctalk']])
			->willReturn(['running' => true]);

		$response = $this->controller->editBridgeOfRoom(true, [['type' => 'nctalk']]);

		$this->assertSame(Http::STATUS_OK, $response->getStatus());
		$this->assertSame(['running' => true], $response->getData());
	}

	public function testVersionIsNotHandledAsToken(): void {
		$method = new \ReflectionMethod(MatterbridgeController::class, 'getBridgeOfRoom');
		$route = $method->getAttributes(ApiRoute::class)[0]->newInstance()->toArray();
		$pattern = '/^' . $route['requirements']['token'] . '$/';

		$this->assertDoesNotMatchRegularExpression($pattern, 'version');
		$this->assertMatchesRegularExpression($pattern, 'versions');
		$this->assertMatchesRegularExpression($pattern, 'abcd2345');
	}
}
