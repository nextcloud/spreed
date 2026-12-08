<?php

declare(strict_types=1);
/**
 * SPDX-FileCopyrightText: 2026 Nextcloud GmbH and Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\Talk\Service;

use OCA\Talk\AppInfo\Application;
use OCA\Talk\Config;
use OCA\Talk\Exceptions\RoomProperty\UploadsWithoutStorageException;
use OCA\Talk\Model\Attendee;
use OCA\Talk\Model\BreakoutRoom;
use OCA\Talk\Model\UploadLink;
use OCA\Talk\Model\UploadLinkMapper;
use OCA\Talk\Participant;
use OCA\Talk\Room;
use OCP\AppFramework\Db\DoesNotExistException;
use OCP\AppFramework\Utility\ITimeFactory;
use OCP\Constants;
use OCP\EventDispatcher\IEventDispatcher;
use OCP\Files\Folder;
use OCP\Files\IRootFolder;
use OCP\Files\NotEnoughSpaceException;
use OCP\Files\NotFoundException;
use OCP\Files\NotPermittedException;
use OCP\IRequest;
use OCP\IUserManager;
use OCP\L10N\IFactory;
use OCP\Security\Events\GenerateSecurePasswordEvent;
use OCP\Security\ISecureRandom;
use OCP\Security\PasswordContext;
use OCP\Security\RateLimiting\ILimiter;
use OCP\Security\RateLimiting\IRateLimitExceededException;
use OCP\Share\Exceptions\GenericShareException;
use OCP\Share\Exceptions\ShareNotFound;
use OCP\Share\IManager as IShareManager;
use OCP\Share\IShare;
use OCP\User\Exceptions\UserNotFoundException;

/**
 * Guests, email guests and users with a quota of 0 upload into the Guests
 * folder of the moderator who allowed it. Each upload waits in its own folder
 * inside the Draft folder next to it, uploaded through a temporary create-only
 * link like call recordings.
 */
class UploadsWithoutStorageService {
	public const RATE_LIMIT_UPLOADS_LIMIT = 30;
	public const RATE_LIMIT_UPLOADS_PERIOD = 60 * 60;

	public function __construct(
		private readonly Config $talkConfig,
		private readonly ConversationFolderService $conversationFolderService,
		private readonly RoomService $roomService,
		private readonly IRootFolder $rootFolder,
		private readonly IShareManager $shareManager,
		private readonly IEventDispatcher $eventDispatcher,
		private readonly ISecureRandom $secureRandom,
		private readonly ITimeFactory $timeFactory,
		private readonly ILimiter $limiter,
		private readonly IRequest $request,
		private readonly IUserManager $userManager,
		private readonly UploadLinkMapper $uploadLinkMapper,
		private readonly IFactory $l10nFactory,
	) {
	}

	public function isAvailable(): bool {
		return $this->talkConfig->isConversationSubfoldersEnabled()
			&& $this->shareManager->shareApiAllowLinks()
			&& $this->shareManager->shareApiLinkAllowPublicUpload();
	}

	public function hasOwnStorage(Participant $participant): bool {
		$attendee = $participant->getAttendee();
		if ($attendee->getActorType() !== Attendee::ACTOR_USERS) {
			return false;
		}

		$user = $this->userManager->get($attendee->getActorId());
		return $user !== null && (int)$user->getQuotaBytes() !== 0;
	}

	/**
	 * @throws UploadsWithoutStorageException
	 */
	public function allowUploads(Participant $moderator, Room $room): void {
		if (!in_array($room->getType(), [Room::TYPE_GROUP, Room::TYPE_PUBLIC], true)) {
			throw new UploadsWithoutStorageException(UploadsWithoutStorageException::REASON_TYPE);
		}
		if ($room->getObjectType() === BreakoutRoom::PARENT_OBJECT_TYPE) {
			throw new UploadsWithoutStorageException(UploadsWithoutStorageException::REASON_BREAKOUT_ROOM);
		}
		if ($room->getObjectType() === Room::OBJECT_TYPE_MATRIX) {
			throw new UploadsWithoutStorageException(UploadsWithoutStorageException::REASON_MATRIX);
		}
		if ($room->isFederatedConversation()) {
			throw new UploadsWithoutStorageException(UploadsWithoutStorageException::REASON_FEDERATED);
		}
		if (!$this->isAvailable()) {
			throw new UploadsWithoutStorageException(UploadsWithoutStorageException::REASON_UNAVAILABLE);
		}
		if (!$this->hasOwnStorage($moderator)) {
			throw new UploadsWithoutStorageException(UploadsWithoutStorageException::REASON_STORAGE);
		}

		try {
			$guestsFolder = $this->conversationFolderService->getOrCreateGuestsFolder($moderator->getAttendee()->getActorId(), $room);
		} catch (NotEnoughSpaceException) {
			throw new UploadsWithoutStorageException(UploadsWithoutStorageException::REASON_STORAGE);
		} catch (NotPermittedException|GenericShareException|\RuntimeException) {
			throw new UploadsWithoutStorageException(UploadsWithoutStorageException::REASON_FOLDER);
		}

		$this->roomService->setGuestsFolder($room, $moderator->getAttendee()->getActorId(), $guestsFolder->getId());
	}

	/**
	 * The Guests folder as seen by its owner
	 *
	 * @throws NotFoundException
	 */
	public function getGuestsFolder(Room $room): Folder {
		if ($room->getGuestsFolderOwner() === '') {
			throw new NotFoundException('Uploads without storage are off');
		}

		$folder = $this->rootFolder->getUserFolder($room->getGuestsFolderOwner())->getFirstNodeById($room->getGuestsFolderId());
		if (!$folder instanceof Folder) {
			throw new NotFoundException('Guests folder not found');
		}
		return $folder;
	}

	/**
	 * The owner of the Guests folder, and the path of the folder only for the owner themselves
	 *
	 * @return array{owner: string, path: ?string}
	 * @throws NotFoundException
	 */
	public function getGuestsFolderLocation(Room $room, Participant $participant): array {
		$guestsFolder = $this->getGuestsFolder($room);
		$ownerId = $room->getGuestsFolderOwner();
		$isOwner = $participant->getAttendee()->getActorType() === Attendee::ACTOR_USERS
			&& $participant->getAttendee()->getActorId() === $ownerId;

		return [
			'owner' => $this->userManager->getDisplayName($ownerId) ?? $ownerId,
			'path' => $isOwner ? $this->conversationFolderService->getRelativePath($ownerId, $guestsFolder) : null,
		];
	}

	/**
	 * The Guests folder and the Draft folder next to it, for a participant without storage
	 *
	 * @return array{guestsFolder: Folder, draftFolder: Folder}
	 * @throws NotPermittedException
	 */
	public function getUploadFolders(Participant $participant, Room $room): array {
		if (!in_array($participant->getAttendee()->getActorType(), [Attendee::ACTOR_GUESTS, Attendee::ACTOR_EMAILS, Attendee::ACTOR_USERS], true)
			|| !$this->isAvailable()) {
			throw new NotPermittedException('Uploads without storage are not allowed');
		}

		try {
			$guestsFolder = $this->getGuestsFolder($room);
			$this->conversationFolderService->shareGuestsFolder($guestsFolder, $room->getGuestsFolderOwner(), $room);
		} catch (NotFoundException|GenericShareException) {
			throw new NotPermittedException('Uploads without storage are not allowed');
		}

		return [
			'guestsFolder' => $guestsFolder,
			'draftFolder' => $this->conversationFolderService->getOrCreateDraftFolder($guestsFolder),
		];
	}

	/**
	 * Create a folder for the upload inside the Draft folder, with a temporary
	 * password-protected create-only link on it
	 *
	 * @return array{uploadToken: string, uploadPassword: string}
	 * @throws IRateLimitExceededException
	 * @throws NotPermittedException
	 */
	public function createUploadLink(Participant $uploader, Room $room, Folder $draftFolder): array {
		$this->registerUpload($uploader);

		$uploadFolder = $draftFolder->newFolder($this->secureRandom->generate(16, ISecureRandom::CHAR_HUMAN_READABLE));

		$event = new GenerateSecurePasswordEvent(PasswordContext::SHARING);
		$this->eventDispatcher->dispatchTyped($event);
		$password = $event->getPassword() ?? $this->secureRandom->generate(20);

		$expiration = $this->timeFactory->getDateTime();
		$expiration->add(new \DateInterval('P1D'));

		$ownerId = $room->getGuestsFolderOwner();
		$share = $this->shareManager->newShare();
		$share->setNode($uploadFolder)
			->setShareType(IShare::TYPE_LINK)
			->setPermissions(Constants::PERMISSION_CREATE)
			->setSharedBy($ownerId)
			->setShareOwner($ownerId)
			->setLabel($this->getUploadLinkLabel($ownerId, $uploader->getAttendee()))
			->setExpirationDate($expiration)
			->setPassword($password);
		$share = $this->shareManager->createShare($share);

		$uploadLink = new UploadLink();
		$uploadLink->generateId();
		$uploadLink->setRoomId($room->getId());
		$uploadLink->setAttendeeId($uploader->getAttendee()->getId());
		$uploadLink->setOwnerId($ownerId);
		$uploadLink->setShareId($share->getFullId());
		$uploadLink->setFolderId($uploadFolder->getId());
		$uploadLink->setExpiresAt($expiration);
		$this->uploadLinkMapper->insert($uploadLink);

		return [
			'uploadToken' => $share->getToken(),
			'uploadPassword' => $password,
		];
	}

	/**
	 * The folder of the participant's upload link inside the Draft folder
	 *
	 * @throws NotPermittedException
	 */
	public function getUploadFolder(Participant $uploader, Room $room, Folder $draftFolder, string $uploadToken): Folder {
		try {
			$share = $this->shareManager->getShareByToken($uploadToken);
			$uploadLink = $this->uploadLinkMapper->findByFolderId($share->getNodeId());
		} catch (ShareNotFound|DoesNotExistException) {
			throw new NotPermittedException('Upload link not found');
		}

		if ($uploadLink->getShareId() !== $share->getFullId()
			|| $uploadLink->getRoomId() !== $room->getId()
			|| $uploadLink->getAttendeeId() !== $uploader->getAttendee()->getId()) {
			throw new NotPermittedException('Upload link not found');
		}

		$uploadFolder = $draftFolder->getFirstNodeById($uploadLink->getFolderId());
		if (!$uploadFolder instanceof Folder || $uploadFolder->getParent()->getId() !== $draftFolder->getId()) {
			throw new NotPermittedException('Upload link not found');
		}
		return $uploadFolder;
	}

	/**
	 * Delete the upload link and its folder once none of its files wait there anymore
	 */
	public function finishUpload(Folder $uploadFolder): void {
		if ($uploadFolder->getDirectoryListing() !== []) {
			return;
		}

		try {
			$this->deleteUploadLink($this->uploadLinkMapper->findByFolderId($uploadFolder->getId()));
		} catch (DoesNotExistException) {
			// A parallel upload through the same link already cleaned up
		}
	}

	/**
	 * Delete the upload links of the conversation, or only those of some attendees, with their folders
	 *
	 * @param list<int>|null $attendeeIds
	 */
	public function revokeUploadLinks(Room $room, ?array $attendeeIds = null): void {
		foreach ($this->uploadLinkMapper->findByRoom($room->getId(), $attendeeIds) as $uploadLink) {
			$this->deleteUploadLink($uploadLink);
		}
	}

	/**
	 * Delete expired upload links with their folders
	 */
	public function deleteExpiredUploadLinks(): void {
		foreach ($this->uploadLinkMapper->findExpired($this->timeFactory->getDateTime(), 1000) as $uploadLink) {
			$this->deleteUploadLink($uploadLink);
		}
	}

	private function deleteUploadLink(UploadLink $uploadLink): void {
		try {
			$this->shareManager->deleteShare($this->shareManager->getShareById($uploadLink->getShareId()));
		} catch (ShareNotFound) {
			// Expired, or deleted by its owner
		}

		try {
			$this->rootFolder->getUserFolder($uploadLink->getOwnerId())->getFirstNodeById($uploadLink->getFolderId())?->delete();
		} catch (UserNotFoundException|NotFoundException) {
			// The owner or the folder is gone already
		}

		$this->uploadLinkMapper->delete($uploadLink);
	}

	/**
	 * Name of the link in the share list of the owner, who sees it inside the conversation folder
	 */
	private function getUploadLinkLabel(string $ownerId, Attendee $uploader): string {
		$l = $this->l10nFactory->get(Application::APP_ID, $this->l10nFactory->getUserLanguage($this->userManager->get($ownerId)));
		return $l->t('Upload by %s', [$uploader->getDisplayName() ?: $l->t('Guest')]);
	}

	/**
	 * @throws IRateLimitExceededException
	 */
	private function registerUpload(Participant $uploader): void {
		$attendee = $uploader->getAttendee();
		$user = $attendee->getActorType() === Attendee::ACTOR_USERS ? $this->userManager->get($attendee->getActorId()) : null;

		if ($user !== null) {
			$this->limiter->registerUserRequest('talk-uploads-without-storage', self::RATE_LIMIT_UPLOADS_LIMIT, self::RATE_LIMIT_UPLOADS_PERIOD, $user);
		} else {
			$this->limiter->registerAnonRequest('talk-uploads-without-storage', self::RATE_LIMIT_UPLOADS_LIMIT, self::RATE_LIMIT_UPLOADS_PERIOD, $this->request->getRemoteAddress());
		}
	}
}
