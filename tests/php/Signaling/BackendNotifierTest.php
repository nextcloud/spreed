<?php

declare(strict_types=1);
/**
 * SPDX-FileCopyrightText: 2026 Nextcloud GmbH and Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\Talk\Tests\php\Signaling;

use OCA\Talk\Config;
use OCA\Talk\Model\Attendee;
use OCA\Talk\Room;
use OCA\Talk\Service\ParticipantService;
use OCA\Talk\Signaling\BackendNotifier;
use OCA\Talk\Signaling\Manager;
use OCA\Talk\Signaling\RoomPropertiesHelper;
use OCP\AppFramework\Services\IAppConfig;
use OCP\Http\Client\IClientService;
use OCP\Http\Client\IResponse;
use OCP\IURLGenerator;
use OCP\Security\ISecureRandom;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\MockObject\MockObject;
use Psr\Log\LoggerInterface;
use Test\TestCase;

class BackendNotifierTest extends TestCase {
	private LoggerInterface&MockObject $logger;
	private BackendNotifier $backendNotifier;

	public function setUp(): void {
		parent::setUp();
		$this->logger = $this->createMock(LoggerInterface::class);
		$this->backendNotifier = new BackendNotifier(
			$this->createMock(Config::class),
			$this->createMock(IAppConfig::class),
			$this->logger,
			$this->createMock(IClientService::class),
			$this->createMock(ISecureRandom::class),
			$this->createMock(Manager::class),
			$this->createMock(ParticipantService::class),
			$this->createMock(IURLGenerator::class),
			$this->createMock(RoomPropertiesHelper::class),
		);
	}

	public static function dataSendRoomMessageLog(): array {
		return [
			'chat message' => [
				['type' => 'chat', 'chat' => ['refresh' => true, 'comment' => ['id' => 42, 'actorDisplayName' => 'Alice', 'message' => 'Secret', 'parent' => ['message' => 'Secret parent']]]],
				['type' => 'chat', 'chat' => ['refresh' => true, 'comment' => '[redacted #42]']],
			],
			'chat refresh' => [
				['type' => 'chat', 'chat' => ['refresh' => true]],
				['type' => 'chat', 'chat' => ['refresh' => true]],
			],
			'recording' => [
				['type' => 'recording', 'recording' => ['status' => 1]],
				['type' => 'recording', 'recording' => ['status' => 1]],
			],
		];
	}

	#[DataProvider('dataSendRoomMessageLog')]
	public function testSendRoomMessageLog(array $message, array $expected): void {
		$room = $this->createMock(Room::class);
		$room->method('getToken')->willReturn('token');

		$this->logger->expects($this->once())
			->method('debug')
			->with('Send room message: {token} {message} ({duration})', $this->callback(function (array $context) use ($expected): bool {
				$this->assertSame($expected, $context['message']);
				return true;
			}));

		$this->backendNotifier->sendRoomMessage($room, $message);
	}

	public static function dataAttendeesChanged(): array {
		$federated = [Attendee::ACTOR_FEDERATED_USERS, 'bob@remote.test'];
		$local = [Attendee::ACTOR_USERS, 'alice'];
		$group = [Attendee::ACTOR_GROUPS, 'staff'];

		$cases = [];
		foreach (['roomInvited' => 'invite', 'roomsDisinvited' => 'disinvite'] as $method => $type) {
			$cases[$type . ' federated user'] = [$method, true, [$federated], [
				'type' => 'update',
				'update' => [
					'properties' => ['participant-list' => 'refresh'],
				],
			]];
			$cases[$type . ' group'] = [$method, true, [$group], null];
			$cases[$type . ' local and federated user'] = [$method, true, [$local, $federated], [
				'type' => $type,
				$type => [
					'userids' => ['alice'],
					'properties' => ['participant-list' => 'refresh'],
				],
			]];
			$cases[$type . ' federated user without changed-users'] = [$method, false, [$federated], [
				'type' => $type,
				$type => [
					'userids' => [],
					'properties' => ['participant-list' => 'refresh'],
					'alluserids' => ['alice', 'bob@remote.test'],
				],
			]];
		}
		return $cases;
	}

	#[DataProvider('dataAttendeesChanged')]
	public function testAttendeesChanged(string $method, bool $changedUsers, array $actors, ?array $expected): void {
		$room = $this->createMock(Room::class);
		$room->method('getToken')->willReturn('token');

		$attendees = [];
		foreach ($actors as [$actorType, $actorId]) {
			$attendee = new Attendee();
			$attendee->setActorType($actorType);
			$attendee->setActorId($actorId);
			$attendees[] = $attendee;
		}

		$config = $this->createMock(Config::class);
		$config->method('getSignalingMode')->willReturn(Config::SIGNALING_EXTERNAL);
		$config->method('getSignalingServers')->willReturn([['server' => 'https://signaling.test', 'verify' => true]]);
		$config->method('getSignalingSecret')->willReturn('secret');

		$appConfig = $this->createMock(IAppConfig::class);
		$appConfig->method('getAppValueBool')->willReturn($changedUsers);

		$participantService = $this->createMock(ParticipantService::class);
		$participantService->method('getParticipantUserIdsAndFederatedUserCloudIds')
			->willReturn(['bob@remote.test', 'alice']);

		$roomPropertiesHelper = $this->createMock(RoomPropertiesHelper::class);
		$roomPropertiesHelper->method('getPropertiesForSignaling')
			->with($room, '', false)
			->willReturn(['participant-list' => 'refresh']);

		$backendNotifier = $this->getMockBuilder(BackendNotifier::class)
			->setConstructorArgs([
				$config,
				$appConfig,
				$this->logger,
				$this->createMock(IClientService::class),
				$this->createMock(ISecureRandom::class),
				$this->createMock(Manager::class),
				$participantService,
				$this->createMock(IURLGenerator::class),
				$roomPropertiesHelper,
			])
			->onlyMethods(['doRequest'])
			->getMock();

		$requests = [];
		$backendNotifier->method('doRequest')
			->willReturnCallback(function (string $url, array $params) use (&$requests): ?IResponse {
				$requests[] = json_decode($params['body'], true, 512, JSON_THROW_ON_ERROR);
				return null;
			});

		$backendNotifier->$method($room, $attendees);

		$this->assertSame($expected === null ? [] : [$expected], $requests);
	}
}
