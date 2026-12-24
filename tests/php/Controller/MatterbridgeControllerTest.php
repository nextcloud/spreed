<?php

declare(strict_types=1);
/**
 * SPDX-FileCopyrightText: 2026 Nextcloud GmbH and Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\Talk\Tests\php\Controller;

use OCA\Talk\Controller\MatterbridgeController;
use OCP\AppFramework\Http\Attribute\ApiRoute;
use Test\TestCase;

class MatterbridgeControllerTest extends TestCase {
	public function testVersionIsNotHandledAsToken(): void {
		$method = new \ReflectionMethod(MatterbridgeController::class, 'getBridgeOfRoom');
		$route = $method->getAttributes(ApiRoute::class)[0]->newInstance()->toArray();
		$pattern = '/^' . $route['requirements']['token'] . '$/';

		$this->assertDoesNotMatchRegularExpression($pattern, 'version');
		$this->assertMatchesRegularExpression($pattern, 'versions');
		$this->assertMatchesRegularExpression($pattern, 'abcd2345');
	}
}
