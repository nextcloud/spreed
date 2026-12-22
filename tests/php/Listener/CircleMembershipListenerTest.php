<?php

declare(strict_types=1);
/**
 * SPDX-FileCopyrightText: 2026 Nextcloud GmbH and Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\Talk\Tests\php\Listener;

use OCA\Circles\Events\AddingCircleMemberEvent;
use OCA\Circles\Events\ChangingCircleOwnerEvent;
use OCA\Circles\Model\Circle;
use OCA\Circles\Model\FederatedUser;
use OCA\Circles\Model\Member;
use OCA\Talk\Events\AAttendeeRemovedEvent;
use OCA\Talk\Exceptions\ParticipantNotFoundException;
use OCA\Talk\Listener\CircleMembershipListener;
use OCA\Talk\Manager;
use OCA\Talk\Model\Attendee;
use OCA\Talk\Participant;
use OCA\Talk\Room;
use OCA\Talk\Service\BanService;
use OCA\Talk\Service\ParticipantService;
use OCP\App\IAppManager;
use OCP\IGroupManager;
use OCP\ISession;
use OCP\IUser;
use OCP\IUserManager;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\MockObject\MockObject;
use Psr\Log\LoggerInterface;
use Test\TestCase;

class CircleMembershipListenerTest extends TestCase {
	protected Manager&MockObject $manager;
	protected ParticipantService&MockObject $participantService;
	protected IUserManager&MockObject $userManager;
	protected ISession&MockObject $session;
	/** @var array<string, mixed> Values of the session */
	protected array $sessionValues = [];
	protected CircleMembershipListener $listener;

	public function setUp(): void {
		parent::setUp();
		$this->manager = $this->createMock(Manager::class);
		$this->participantService = $this->createMock(ParticipantService::class);
		// No further group or team memberships that keep the user in the room
		$appManager = $this->createMock(IAppManager::class);
		$appManager->method('isEnabledForUser')->willReturn(false);
		$groupManager = $this->createMock(IGroupManager::class);
		$groupManager->method('getUserGroupIds')->willReturn([]);
		$this->userManager = $this->createMock(IUserManager::class);
		$this->session = $this->createMock(ISession::class);
		$this->session->method('set')->willReturnCallback(function (string $key, mixed $value): void {
			$this->sessionValues[$key] = $value;
		});
		$this->session->method('remove')->willReturnCallback(function (string $key): void {
			unset($this->sessionValues[$key]);
		});

		$this->listener = new CircleMembershipListener(
			$this->manager,
			$appManager,
			$groupManager,
			$this->participantService,
			$this->createMock(BanService::class),
			$this->createMock(LoggerInterface::class),
			$this->userManager,
			$this->session,
		);
	}

	public static function dataRemovedFromTheTeam(): array {
		return [
			'team conversation, moderator' => [Room::OBJECT_TYPE_TEAM, Participant::MODERATOR, true],
			'team conversation, owner' => [Room::OBJECT_TYPE_TEAM, Participant::OWNER, true],
			'team conversation, user' => [Room::OBJECT_TYPE_TEAM, Participant::USER, true],
			// Other conversations with the team as participant: moderators stay
			'other conversation, moderator' => ['', Participant::MODERATOR, false],
			'other conversation, user' => ['', Participant::USER, true],
		];
	}

	#[DataProvider('dataRemovedFromTheTeam')]
	public function testMembersLeavingTheTeamAreRemoved(string $objectType, int $participantType, bool $removed): void {
		$room = $this->createMock(Room::class);
		$room->method('getId')->willReturn(42);
		$room->method('getObjectType')->willReturn($objectType);
		$user = $this->createMock(IUser::class);
		$user->method('getUID')->willReturn('alice');
		$participant = $this->createMock(Participant::class);
		$participant->method('getAttendee')->willReturn(Attendee::fromRow([
			'actor_type' => Attendee::ACTOR_USERS,
			'actor_id' => 'alice',
			'participant_type' => $participantType,
		]));
		$this->participantService->method('getParticipant')->with($room, 'alice')->willReturn($participant);

		$this->participantService->expects($removed ? $this->once() : $this->never())
			->method('removeUser')
			->with($room, $user, AAttendeeRemovedEvent::REASON_REMOVED);

		self::invokePrivate($this->listener, 'removeFromRoomsUnlessStillLinked', [[$room], $user]);
	}

	public static function dataLevelChangedInTheTeam(): array {
		return [
			'user to moderator' => [Participant::MODERATOR, Participant::USER, true],
			'self-joined to moderator' => [Participant::MODERATOR, Participant::USER_SELF_JOINED, true],
			'user to owner' => [Participant::OWNER, Participant::USER, true],
			'moderator to owner' => [Participant::OWNER, Participant::MODERATOR, true],
			'owner to moderator' => [Participant::MODERATOR, Participant::OWNER, true],
			'owner to user' => [Participant::USER, Participant::OWNER, true],
			'moderator to user' => [Participant::USER, Participant::MODERATOR, true],
		];
	}

	#[DataProvider('dataLevelChangedInTheTeam')]
	public function testLevelChangesInTheTeamAreMirrored(int $newType, int $participantType, bool $updated): void {
		$teamRoom = $this->createMock(Room::class);
		$teamRoom->method('getObjectType')->willReturn(Room::OBJECT_TYPE_TEAM);
		// Only the team conversation follows the levels of the team
		$otherRoom = $this->createMock(Room::class);
		$otherRoom->method('getObjectType')->willReturn('');
		$this->manager->method('getRoomsForActor')
			->with(Attendee::ACTOR_CIRCLES, 'team')
			->willReturn([$teamRoom, $otherRoom]);

		$participant = $this->createMock(Participant::class);
		$participant->method('getAttendee')->willReturn(Attendee::fromRow([
			'actor_type' => Attendee::ACTOR_USERS,
			'actor_id' => 'alice',
			'participant_type' => $participantType,
		]));
		$this->participantService->method('getParticipant')->with($teamRoom, 'alice')->willReturn($participant);

		$this->participantService->expects($updated ? $this->once() : $this->never())
			->method('updateParticipantType')
			->with($teamRoom, $participant, $newType);

		self::invokePrivate($this->listener, 'setUserTypeInTeamConversations', ['team', 'alice', $newType]);
	}

	private function skipWithoutCircles(): void {
		if (!class_exists(Member::class)) {
			// Only for Talk's unit test CI: the Circles app is not installed there
			$this->markTestSkipped('The Circles app is not installed');
		}
	}

	private function makeMember(string $userId, int $level): Member&MockObject {
		$member = $this->createMock(Member::class);
		$member->method('getUserType')->willReturn(Member::TYPE_USER);
		$member->method('getUserId')->willReturn($userId);
		$member->method('getDisplayName')->willReturn(ucfirst($userId));
		$member->method('getLevel')->willReturn($level);
		return $member;
	}

	private function makeParticipant(string $userId, int $participantType): Participant&MockObject {
		$participant = $this->createMock(Participant::class);
		$participant->method('getAttendee')->willReturn(Attendee::fromRow([
			'actor_type' => Attendee::ACTOR_USERS,
			'actor_id' => $userId,
			'participant_type' => $participantType,
		]));
		return $participant;
	}

	/**
	 * @return list<array{string, int, ?string}> User id, new participant type and acting user of every update, in order
	 */
	private function changeOwner(Member $previousOwner, Member $newOwner, ?Member $initiator = null): array {
		$teamRoom = $this->createMock(Room::class);
		$teamRoom->method('getObjectType')->willReturn(Room::OBJECT_TYPE_TEAM);
		$this->manager->method('getRoomsForActor')
			->with(Attendee::ACTOR_CIRCLES, 'team')
			->willReturn([$teamRoom]);

		$participants = [
			'alice' => $this->makeParticipant('alice', Participant::OWNER),
			'bob' => $this->makeParticipant('bob', Participant::MODERATOR),
		];
		$this->participantService->method('getParticipant')
			->willReturnCallback(static fn (Room $room, string $userId): Participant => $participants[$userId]);

		$updates = [];
		$this->participantService->method('updateParticipantType')
			->willReturnCallback(function (Room $room, Participant $participant, int $participantType) use (&$updates): void {
				$updates[] = [$participant->getAttendee()->getActorId(), $participantType, $this->sessionValues['talk-overwrite-actor-id'] ?? null];
			});

		$circle = $this->createMock(Circle::class);
		$circle->method('getSingleId')->willReturn('team');
		$circle->method('hasInitiator')->willReturn($initiator !== null);
		if ($initiator !== null) {
			$circle->method('getInitiator')->willReturn($initiator);
		}
		$event = $this->createMock(ChangingCircleOwnerEvent::class);
		$event->method('getCircle')->willReturn($circle);
		$event->method('getPreviousOwner')->willReturn($previousOwner);
		$event->method('getNewOwner')->willReturn($newOwner);

		$this->listener->handle($event);
		return $updates;
	}

	public function testNewOwnerOfTheTeamBecomesOwnerOfTheTeamConversation(): void {
		$this->skipWithoutCircles();
		// The owner promoted another member: the former owner is admin of the team now
		$updates = $this->changeOwner($this->makeMember('alice', Member::LEVEL_ADMIN), $this->makeMember('bob', Member::LEVEL_OWNER));

		// New owner first, so the conversation always has an owner. Team admins are owners as well.
		$this->assertSame([['bob', Participant::OWNER, null], ['alice', Participant::OWNER, null]], $updates);
	}

	public function testNewOwnerIsSetWhenTheOwnerLeavesTheTeam(): void {
		$this->skipWithoutCircles();
		// The former owner keeps the owner level until they are removed (RemovingCircleMemberEvent)
		$updates = $this->changeOwner($this->makeMember('alice', Member::LEVEL_OWNER), $this->makeMember('bob', Member::LEVEL_OWNER));

		$this->assertSame(['bob', Participant::OWNER, null], $updates[0]);
	}

	public function testOwnerChangeIsAttributedToTheUserWhoMadeIt(): void {
		$this->skipWithoutCircles();
		$updates = $this->changeOwner(
			$this->makeMember('alice', Member::LEVEL_ADMIN),
			$this->makeMember('bob', Member::LEVEL_OWNER),
			$this->makeMember('alice', Member::LEVEL_OWNER),
		);

		$this->assertSame('alice', $updates[0][2]);
		// Not kept for later changes
		$this->assertSame([], $this->sessionValues);
	}

	public static function dataActorOfAddedMembers(): array {
		return [
			'added by a user' => ['user', ['talk-overwrite-actor-id' => 'alice', 'talk-overwrite-actor-displayname' => 'Alice']],
			'added with occ' => ['occ', ['talk-overwrite-actor-cli' => 'cli']],
			'added by another app' => ['app', ['talk-overwrite-actor-type' => Attendee::ACTOR_GUESTS, 'talk-overwrite-actor-id' => Attendee::ACTOR_ID_SYSTEM]],
			'added through a group' => ['group', ['talk-overwrite-actor-type' => Attendee::ACTOR_GUESTS, 'talk-overwrite-actor-id' => Attendee::ACTOR_ID_SYSTEM]],
			'added through another team' => ['team', ['talk-overwrite-actor-type' => Attendee::ACTOR_GUESTS, 'talk-overwrite-actor-id' => Attendee::ACTOR_ID_SYSTEM]],
			'user without user id' => ['user-without-id', ['talk-overwrite-actor-type' => Attendee::ACTOR_GUESTS, 'talk-overwrite-actor-id' => Attendee::ACTOR_ID_SYSTEM]],
		];
	}

	private function makeInitiator(string $kind, string $class): Member|FederatedUser {
		$initiator = $this->createMock($class);
		[$userType, $userId, $source] = match ($kind) {
			'user' => [Member::TYPE_USER, 'alice', null],
			'user-without-id' => [Member::TYPE_USER, '', null],
			'occ' => [Member::TYPE_APP, 'occ', Member::APP_OCC],
			'app' => [Member::TYPE_APP, 'circles', Member::APP_CIRCLES],
			'group' => [Member::TYPE_GROUP, 'office', null],
			'team' => [Member::TYPE_CIRCLE, 'other-team', null],
		};
		$initiator->method('getUserType')->willReturn($userType);
		$initiator->method('getUserId')->willReturn($userId);
		$initiator->method('getDisplayName')->willReturn(ucfirst($userId));
		if ($source !== null) {
			$basedOn = $this->createMock(Circle::class);
			$basedOn->method('getSource')->willReturn($source);
			$initiator->method('getBasedOn')->willReturn($basedOn);
		} else {
			$initiator->method('getBasedOn')->willReturn(null);
		}
		return $initiator;
	}

	/**
	 * @return array<string, mixed> Session values while the new member was added to the conversation
	 */
	private function addMemberToTeam(Member|FederatedUser|null $initiator, Member|FederatedUser|null $invitedBy = null): array {
		$room = $this->createMock(Room::class);
		$room->method('getId')->willReturn(42);
		$this->manager->method('getRoomsForActor')
			->with(Attendee::ACTOR_CIRCLES, 'team')
			->willReturn([$room]);

		$user = $this->createMock(IUser::class);
		$user->method('getUID')->willReturn('bob');
		$user->method('getDisplayName')->willReturn('Bob');
		$this->userManager->method('get')->with('bob')->willReturn($user);
		$this->participantService->method('getParticipant')->willThrowException(new ParticipantNotFoundException());

		$sessionWhileAdding = null;
		$this->participantService->expects($this->once())
			->method('addUsers')
			->willReturnCallback(function () use (&$sessionWhileAdding): array {
				$sessionWhileAdding = $this->sessionValues;
				return [];
			});

		$basedOn = $this->createMock(Circle::class);
		$basedOn->method('getInheritedMembers')->willReturn([$this->makeMember('bob', Member::LEVEL_MEMBER)]);
		$newMember = $this->makeMember('bob', Member::LEVEL_MEMBER);
		$newMember->method('getBasedOn')->willReturn($basedOn);
		if ($invitedBy !== null) {
			$newMember->method('getInvitedBy')->willReturn($invitedBy);
		}

		$circle = $this->createMock(Circle::class);
		$circle->method('getSingleId')->willReturn('team');
		$circle->method('getMemberships')->willReturn([]);
		$circle->method('hasInitiator')->willReturn($initiator !== null);
		if ($initiator !== null) {
			$circle->method('getInitiator')->willReturn($initiator);
		}
		$event = $this->createMock(AddingCircleMemberEvent::class);
		$event->method('getCircle')->willReturn($circle);
		$event->method('getMember')->willReturn($newMember);

		$this->listener->handle($event);
		return $sessionWhileAdding;
	}

	#[DataProvider('dataActorOfAddedMembers')]
	public function testAddedMembersAreAttributedToWhoAddedThem(string $kind, array $expected): void {
		$this->skipWithoutCircles();
		$session = $this->addMemberToTeam($this->makeInitiator($kind, Member::class));

		$this->assertEquals($expected, $session);
		// Not kept for later system messages
		$this->assertSame([], $this->sessionValues);
	}

	#[DataProvider('dataActorOfAddedMembers')]
	public function testAddedMembersWithoutInitiatorAreAttributedToWhoInvitedThem(string $kind, array $expected): void {
		$this->skipWithoutCircles();
		// For example when the change comes from another server or a background job
		$session = $this->addMemberToTeam(null, $this->makeInitiator($kind, FederatedUser::class));

		$this->assertEquals($expected, $session);
		$this->assertSame([], $this->sessionValues);
	}
}
