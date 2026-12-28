<?php

declare(strict_types=1);
/**
 * SPDX-FileCopyrightText: 2026 Nextcloud GmbH and Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\Talk\Tests\php\Matrix\Adapter;

use GuzzleHttp\Psr7\HttpFactory;
use OCA\Talk\Matrix\Adapter\HttpClient;
use OCP\Http\Client\IClient;
use OCP\Http\Client\IClientService;
use OCP\Http\Client\IResponse;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\MockObject\MockObject;
use Psr\Http\Client\NetworkExceptionInterface;
use Test\TestCase;

class HttpClientTest extends TestCase {
	private IClient&MockObject $client;
	private HttpClient $http;

	protected function setUp(): void {
		parent::setUp();
		$this->client = $this->createMock(IClient::class);
		$clientService = $this->createMock(IClientService::class);
		$clientService->method('newClient')->willReturn($this->client);
		$this->http = new HttpClient($clientService, 10);
	}

	private function response(string $body): IResponse&MockObject {
		$stream = fopen('php://memory', 'r+');
		fwrite($stream, $body);
		rewind($stream);
		$response = $this->createMock(IResponse::class);
		$response->method('getStatusCode')->willReturn(200);
		$response->method('getHeaders')->willReturn(['Content-Type' => ['image/png']]);
		$response->method('getBody')->willReturn($stream);
		return $response;
	}

	public function testStreamsUpload(): void {
		$factory = new HttpFactory();
		$body = $factory->createStream('cat');
		$this->client->expects(self::once())
			->method('post')
			->with('https://matrix.example.org/upload', self::callback(static fn (array $options): bool => $options['body'] === $body && $options['stream'] === true && $options['timeout'] === 10 && $options['allow_redirects'] === false))
			->willReturn($this->response('{}'));

		$this->http->sendRequest($factory->createRequest('POST', 'https://matrix.example.org/upload')->withBody($body));
	}

	public function testStreamsDownload(): void {
		$factory = new HttpFactory();
		$this->client->expects(self::once())
			->method('get')
			->with('https://matrix.example.org/download', self::callback(static fn (array $options): bool => !isset($options['body']) && $options['stream'] === true))
			->willReturn($this->response('png'));

		$response = $this->http->sendRequest($factory->createRequest('GET', 'https://matrix.example.org/download'));

		self::assertSame(['image/png'], $response->getHeader('Content-Type'));
		self::assertIsResource($response->getBody()->detach());
	}

	public function testBuffersDownload(): void {
		$factory = new HttpFactory();
		$this->client->expects(self::once())
			->method('get')
			->willReturnCallback(function (string $uri, array $options): IResponse {
				self::assertArrayNotHasKey('stream', $options);
				$options['sink']->write('png');
				$response = $this->createMock(IResponse::class);
				$response->method('getStatusCode')->willReturn(200);
				$response->method('getHeaders')->willReturn([]);
				// Would read the whole file into the memory
				$response->expects(self::never())->method('getBody');
				return $response;
			});
		$clientService = $this->createMock(IClientService::class);
		$clientService->method('newClient')->willReturn($this->client);

		$response = (new HttpClient($clientService, 10, true))->sendRequest($factory->createRequest('GET', 'https://matrix.example.org/download'));

		self::assertSame(3, $response->getBody()->getSize());
		self::assertSame('png', stream_get_contents($response->getBody()->detach()));
	}

	/**
	 * @param list<string> $ips Addresses of all names
	 */
	private function sendWithLocalHomeserver(string $url, array $ips): void {
		$clientService = $this->createMock(IClientService::class);
		$clientService->method('newClient')->willReturn($this->client);
		$http = $this->getMockBuilder(HttpClient::class)
			->setConstructorArgs([$clientService, 10, false, 'http://192.168.0.2:8008'])
			->onlyMethods(['resolve'])
			->getMock();
		$http->method('resolve')->willReturn($ips);
		$http->sendRequest((new HttpFactory())->createRequest('GET', $url));
	}

	public static function dataAllowedWithLocalHomeserver(): array {
		return [
			'homeserver' => ['http://192.168.0.2:8008/abc', [], 'http://192.168.0.2:8008/abc', null],
			'public name' => ['https://cdn.example.com/abc', ['1.1.1.1', '2606:4700::1111'], 'https://cdn.example.com/abc', ['cdn.example.com:443:1.1.1.1,2606:4700::1111']],
			'other spelling' => ['http://CDN.example.com.:81/abc', ['1.1.1.1'], 'http://cdn.example.com:81/abc', ['cdn.example.com:81:1.1.1.1']],
			'public address' => ['https://1.1.1.1/abc', [], 'https://1.1.1.1/abc', []],
		];
	}

	#[DataProvider('dataAllowedWithLocalHomeserver')]
	public function testAllowedWithLocalHomeserver(string $url, array $ips, string $requested, ?array $pinned): void {
		$this->client->expects(self::once())
			->method('get')
			->with($requested, self::callback(static fn (array $options): bool => ($options['curl'][CURLOPT_RESOLVE] ?? null) === $pinned))
			->willReturn($this->response('png'));

		$this->sendWithLocalHomeserver($url, $ips);
	}

	public static function dataRefusedWithLocalHomeserver(): array {
		return [
			'other port of the homeserver' => ['http://192.168.0.2:9200/', []],
			'loopback' => ['http://127.0.0.1/', []],
			'IPv6 loopback' => ['http://[::1]/', []],
			'IPv4 in IPv6' => ['http://[::ffff:127.0.0.1]/', []],
			'cloud metadata' => ['http://169.254.169.254/latest', []],
			'name with a local address' => ['https://evil.example.com/', ['10.0.0.1']],
			'name with a public and a local address' => ['https://evil.example.com/', ['1.1.1.1', 'fd00::1']],
			'unknown name' => ['https://evil.example.com/', []],
		];
	}

	#[DataProvider('dataRefusedWithLocalHomeserver')]
	public function testRefusedWithLocalHomeserver(string $url, array $ips): void {
		$this->client->expects(self::never())->method('get');

		$this->expectException(NetworkExceptionInterface::class);
		$this->sendWithLocalHomeserver($url, $ips);
	}
}
