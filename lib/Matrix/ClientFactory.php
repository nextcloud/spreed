<?php

declare(strict_types=1);
/**
 * SPDX-FileCopyrightText: 2026 Nextcloud GmbH and Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\Talk\Matrix;

use GuzzleHttp\Psr7\HttpFactory;
use OCA\Talk\Matrix\Adapter\HttpClient;
use OCA\Talk\Matrix\Client\Client;
use OCA\Talk\Matrix\Client\Discovery;
use OCA\Talk\Matrix\Client\Transport;
use OCA\Talk\Matrix\Model\Homeserver;
use OCP\Http\Client\IClientService;
use OCP\IConfig;

/**
 * Builds library clients on top of Nextcloud's HTTP client.
 */
class ClientFactory {
	public function __construct(
		private readonly IClientService $clientService,
		private readonly IConfig $serverConfig,
	) {
	}

	public function discovery(): Discovery {
		return new Discovery(new HttpClient($this->clientService, 15), new HttpFactory());
	}

	public function forHomeserver(Homeserver $homeserver, #[\SensitiveParameter] ?string $accessToken = null, int $timeout = 30, bool $buffer = false): Client {
		$factory = new HttpFactory();
		$localUrl = $this->serverConfig->getSystemValueBool('allow_local_remote_servers') ? $homeserver->getBaseUrl() : null;
		$transport = new Transport($homeserver->getBaseUrl(), new HttpClient($this->clientService, $timeout, $buffer, $localUrl), $factory, $factory);
		return (new Client($transport))->withAccessToken($accessToken);
	}
}
