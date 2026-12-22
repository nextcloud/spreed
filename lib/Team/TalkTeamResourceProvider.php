<?php

declare(strict_types=1);
/**
 * SPDX-FileCopyrightText: 2024 Nextcloud GmbH and Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\Talk\Team;

use OCA\Talk\Config;
use OCA\Talk\Exceptions\ParticipantNotFoundException;
use OCA\Talk\Exceptions\RoomNotFoundException;
use OCA\Talk\Exceptions\RoomProperty\NameException;
use OCA\Talk\Manager;
use OCA\Talk\Model\Attendee;
use OCA\Talk\Participant;
use OCA\Talk\Room;
use OCA\Talk\Service\AvatarService;
use OCA\Talk\Service\InvitationService;
use OCA\Talk\Service\ParticipantService;
use OCA\Talk\Service\RoomService;
use OCP\Common\Exception\NotPermittedException;
use OCP\IL10N;
use OCP\IURLGenerator;
use OCP\IUserManager;
use OCP\IUserSession;
use OCP\Teams\ITeamOwnedResourceProvider;
use OCP\Teams\TeamFolder;
use OCP\Teams\TeamResource;

class TalkTeamResourceProvider implements ITeamOwnedResourceProvider {
	public const string RESOURCE_TYPE_CONVERSATION = 'conversation';

	public function __construct(
		private readonly ParticipantService $participantService,
		private readonly Manager $manager,
		private readonly Config $config,
		private readonly AvatarService $avatarService,
		private readonly InvitationService $invitationService,
		private readonly RoomService $roomService,
		private readonly IL10N $l10n,
		private readonly IURLGenerator $urlGenerator,
		private readonly IUserManager $userManager,
		private readonly IUserSession $userSession,
	) {
	}

	#[\Override]
	public function getId(): string {
		return 'talk';
	}

	#[\Override]
	public function getName(): string {
		return $this->l10n->t('Talk conversations');
	}

	#[\Override]
	public function getIconSvg(): string {
		return '<svg width="16" height="16" viewBox="0 0 16 16" xmlns="http://www.w3.org/2000/svg"><path d="m7.9992 0.999a6.9993 6.9994 0 0 0-6.9992 6.9996 6.9993 6.9994 0 0 0 6.9992 6.9994 6.9993 6.9994 0 0 0 3.6308-1.024c0.86024 0.34184 2.7871 1.356 3.2457 0.91794 0.47922-0.45765-0.56261-2.6116-0.81238-3.412a6.9993 6.9994 0 0 0 0.935-3.4814 6.9993 6.9994 0 0 0-6.9991-6.9993zm8e-4 2.6611a4.34 4.3401 0 0 1 4.34 4.3401 4.34 4.3401 0 0 1-4.34 4.3398 4.34 4.3401 0 0 1-4.34-4.3398 4.34 4.3401 0 0 1 4.34-4.3401z" stroke-width=".14"/></svg>';
	}

	#[\Override]
	public function getSharedWith(string $teamId): array {
		$rooms = $this->manager->getRoomsForActor(Attendee::ACTOR_CIRCLES, $teamId);
		return array_map(fn (Room $room) => new TeamResource(
			$this,
			$room->getToken(),
			$room->getName(),
			$this->urlGenerator->linkToRouteAbsolute('spreed.Page.showCall', ['token' => $room->getToken()]),
			iconURL: $this->avatarService->getAvatarUrl($room),
		), $rooms);
	}

	#[\Override]
	public function isSharedWithTeam(string $teamId, string $resourceId): bool {
		try {
			$this->manager->getRoomByActor($resourceId, Attendee::ACTOR_CIRCLES, $teamId);
			return true;
		} catch (RoomNotFoundException) {
		}

		return false;
	}

	#[\Override]
	public function getTeamsForResource(string $resourceId): array {
		try {
			$room = $this->manager->getRoomByToken($resourceId);
			$participants = $this->participantService->getParticipantsByActorType($room, Attendee::ACTOR_CIRCLES);
			return array_map(fn (Participant $participant) => $participant->getAttendee()->getActorId(), $participants);
		} catch (RoomNotFoundException) {
		}

		return [];
	}

	#[\Override]
	public function getOwnedByTeam(string $teamId, array $resourceIds): array {
		$rooms = $this->manager->getMultipleRoomsByObject(
			Room::OBJECT_TYPE_TEAM,
			$teamId,
		);

		$resources = [];
		foreach ($rooms as $room) {
			$resources[] = $this->generateResourceFromRoom($room, $this->userSession->getUser()?->getUID() ?? '');
		}

		return $resources;
	}

	#[\Override]
	public function getCreateActions(string $teamId, string $userId, ?TeamFolder $folder): array {
		$user = $this->userManager->get($userId);
		if ($this->config->isNotAllowedToCreateConversations($user)) {
			return [];
		}

		return [
			['id' => self::RESOURCE_TYPE_CONVERSATION, 'label' => $this->l10n->t('Create conversation')]
		];
	}

	#[\Override]
	public function createResourceForAction(string $actionId, string $teamId, string $teamName, string $userId, ?TeamFolder $folder): TeamResource {
		if ($actionId !== self::RESOURCE_TYPE_CONVERSATION) {
			throw new \InvalidArgumentException('Invalid action');
		}

		$user = $this->userManager->get($userId);
		if ($this->config->isNotAllowedToCreateConversations($user)) {
			throw new NotPermittedException();
		}

		$participants = ['teams' => [$teamId]];
		$user = $this->userManager->get($userId);

		$room = $this->roomService->createConversation(
			Room::TYPE_GROUP,
			$teamName,
			$user,
			Room::OBJECT_TYPE_TEAM,
			$teamId,
		);

		$invitationList = $this->invitationService->validateInvitations($participants, $user, $room);
		if ($invitationList->hasValidInvitations()) {
			$this->participantService->addInvitationList($room, $invitationList, $user);
		}

		return $this->generateResourceFromRoom($room, $userId);
	}

	#[\Override]
	public function renameResource(string $teamId, string $resourceId, string $userId, string $name): TeamResource {
		$room = $this->getTeamRoomIfModerator($teamId, $resourceId, $userId);
		try {
			$this->roomService->setName($room, $name);
		} catch (NameException) {
			throw new \InvalidArgumentException();
		}
		return $this->generateResourceFromRoom($room, $userId);
	}

	#[\Override]
	public function deleteResource(string $teamId, string $resourceId, string $userId): void {
		$room = $this->getTeamRoomIfModerator($teamId, $resourceId, $userId);

		if ($room->isPreserved()) {
			throw new \InvalidArgumentException();
		}

		$this->roomService->deleteRoom($room);
	}

	#[\Override]
	public function getOwningTeamId(string $objectType, string $objectId): ?string {
		// Talk activities use 'room' as the object type and the numeric room ID as the object ID.
		if ($objectType !== 'room') {
			return null;
		}

		$roomId = filter_var($objectId, FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]]);
		if ($roomId === false) {
			return null;
		}

		try {
			$room = $this->manager->getRoomById($roomId);
		} catch (RoomNotFoundException) {
			return null;
		}

		if ($room->getObjectType() !== Room::OBJECT_TYPE_TEAM) {
			return null;
		}

		return $room->getObjectId();
	}

	protected function getTeamRoomIfModerator(string $teamId, string $resourceId, string $userId): Room {
		try {
			$room = $this->manager->getRoomByToken($resourceId, $userId);
		} catch (RoomNotFoundException) {
			throw new \InvalidArgumentException();
		}

		if ($room->getObjectType() !== Room::OBJECT_TYPE_TEAM
			|| $room->getObjectId() !== $teamId) {
			throw new \InvalidArgumentException();
		}

		try {
			$participant = $this->participantService->getParticipant($room, $userId);
		} catch (ParticipantNotFoundException) {
			throw new \InvalidArgumentException();
		}

		if (!$participant->hasModeratorPermissions()) {
			throw new NotPermittedException();
		}

		return $room;
	}

	protected function generateResourceFromRoom(Room $room, ?string $userId): TeamResource {
		$url = $this->urlGenerator->linkToRouteAbsolute(
			'spreed.page.showCall',
			['token' => $room->getToken()]
		);

		return new TeamResource(
			$this,
			$room->getToken(),
			$room->getDisplayName($userId),
			$url,
			iconURL: $this->urlGenerator->linkToOCSRouteAbsolute(
				'spreed.avatar.getAvatar',
				['apiVersion' => 'v1', 'token' => $room->getToken()]
			),
		);
	}
}
