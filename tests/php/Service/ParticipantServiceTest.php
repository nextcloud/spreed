<?php

declare(strict_types=1);
/**
 * SPDX-FileCopyrightText: 2022 Nextcloud GmbH and Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\Talk\Tests\php\Service;

use OCA\Talk\Config;
use OCA\Talk\Events\BeforeAttendeesAddedEvent;
use OCA\Talk\Exceptions\ForbiddenException;
use OCA\Talk\Federation\BackendNotifier;
use OCA\Talk\Model\Attendee;
use OCA\Talk\Model\AttendeeMapper;
use OCA\Talk\Model\Session;
use OCA\Talk\Model\SessionMapper;
use OCA\Talk\Participant;
use OCA\Talk\Room;
use OCA\Talk\Service\MembershipService;
use OCA\Talk\Service\ParticipantService;
use OCA\Talk\Service\SessionService;
use OCA\Talk\Service\SIPDialOutService;
use OCP\AppFramework\Db\DoesNotExistException;
use OCP\AppFramework\Utility\ITimeFactory;
use OCP\EventDispatcher\Event;
use OCP\EventDispatcher\IEventDispatcher;
use OCP\Federation\ICloudIdManager;
use OCP\ICacheFactory;
use OCP\IDBConnection;
use OCP\IGroup;
use OCP\IGroupManager;
use OCP\IUserManager;
use OCP\Log\Audit\CriticalActionPerformedEvent;
use OCP\Security\ISecureRandom;
use OCP\UserStatus\IManager;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\MockObject\MockObject;
use Psr\Log\LoggerInterface;
use Test\TestCase;

#[Group('DB')]
class ParticipantServiceTest extends TestCase {
	protected Config&MockObject $talkConfig;
	protected ?AttendeeMapper $attendeeMapper = null;
	protected ?SessionMapper $sessionMapper = null;
	protected SessionService&MockObject $sessionService;
	protected ISecureRandom&MockObject $secureRandom;
	protected IEventDispatcher&MockObject $dispatcher;
	protected IUserManager&MockObject $userManager;
	protected ICloudIdManager&MockObject $cloudIdManager;
	protected IGroupManager&MockObject $groupManager;
	protected MembershipService&MockObject $membershipService;
	protected BackendNotifier&MockObject $federationBackendNotifier;
	protected ITimeFactory&MockObject $time;
	protected ICacheFactory&MockObject $cacheFactory;
	protected IManager&MockObject $userStatusManager;
	private ?ParticipantService $service = null;
	protected LoggerInterface&MockObject $logger;

	public function setUp(): void {
		parent::setUp();

		$this->talkConfig = $this->createMock(Config::class);
		$this->attendeeMapper = new AttendeeMapper(\OCP\Server::get(IDBConnection::class));
		$this->sessionMapper = new SessionMapper(\OCP\Server::get(IDBConnection::class));
		$this->sessionService = $this->createMock(SessionService::class);
		$this->secureRandom = $this->createMock(ISecureRandom::class);
		$this->dispatcher = $this->createMock(IEventDispatcher::class);
		$this->userManager = $this->createMock(IUserManager::class);
		$this->cloudIdManager = $this->createMock(ICloudIdManager::class);
		$this->groupManager = $this->createMock(IGroupManager::class);
		$this->membershipService = $this->createMock(MembershipService::class);
		$this->federationBackendNotifier = $this->createMock(BackendNotifier::class);
		$this->time = $this->createMock(ITimeFactory::class);
		$this->cacheFactory = $this->createMock(ICacheFactory::class);
		$this->userStatusManager = $this->createMock(IManager::class);
		$this->logger = $this->createMock(LoggerInterface::class);
		$this->service = new ParticipantService(
			$this->talkConfig,
			$this->attendeeMapper,
			$this->sessionMapper,
			$this->sessionService,
			$this->secureRandom,
			\OCP\Server::get(IDBConnection::class),
			$this->dispatcher,
			$this->userManager,
			$this->cloudIdManager,
			$this->groupManager,
			$this->membershipService,
			$this->federationBackendNotifier,
			$this->time,
			$this->cacheFactory,
			$this->userStatusManager,
			$this->logger
		);
	}

	public function tearDown(): void {
		try {
			$attendee = $this->attendeeMapper->findByActor(123456789, Attendee::ACTOR_USERS, 'test');
			$this->sessionMapper->deleteByAttendeeId($attendee->getId());
			$this->attendeeMapper->delete($attendee);
		} catch (DoesNotExistException) {
		}

		parent::tearDown();
	}

	public function testGetParticipantsByNotificationLevel(): void {
		$attendee = new Attendee();
		$attendee->setActorType(Attendee::ACTOR_USERS);
		$attendee->setActorId('test');
		$attendee->setRoomId(123456789);
		$attendee->setNotificationLevel(Participant::NOTIFY_MENTION);
		$this->attendeeMapper->insert($attendee);

		$session1 = new Session();
		$session1->setAttendeeId($attendee->getId());
		$session1->setSessionId(self::getUniqueID('session1'));
		$this->sessionMapper->insert($session1);

		$session2 = new Session();
		$session2->setAttendeeId($attendee->getId());
		$session2->setSessionId(self::getUniqueID('session2'));
		$this->sessionMapper->insert($session2);

		$room = $this->createMock(Room::class);
		$room->method('getId')
			->willReturn(123456789);
		$participants = $this->service->getParticipantsByNotificationLevel($room, Participant::NOTIFY_MENTION);
		self::assertCount(1, $participants);
	}

	public function testLastCommonReadChatMessageIncludesMatrixUsers(): void {
		$attendees = [];
		foreach ([[Attendee::ACTOR_USERS, 'test', 50], [Attendee::ACTOR_MATRIX, '@bob:example.org', 30], [Attendee::ACTOR_GUESTS, 'guest', 10]] as [$actorType, $actorId, $lastRead]) {
			$attendee = new Attendee();
			$attendee->setActorType($actorType);
			$attendee->setActorId($actorId);
			$attendee->setRoomId(123456789);
			$attendee->setLastReadMessage($lastRead);
			$attendees[] = $this->attendeeMapper->insert($attendee);
		}

		try {
			$room = $this->createMock(Room::class);
			$room->method('getId')->willReturn(123456789);
			self::assertSame(30, $this->service->getLastCommonReadChatMessage($room));
			self::assertSame([123456789 => 30], $this->service->getLastCommonReadChatMessageForMultipleRooms([123456789]));
		} finally {
			foreach ($attendees as $attendee) {
				if ($attendee->getActorType() !== Attendee::ACTOR_USERS) {
					$this->attendeeMapper->delete($attendee);
				}
			}
		}
	}

	public function testInviteEmailAddressThrowsForClassifiedRoom(): void {
		$room = $this->createMock(Room::class);
		$room->method('isClassified')
			->willReturn(true);

		$this->expectException(\InvalidArgumentException::class);
		$this->expectExceptionMessage('classified');

		$this->service->inviteEmailAddress($room, hash('sha256', 'guest@example.tld'), 'guest@example.tld');
	}

	private function vetoAttendee(string $actorType): void {
		$this->dispatcher->method('dispatchTyped')
			->willReturnCallback(function (Event $event) use ($actorType): void {
				if ($event instanceof BeforeAttendeesAddedEvent && $event->getAttendees()[0]->getActorType() === $actorType) {
					throw new ForbiddenException('vetoed');
				}
			});
	}

	public function testAddGroupCanBeVetoed(): void {
		$room = $this->createMock(Room::class);
		$room->method('getId')->willReturn(123456789);
		$group = $this->createMock(IGroup::class);
		$group->method('getGID')->willReturn('vetoed');
		$group->method('getUsers')->willReturn([]);
		$this->vetoAttendee(Attendee::ACTOR_GROUPS);

		try {
			$this->service->addGroup($room, $group);
			self::fail('The group was added');
		} catch (ForbiddenException) {
		}

		$this->expectException(DoesNotExistException::class);
		$this->attendeeMapper->findByActor(123456789, Attendee::ACTOR_GROUPS, 'vetoed');
	}

	public function testInviteEmailAddressCanBeVetoed(): void {
		$room = $this->createMock(Room::class);
		$room->method('getId')->willReturn(123456789);
		$this->vetoAttendee(Attendee::ACTOR_EMAILS);

		try {
			$this->service->inviteEmailAddress($room, hash('sha256', 'guest@example.tld'), 'guest@example.tld');
			self::fail('The email address was invited');
		} catch (ForbiddenException) {
		}

		$this->expectException(DoesNotExistException::class);
		$this->attendeeMapper->findByActor(123456789, Attendee::ACTOR_EMAILS, hash('sha256', 'guest@example.tld'));
	}

	public function testStartDialOutRequestThrowsForClassifiedRoom(): void {
		$room = $this->createMock(Room::class);
		$room->method('isClassified')
			->willReturn(true);

		$dialOutService = $this->createMock(SIPDialOutService::class);
		$dialOutService->expects(self::never())
			->method('sendDialOutRequestToBackend');

		$this->expectException(\InvalidArgumentException::class);
		$this->expectExceptionMessage('classified');

		$this->service->startDialOutRequest($dialOutService, $room, 1, '+491601234567');
	}

	public function testUpdateAllPermissionsLogsCriticalAction(): void {
		$room = $this->createMock(Room::class);
		$room->method('getId')->willReturn(-1);
		$room->method('getToken')->willReturn('abcdef');

		$this->dispatcher->expects($this->once())
			->method('dispatchTyped')
			->with($this->callback(fn (CriticalActionPerformedEvent $event): bool => $event->getOperation() === 'spreed.participant_permissions.changed'
				&& $event->getLogMessage() === 'Permissions of all participants in conversation "{token}" were changed (method: {method}, permissions: {permissions})'
				&& $event->getParameters() === ['token' => 'abcdef', 'method' => Attendee::PERMISSIONS_MODIFY_SET, 'permissions' => 254]));

		$this->service->updateAllPermissions($room, Attendee::PERMISSIONS_MODIFY_SET, 254);
	}
}
