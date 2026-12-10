<?php

declare(strict_types=1);
/**
 * SPDX-FileCopyrightText: 2026 Nextcloud GmbH and Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\Talk\Tests\php\Service;

use OCA\AppAPI\PublicFunctions;
use OCA\Talk\Config;
use OCA\Talk\Exceptions\LiveTranscriptionAppAPIException;
use OCA\Talk\Exceptions\LiveTranscriptionAppResponseException;
use OCA\Talk\Exceptions\LiveTranscriptionHistoryNotSupportedException;
use OCA\Talk\Room;
use OCA\Talk\Service\LiveTranscriptionService;
use OCA\Talk\Service\RoomService;
use OCP\App\IAppManager;
use OCP\AppFramework\Services\IAppConfig;
use OCP\Http\Client\IResponse;
use OCP\L10N\IFactory;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\MockObject\MockObject;
use Psr\Log\LoggerInterface;
use Test\TestCase;

class LiveTranscriptionServiceTest extends TestCase {
	protected IAppConfig&MockObject $appConfig;
	protected IAppManager&MockObject $appManager;
	protected LoggerInterface&MockObject $logger;
	protected object $appApi;
	protected LiveTranscriptionService $service;

	public function setUp(): void {
		parent::setUp();

		$this->appConfig = $this->createMock(IAppConfig::class);
		$this->appConfig->method('getAppValueString')
			->with(Config::LIVE_TRANSCRIPTION_APP_ID)
			->willReturn('provider_app');

		$this->appManager = $this->createMock(IAppManager::class);
		$this->appManager->method('isEnabledForUser')
			->with('app_api')
			->willReturn(true);

		$this->logger = $this->createMock(LoggerInterface::class);

		// AppAPI is an optional app, so its public functions are faked instead
		// of mocked, and served from the container as the service expects.
		$this->appApi = new class {
			public array $requests = [];
			public array $responses = [];

			public function getExApp(string $appId): ?array {
				return ['enabled' => true];
			}

			public function exAppRequest(string $appId, string $route, ?string $userId, string $method, array $params): IResponse {
				$this->requests[] = [$appId, $route, $userId, $method, $params];
				return $this->responses[$route];
			}
		};
		$this->overwriteService(PublicFunctions::class, $this->appApi);

		$this->service = new LiveTranscriptionService(
			'user1',
			$this->appConfig,
			$this->appManager,
			$this->createMock(IFactory::class),
			$this->createMock(RoomService::class),
			$this->logger,
		);
	}

	public function tearDown(): void {
		$this->restoreService(PublicFunctions::class);

		parent::tearDown();
	}

	protected function setProviderResponse(string $route, mixed $body, int $statusCode = 200): void {
		$response = $this->createMock(IResponse::class);
		$response->method('getStatusCode')
			->willReturn($statusCode);
		$response->method('getHeader')
			->with('Content-Type')
			->willReturn('application/json');
		$response->method('getBody')
			->willReturn(json_encode($body, JSON_THROW_ON_ERROR));

		$this->appApi->responses[$route] = $response;
	}

	protected function getRoom(): Room&MockObject {
		$room = $this->createMock(Room::class);
		$room->method('getToken')
			->willReturn('abcdefgh');
		return $room;
	}

	public function testGetHistoryRequest(): void {
		$this->setProviderResponse('/api/v1/call/history', ['entries' => [], 'head' => 0]);

		$history = $this->service->getHistory($this->getRoom(), 23);

		$this->assertSame([
			['provider_app', '/api/v1/call/history', 'user1', 'GET', ['roomToken' => 'abcdefgh', 'since' => 23]],
		], $this->appApi->requests);
		$this->assertSame(['entries' => [], 'head' => 0], $history);
	}

	public static function dataGetHistory(): array {
		return [
			'final entry' => [
				['entries' => [
					['seq' => 1, 'type' => 'final', 'speakerSessionId' => 'session1', 't' => 1700000000000, 'message' => 'Hello', 'langId' => 'en'],
				], 'head' => 1],
				['entries' => [
					['seq' => 1, 'speakerSessionId' => 'session1', 't' => 1700000000000, 'type' => 'final', 'message' => 'Hello', 'langId' => 'en'],
				], 'head' => 1],
			],
			'join entry' => [
				['entries' => [
					['seq' => 2, 'type' => 'join', 'speakerSessionId' => 'session2', 't' => 1700000000001],
				], 'head' => 2],
				['entries' => [
					['seq' => 2, 'speakerSessionId' => 'session2', 't' => 1700000000001, 'type' => 'join'],
				], 'head' => 2],
			],
			'actor fields' => [
				['entries' => [
					['seq' => 3, 'type' => 'join', 'speakerSessionId' => 'session3', 't' => 1700000000002, 'actorType' => 'users', 'actorId' => 'user3', 'actorDisplayName' => 'User 3'],
				], 'head' => 3],
				['entries' => [
					['seq' => 3, 'speakerSessionId' => 'session3', 't' => 1700000000002, 'type' => 'join', 'actorType' => 'users', 'actorId' => 'user3', 'actorDisplayName' => 'User 3'],
				], 'head' => 3],
			],
			'display name without actor' => [
				['entries' => [
					['seq' => 4, 'type' => 'final', 'speakerSessionId' => 'session4', 't' => 1700000000003, 'message' => 'Hello', 'langId' => 'en', 'actorDisplayName' => 'Guest 4'],
				], 'head' => 4],
				['entries' => [
					['seq' => 4, 'speakerSessionId' => 'session4', 't' => 1700000000003, 'type' => 'final', 'message' => 'Hello', 'langId' => 'en', 'actorDisplayName' => 'Guest 4'],
				], 'head' => 4],
			],
			'fields outside of the contract are dropped' => [
				['entries' => [
					['seq' => 5, 'type' => 'join', 'speakerSessionId' => 'session5', 't' => 1700000000004, 'extra' => 'value'],
				], 'head' => 5, 'extra' => 'value'],
				['entries' => [
					['seq' => 5, 'speakerSessionId' => 'session5', 't' => 1700000000004, 'type' => 'join'],
				], 'head' => 5],
			],
		];
	}

	#[DataProvider('dataGetHistory')]
	public function testGetHistory(array $providerHistory, array $expected): void {
		$this->setProviderResponse('/api/v1/call/history', $providerHistory);

		// The order of the keys is not part of the contract
		$this->assertEquals($expected, $this->service->getHistory($this->getRoom(), 0));
	}

	public function testGetHistoryNotSupported(): void {
		$this->setProviderResponse('/api/v1/call/history', ['detail' => 'Not Found'], 404);

		$this->expectException(LiveTranscriptionHistoryNotSupportedException::class);
		$this->service->getHistory($this->getRoom(), 0);
	}

	public function testGetHistoryProviderError(): void {
		$this->setProviderResponse('/api/v1/call/history', ['error' => 'failed'], 500);

		$this->expectException(LiveTranscriptionAppResponseException::class);
		$this->service->getHistory($this->getRoom(), 0);
	}

	public static function dataGetHistoryWrongStructure(): array {
		return [
			'no entries' => [['head' => 0]],
			'entries not an array' => [['entries' => 'none', 'head' => 0]],
			'no head' => [['entries' => []]],
			'head not an integer' => [['entries' => [], 'head' => '0']],
		];
	}

	#[DataProvider('dataGetHistoryWrongStructure')]
	public function testGetHistoryWrongStructure(array $providerHistory): void {
		$this->setProviderResponse('/api/v1/call/history', $providerHistory);

		$this->logger->expects($this->once())
			->method('error');

		$this->expectException(LiveTranscriptionAppAPIException::class);
		$this->expectExceptionMessage('response-history-wrong-structure');
		$this->service->getHistory($this->getRoom(), 0);
	}

	public static function dataGetHistoryWrongEntry(): array {
		$final = ['seq' => 1, 'type' => 'final', 'speakerSessionId' => 'session1', 't' => 1700000000000, 'message' => 'Hello', 'langId' => 'en'];

		return [
			'not an array' => ['entry'],
			'no seq' => [array_diff_key($final, ['seq' => true])],
			'seq not an integer' => [['seq' => '1'] + $final],
			'no speaker session id' => [array_diff_key($final, ['speakerSessionId' => true])],
			'no timestamp' => [array_diff_key($final, ['t' => true])],
			'no type' => [array_diff_key($final, ['type' => true])],
			'unknown type' => [['type' => 'partial'] + $final],
			'final without message' => [array_diff_key($final, ['message' => true])],
			'final without language' => [array_diff_key($final, ['langId' => true])],
			'actor type without actor id' => [['actorType' => 'users'] + $final],
			'actor id without actor type' => [['actorId' => 'user1'] + $final],
			'actor type not a string' => [['actorType' => 1, 'actorId' => 'user1'] + $final],
			'actor id not a string' => [['actorType' => 'users', 'actorId' => 42] + $final],
			'display name not a string' => [['actorDisplayName' => 42] + $final],
		];
	}

	#[DataProvider('dataGetHistoryWrongEntry')]
	public function testGetHistoryWrongEntry(mixed $entry): void {
		$this->setProviderResponse('/api/v1/call/history', ['entries' => [$entry], 'head' => 1]);

		$this->logger->expects($this->once())
			->method('error');

		$this->expectException(LiveTranscriptionAppAPIException::class);
		$this->expectExceptionMessage('response-history-wrong-entry-structure');
		$this->service->getHistory($this->getRoom(), 0);
	}

	public static function dataIsHistorySupported(): array {
		return [
			'announced' => [['provider_app' => ['version' => '1.0.0', 'features' => ['live_transcription', 'live_transcription_history']]], 200, true],
			'not announced' => [['provider_app' => ['version' => '1.0.0', 'features' => ['live_transcription']]], 200, false],
			'no features' => [['provider_app' => ['version' => '1.0.0']], 200, false],
			'no capabilities route' => [['detail' => 'Not Found'], 404, false],
		];
	}

	#[DataProvider('dataIsHistorySupported')]
	public function testIsHistorySupported(array $capabilities, int $statusCode, bool $expected): void {
		$this->setProviderResponse('/capabilities', $capabilities, $statusCode);

		$this->assertSame($expected, $this->service->isHistorySupported());
	}

	public function testIsHistorySupportedCapabilitiesUnderAnotherAppId(): void {
		$this->setProviderResponse('/capabilities', ['live_transcription' => ['features' => ['live_transcription_history']]]);

		$this->expectException(LiveTranscriptionAppAPIException::class);
		$this->expectExceptionMessage('response-capabilities-wrong-structure');
		$this->service->isHistorySupported();
	}
}
