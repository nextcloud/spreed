<?php

declare(strict_types=1);
/**
 * SPDX-FileCopyrightText: 2026 Nextcloud GmbH and Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\Talk\Tests\php\Controller;

use GuzzleHttp\Exception\ClientException;
use GuzzleHttp\Psr7\Request;
use GuzzleHttp\Psr7\Response;
use OCA\Talk\Config;
use OCA\Talk\Controller\RoomController;
use OCA\Talk\Exceptions\RoomProperty\UploadsWithoutStorageException;
use OCA\Talk\Matrix\Service\SendException;
use OCA\Talk\Matrix\Service\SendService;
use OCA\Talk\Model\Attendee;
use OCA\Talk\Participant;
use OCA\Talk\Room;
use OCA\Talk\Service\ParticipantService;
use OCA\Talk\Service\RoomService;
use OCA\Talk\Service\UploadsWithoutStorageService;
use OCP\AppFramework\Http;
use OCP\EventDispatcher\IEventDispatcher;
use OCP\Files\NotFoundException;
use OCP\Http\Client\IClient;
use OCP\Http\Client\IClientService;
use OCP\Log\Audit\CriticalActionPerformedEvent;
use PHPUnit\Framework\MockObject\MockObject;
use Test\TestCase;

class RoomControllerTest extends TestCase {
	private ParticipantService&MockObject $participantService;
	private SendService&MockObject $sendService;
	private Config&MockObject $talkConfig;
	private IEventDispatcher&MockObject $dispatcher;
	private RoomService&MockObject $roomService;
	private UploadsWithoutStorageService&MockObject $uploadsWithoutStorageService;
	private Room&MockObject $room;
	private Participant&MockObject $participant;
	private RoomController $controller;

	protected function setUp(): void {
		parent::setUp();
		$this->participantService = $this->createMock(ParticipantService::class);
		$this->sendService = $this->createMock(SendService::class);
		$this->talkConfig = $this->createMock(Config::class);
		$this->dispatcher = $this->createMock(IEventDispatcher::class);
		$this->roomService = $this->createMock(RoomService::class);
		$this->uploadsWithoutStorageService = $this->createMock(UploadsWithoutStorageService::class);
		$this->room = $this->createMock(Room::class);
		$this->participant = $this->createMock(Participant::class);

		$arguments = [];
		foreach ((new \ReflectionClass(RoomController::class))->getConstructor()->getParameters() as $parameter) {
			$type = (string)$parameter->getType();
			$arguments[] = match ($parameter->getName()) {
				'appName' => 'spreed',
				'userId' => 'alice',
				default => match ($type) {
					ParticipantService::class => $this->participantService,
					SendService::class => $this->sendService,
					Config::class => $this->talkConfig,
					IEventDispatcher::class => $this->dispatcher,
					RoomService::class => $this->roomService,
					UploadsWithoutStorageService::class => $this->uploadsWithoutStorageService,
					default => $this->createMock($type),
				},
			};
		}
		$this->controller = new RoomController(...$arguments);
		$this->controller->setRoom($this->room);
		$this->controller->setParticipant($this->participant);
	}

	public function testNotificationLevelOfMatrixConversation(): void {
		$this->room->method('getObjectType')->willReturn(Room::OBJECT_TYPE_MATRIX);
		$this->participantService->expects(self::once())->method('updateNotificationLevel')->with($this->participant, Participant::NOTIFY_NEVER);
		$this->sendService->expects(self::once())
			->method('setNotificationLevel')
			->with($this->room, $this->participant, Participant::NOTIFY_NEVER)
			->willThrowException(new SendException('matrix', Http::STATUS_BAD_GATEWAY));

		self::assertSame(Http::STATUS_OK, $this->controller->setNotificationLevel(Participant::NOTIFY_NEVER)->getStatus());
	}

	public function testInvalidNotificationLevelIsNotSentToMatrix(): void {
		$this->room->method('getObjectType')->willReturn(Room::OBJECT_TYPE_MATRIX);
		$this->participantService->method('updateNotificationLevel')->willThrowException(new \InvalidArgumentException('level'));
		$this->sendService->expects(self::never())->method('setNotificationLevel');

		self::assertSame(Http::STATUS_BAD_REQUEST, $this->controller->setNotificationLevel(Participant::NOTIFY_DEFAULT)->getStatus());
	}

	public function testExternalCallPolicyRemovalIsLogged(): void {
		$this->talkConfig->method('isExternalCallServiceConfigured')->willReturn(true);
		$this->talkConfig->method('getExternalCallService')->willReturn('https://example.com/{meetingId}');
		$this->room->method('getObjectType')->willReturn(Room::OBJECT_TYPE_EXTERNAL_CALL);
		$this->room->method('getObjectId')->willReturn('meeting');
		$this->room->method('getToken')->willReturn('abcdef');
		$attendee = new Attendee();
		$attendee->setActorType(Attendee::ACTOR_USERS);
		$attendee->setActorId('alice');
		$this->participant->method('getAttendee')->willReturn($attendee);

		$client = $this->createMock(IClient::class);
		$client->method('get')->willThrowException(new ClientException('forbidden', new Request('GET', 'https://example.com/meeting'), new Response(Http::STATUS_FORBIDDEN)));
		$clientService = $this->createMock(IClientService::class);
		$clientService->method('newClient')->willReturn($client);
		$this->overwriteService(IClientService::class, $clientService);

		$this->participantService->expects(self::once())->method('removeAttendee');
		$this->dispatcher->expects(self::once())
			->method('dispatchTyped')
			->with($this->callback(fn (CriticalActionPerformedEvent $event): bool => $event->getOperation() === 'spreed.external_call_policy.participant_removed'
				&& $event->getParameters() === ['actorType' => 'users', 'actorId' => 'alice', 'token' => 'abcdef', 'objectId' => 'meeting']));

		try {
			self::assertSame(Http::STATUS_FORBIDDEN, $this->controller->getExternalCallUrl()->getStatus());
		} finally {
			$this->restoreService(IClientService::class);
		}
	}

	public static function dataTeamConversationActions(): array {
		return [
			'adding a participant' => ['addParticipantToRoom', ['bob', 'users']],
			'leaving' => ['removeSelfFromRoom', []],
			'removing a participant' => ['removeAttendeeFromRoom', [2]],
			'promoting' => ['promoteModerator', [2]],
			'demoting' => ['demoteModerator', [2]],
		];
	}

	#[\PHPUnit\Framework\Attributes\DataProvider('dataTeamConversationActions')]
	public function testTeamConversationActionsAreRefused(string $method, array $arguments): void {
		$this->room->method('getType')->willReturn(Room::TYPE_GROUP);
		$this->room->method('getObjectType')->willReturn(Room::OBJECT_TYPE_TEAM);
		$this->participant->method('getAttendee')->willReturn(Attendee::fromRow(['id' => 1, 'actor_type' => Attendee::ACTOR_USERS, 'actor_id' => 'alice', 'participant_type' => Participant::OWNER]));
		$this->participantService->expects(self::never())->method('addUsers');
		$this->participantService->expects(self::never())->method('removeUser');
		$this->participantService->expects(self::never())->method('removeAttendee');
		$target = $this->createMock(Participant::class);
		$target->method('getAttendee')->willReturn(Attendee::fromRow(['id' => 2, 'actor_type' => Attendee::ACTOR_USERS, 'actor_id' => 'bob', 'participant_type' => Participant::USER]));
		$this->participantService->method('getParticipantByAttendeeId')->willReturn($target);
		$this->participantService->expects(self::never())->method('updateParticipantTypeByModerator');

		$response = $this->controller->$method(...$arguments);

		self::assertSame(Http::STATUS_BAD_REQUEST, $response->getStatus());
		self::assertSame(['error' => 'room-type'], $response->getData());
	}

	public function testAllowUploadsWithoutStorage(): void {
		$this->uploadsWithoutStorageService->expects(self::once())
			->method('allowUploads')
			->with($this->participant, $this->room);

		self::assertSame(Http::STATUS_OK, $this->controller->setUploadsWithoutStorage(true)->getStatus());
	}

	public function testAllowUploadsWithoutStorageRefused(): void {
		$this->uploadsWithoutStorageService->method('allowUploads')
			->willThrowException(new UploadsWithoutStorageException(UploadsWithoutStorageException::REASON_STORAGE));

		$response = $this->controller->setUploadsWithoutStorage(true);
		self::assertSame(Http::STATUS_BAD_REQUEST, $response->getStatus());
		self::assertSame(['error' => 'storage'], $response->getData());
	}

	public function testStopUploadsWithoutStorage(): void {
		$this->uploadsWithoutStorageService->expects(self::never())->method('allowUploads');
		$this->roomService->expects(self::once())->method('setGuestsFolder')->with($this->room, '', 0);

		self::assertSame(Http::STATUS_OK, $this->controller->setUploadsWithoutStorage(false)->getStatus());
	}

	public function testGetUploadsWithoutStorage(): void {
		$this->uploadsWithoutStorageService->method('getGuestsFolderLocation')
			->with($this->room, $this->participant)
			->willReturn(['owner' => 'Alice', 'path' => null]);

		$response = $this->controller->getUploadsWithoutStorage();
		self::assertSame(Http::STATUS_OK, $response->getStatus());
		self::assertSame(['owner' => 'Alice', 'path' => null], $response->getData());
	}

	public function testGetUploadsWithoutStorageWhenOff(): void {
		$this->uploadsWithoutStorageService->method('getGuestsFolderLocation')
			->willThrowException(new NotFoundException());

		self::assertSame(Http::STATUS_NOT_FOUND, $this->controller->getUploadsWithoutStorage()->getStatus());
	}
}
