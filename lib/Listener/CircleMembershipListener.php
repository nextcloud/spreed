<?php

declare(strict_types=1);
/**
 * SPDX-FileCopyrightText: 2020 Nextcloud GmbH and Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\Talk\Listener;

use OCA\Circles\Events\AddingCircleMemberEvent;
use OCA\Circles\Events\ChangingCircleOwnerEvent;
use OCA\Circles\Events\CircleGenericEvent;
use OCA\Circles\Events\EditingCircleMemberEvent;
use OCA\Circles\Events\RemovingCircleMemberEvent;
use OCA\Circles\Model\Member;
use OCA\Talk\Exceptions\ParticipantNotFoundException;
use OCA\Talk\Manager;
use OCA\Talk\Model\Attendee;
use OCA\Talk\Participant;
use OCA\Talk\Room;
use OCA\Talk\Service\BanService;
use OCA\Talk\Service\ParticipantService;
use OCP\App\IAppManager;
use OCP\EventDispatcher\Event;
use OCP\IGroupManager;
use OCP\ISession;
use OCP\IUser;
use OCP\IUserManager;
use Psr\Log\LoggerInterface;

class CircleMembershipListener extends AMembershipListener {

	public function __construct(
		Manager $manager,
		IAppManager $appManager,
		IGroupManager $groupManager,
		ParticipantService $participantService,
		BanService $banService,
		LoggerInterface $logger,
		private readonly IUserManager $userManager,
		private readonly ISession $session,
	) {
		parent::__construct(
			$manager,
			$appManager,
			$groupManager,
			$participantService,
			$banService,
			$logger,
		);
	}

	#[\Override]
	public function handle(Event $event): void {
		if ($event instanceof AddingCircleMemberEvent) {
			$this->addingCircleMemberEvent($event);
		}

		if ($event instanceof RemovingCircleMemberEvent) {
			$this->removeFormerMemberFromRooms($event);
		}

		if ($event instanceof EditingCircleMemberEvent && $event->getType() === CircleGenericEvent::LEVEL) {
			$this->updateMemberInTeamConversations($event);
		}

		if ($event instanceof ChangingCircleOwnerEvent) {
			$this->updateOwnersInTeamConversations($event);
		}
	}

	protected function addingCircleMemberEvent(AddingCircleMemberEvent $event): void {
		$circle = $event->getCircle();
		$roomsForTargetCircle = $this->manager->getRoomsForActor(Attendee::ACTOR_CIRCLES, $circle->getSingleId());
		$roomsToAdd = [];
		foreach ($roomsForTargetCircle as $room) {
			$roomsToAdd[$room->getId()] = $room;
		}

		// Check nested circles
		$memberships = $circle->getMemberships();
		foreach ($memberships as $membership) {
			$parentId = $membership->getCircleId();
			$parentRooms = $this->manager->getRoomsForActor(Attendee::ACTOR_CIRCLES, $parentId);
			foreach ($parentRooms as $room) {
				if (isset($roomsToAdd[$room->getId()])) {
					continue;
				}
				$roomsToAdd[$room->getId()] = $room;
			}
		}

		if (empty($roomsToAdd)) {
			// The circle is not in any room => bye!
			return;
		}

		// This member is a "membership" in circles which links to entities such as users, groups or circles
		$newMember = $event->getMember();
		// Get the base circle of the membership
		$basedOnCircle = $newMember->getBasedOn();
		// Get all (nested) memberships in the added $newMember as a flat list
		$userMembers = $basedOnCircle?->getInheritedMembers();

		if ($userMembers === null) {
			return;
		}

		$invitedBy = $circle->hasInitiator() ? $circle->getInitiator() : $newMember->getInvitedBy();
		if ($invitedBy->getUserType() === Member::TYPE_USER && $invitedBy->getUserId() !== '') {
			$this->session->set('talk-overwrite-actor-id', $invitedBy->getUserId());
			$this->session->set('talk-overwrite-actor-displayname', $invitedBy->getDisplayName());
		} elseif ($invitedBy->getUserType() === Member::TYPE_APP && $invitedBy->getBasedOn()?->getSource() === Member::APP_OCC) {
			$this->session->set('talk-overwrite-actor-cli', 'cli');
		} else {
			// Added via a group, an app or another team, so there is no user to show as the actor
			$this->session->set('talk-overwrite-actor-type', Attendee::ACTOR_GUESTS);
			$this->session->set('talk-overwrite-actor-id', Attendee::ACTOR_ID_SYSTEM);
		}

		foreach ($userMembers as $userMember) {
			$this->addNewMemberToRooms(array_values($roomsToAdd), $userMember);
		}
		$this->session->remove('talk-overwrite-actor-displayname');
		$this->session->remove('talk-overwrite-actor-id');
		$this->session->remove('talk-overwrite-actor-cli');
		$this->session->remove('talk-overwrite-actor-type');
	}

	protected function addNewMemberToRooms(array $rooms, Member $member): void {
		if (empty($rooms)) {
			return;
		}

		if ($member->getUserType() !== Member::TYPE_USER || $member->getUserId() === '') {
			// Not a user?
			return;
		}

		$user = $this->userManager->get($member->getUserId());
		if (!$user instanceof IUser) {
			return;
		}

		$bannedRoomIds = $this->banService->getBannedRoomsForUserId($user->getUID());
		foreach ($rooms as $room) {
			if (isset($bannedRoomIds[$room->getId()])) {
				$this->logger->warning('User ' . $user->getUID() . ' is banned from conversation ' . $room->getToken() . ' and was skipped while adding them to circle ' . $member->getCircle()->getDisplayName());
				continue;
			}

			try {
				$participant = $this->participantService->getParticipant($room, $member->getUserId());
				if ($participant->getAttendee()->getParticipantType() === Participant::USER_SELF_JOINED) {
					$this->participantService->updateParticipantType($room, $participant, Participant::USER);
				}
			} catch (ParticipantNotFoundException) {
				$this->participantService->addUsers($room, [[
					'actorType' => Attendee::ACTOR_USERS,
					'actorId' => $member->getUserId(),
					'displayName' => $user->getDisplayName(),
				]]);
			}
		}
	}

	protected function removeFormerMemberFromRooms(RemovingCircleMemberEvent $event): void {
		$circle = $event->getCircle();
		$removedMember = $event->getMember();

		if ($removedMember->getUserType() !== Member::TYPE_USER || $removedMember->getUserId() === '') {
			// Not a user?
			return;
		}

		$user = $this->userManager->get($removedMember->getUserId());
		if (!$user instanceof IUser) {
			// User doesn't exist anymore?
			return;
		}

		$removedBy = $circle->hasInitiator() ? $circle->getInitiator() : $removedMember->getInvitedBy();
		if ($removedBy->getUserType() === Member::TYPE_USER && $removedBy->getUserId() !== '') {
			$this->session->set('talk-overwrite-actor-id', $removedBy->getUserId());
			$this->session->set('talk-overwrite-actor-displayname', $removedBy->getDisplayName());
		} elseif ($removedBy->getUserType() === Member::TYPE_APP && $removedBy->getUserId() === 'occ') {
			$this->session->set('talk-overwrite-actor-cli', 'cli');
		}

		$rooms = $this->manager->getRoomsForActor(Attendee::ACTOR_CIRCLES, $circle->getSingleId());
		if (empty($rooms)) {
			return;
		}

		$this->removeFromRoomsUnlessStillLinked($rooms, $user);

		$this->session->remove('talk-overwrite-actor-displayname');
		$this->session->remove('talk-overwrite-actor-id');
		$this->session->remove('talk-overwrite-actor-cli');
	}

	protected function updateMemberInTeamConversations(EditingCircleMemberEvent $event): void {
		$participantType = match (true) {
			$event->getLevel() >= Member::LEVEL_ADMIN => Participant::OWNER,
			$event->getLevel() >= Member::LEVEL_MODERATOR => Participant::MODERATOR,
			default => Participant::USER,
		};

		$member = $event->getMember();
		if ($member->getUserType() !== Member::TYPE_USER || $member->getUserId() === '') {
			return;
		}

		$circle = $event->getCircle();
		$changedBy = $circle->hasInitiator() ? $circle->getInitiator() : null;
		if ($changedBy?->getUserType() === Member::TYPE_USER && $changedBy->getUserId() !== '') {
			$this->session->set('talk-overwrite-actor-id', $changedBy->getUserId());
			$this->session->set('talk-overwrite-actor-displayname', $changedBy->getDisplayName());
		} elseif ($changedBy?->getUserType() === Member::TYPE_APP && $changedBy->getBasedOn()?->getSource() === Member::APP_OCC) {
			$this->session->set('talk-overwrite-actor-cli', 'cli');
		}

		$this->setUserTypeInTeamConversations($circle->getSingleId(), $member->getUserId(), $participantType);

		$this->session->remove('talk-overwrite-actor-displayname');
		$this->session->remove('talk-overwrite-actor-id');
		$this->session->remove('talk-overwrite-actor-cli');
	}

	protected function updateOwnersInTeamConversations(ChangingCircleOwnerEvent $event): void {
		$changedBy = $event->getCircle()->hasInitiator() ? $event->getCircle()->getInitiator() : null;
		if ($changedBy?->getUserType() === Member::TYPE_USER && $changedBy->getUserId() !== '') {
			$this->session->set('talk-overwrite-actor-id', $changedBy->getUserId());
			$this->session->set('talk-overwrite-actor-displayname', $changedBy->getDisplayName());
		} elseif ($changedBy?->getUserType() === Member::TYPE_APP && $changedBy->getBasedOn()?->getSource() === Member::APP_OCC) {
			$this->session->set('talk-overwrite-actor-cli', 'cli');
		}

		// new owner first so there's always at least one owner instead of none during transition
		$newOwner = $event->getNewOwner();
		$newOwnerParticipantType = match (true) {
			$newOwner->getLevel() >= Member::LEVEL_ADMIN => Participant::OWNER,
			$newOwner->getLevel() >= Member::LEVEL_MODERATOR => Participant::MODERATOR,
			default => Participant::USER,
		};
		$this->setUserTypeInTeamConversations($event->getCircle()->getSingleId(), $newOwner->getUserId(), $newOwnerParticipantType);

		$previousOwner = $event->getPreviousOwner();
		$previousOwnerParticipantType = match (true) {
			$previousOwner->getLevel() >= Member::LEVEL_ADMIN => Participant::OWNER, // demoted team owners can still be admins and that is mapped to room owners
			$previousOwner->getLevel() >= Member::LEVEL_MODERATOR => Participant::MODERATOR,
			default => Participant::USER,
		};
		$this->setUserTypeInTeamConversations($event->getCircle()->getSingleId(), $previousOwner->getUserId(), $previousOwnerParticipantType);

		$this->session->remove('talk-overwrite-actor-displayname');
		$this->session->remove('talk-overwrite-actor-id');
		$this->session->remove('talk-overwrite-actor-cli');

	}

	protected function setUserTypeInTeamConversations(string $teamId, string $userId, int $participantType): void {
		foreach ($this->manager->getRoomsForActor(Attendee::ACTOR_CIRCLES, $teamId) as $room) {
			if ($room->getObjectType() !== Room::OBJECT_TYPE_TEAM) {
				continue;
			}

			try {
				$participant = $this->participantService->getParticipant($room, $userId);
			} catch (ParticipantNotFoundException) {
				continue;
			}

			$this->participantService->updateParticipantType($room, $participant, $participantType);
		}
	}
}
