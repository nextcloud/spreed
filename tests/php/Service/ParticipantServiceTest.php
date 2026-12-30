<?php

declare(strict_types=1);
/**
 * SPDX-FileCopyrightText: 2022 Nextcloud GmbH and Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\Talk\Tests\php\Service;

use OCA\Talk\Config;
use OCA\Talk\Federation\BackendNotifier;
use OCA\Talk\Manager;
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
use OCP\DB\QueryBuilder\IQueryBuilder;
use OCP\EventDispatcher\IEventDispatcher;
use OCP\Federation\ICloudIdManager;
use OCP\ICacheFactory;
use OCP\IDBConnection;
use OCP\IGroupManager;
use OCP\IUserManager;
use OCP\Log\Audit\CriticalActionPerformedEvent;
use OCP\Security\ISecureRandom;
use OCP\UserStatus\IManager;
use PHPUnit\Framework\Attributes\DataProvider;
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

	public static function dataLastCommonReadChatMessage(): array {
		return [
			'nobody' => [[], 0],
			'only a guest' => [[[Attendee::ACTOR_GUESTS, 'guest', 10, Participant::PRIVACY_PUBLIC]], 0],
			'lowest of the users' => [[
				[Attendee::ACTOR_USERS, 'test', 50, Participant::PRIVACY_PUBLIC],
				[Attendee::ACTOR_USERS, 'test2', 40, Participant::PRIVACY_PUBLIC],
			], 40],
			'private read status is ignored' => [[
				[Attendee::ACTOR_USERS, 'test', 50, Participant::PRIVACY_PUBLIC],
				[Attendee::ACTOR_USERS, 'test2', 40, Participant::PRIVACY_PRIVATE],
			], 50],
			'user did not read anything' => [[
				[Attendee::ACTOR_USERS, 'test', 0, Participant::PRIVACY_PUBLIC],
				[Attendee::ACTOR_MATRIX, '@bob:example.org', 30, Participant::PRIVACY_PUBLIC],
			], 0],
			'Matrix user is behind' => [[
				[Attendee::ACTOR_USERS, 'test', 50, Participant::PRIVACY_PUBLIC],
				[Attendee::ACTOR_MATRIX, '@bob:example.org', 30, Participant::PRIVACY_PUBLIC],
				[Attendee::ACTOR_GUESTS, 'guest', 10, Participant::PRIVACY_PUBLIC],
			], 30],
			'Matrix user is ahead' => [[
				[Attendee::ACTOR_USERS, 'test', 30, Participant::PRIVACY_PUBLIC],
				[Attendee::ACTOR_MATRIX, '@bob:example.org', 50, Participant::PRIVACY_PUBLIC],
			], 30],
		];
	}

	/**
	 * @param list<array{0: string, 1: string, 2: int, 3: int}> $attendees
	 */
	#[DataProvider('dataLastCommonReadChatMessage')]
	public function testLastCommonReadChatMessage(array $attendees, int $expected): void {
		$roomIds = [];
		try {
			foreach ([[$attendees, $expected], [[[Attendee::ACTOR_USERS, 'test', 5, Participant::PRIVACY_PUBLIC]], 5]] as [$roomAttendees, $expectedInRoom]) {
				$room = \OCP\Server::get(Manager::class)->createRoom(Room::TYPE_GROUP);
				$roomIds[] = $room->getId();
				foreach ($roomAttendees as [$actorType, $actorId, $lastRead, $readPrivacy]) {
					$attendee = new Attendee();
					$attendee->setActorType($actorType);
					$attendee->setActorId($actorId);
					$attendee->setRoomId($room->getId());
					$attendee->setLastReadMessage($lastRead);
					$attendee->setReadPrivacy($readPrivacy);
					$this->attendeeMapper->insert($attendee);
				}
				self::assertSame($expectedInRoom, $this->service->getLastCommonReadChatMessage($room));
			}

			self::assertSame(
				[$roomIds[1] => 5, $roomIds[0] => $expected],
				$this->service->getLastCommonReadChatMessageForMultipleRooms(array_reverse($roomIds)),
			);
		} finally {
			foreach (['talk_attendees' => 'room_id', 'talk_rooms' => 'id'] as $table => $column) {
				$delete = \OCP\Server::get(IDBConnection::class)->getQueryBuilder();
				$delete->delete($table)
					->where($delete->expr()->in($column, $delete->createNamedParameter($roomIds, IQueryBuilder::PARAM_INT_ARRAY)));
				$delete->executeStatement();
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
