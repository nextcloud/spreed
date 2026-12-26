<?php

declare(strict_types=1);
/**
 * SPDX-FileCopyrightText: 2026 Nextcloud GmbH and Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\Talk\Service;

use OCA\Talk\Config as TalkConfig;
use OCA\Talk\Room;
use OCP\Constants;
use OCP\Files\FileInfo;
use OCP\Files\Folder;
use OCP\Files\IFilenameValidator;
use OCP\Files\IRootFolder;
use OCP\Files\Node;
use OCP\Files\NotEnoughSpaceException;
use OCP\Files\NotFoundException;
use OCP\Share\Exceptions\GenericShareException;
use OCP\Share\IManager as IShareManager;
use OCP\Share\IShare;
use OCP\Teams\ITeamManager;
use Psr\Log\LoggerInterface;

/**
 * Manages per-conversation attachment folders for Talk.
 *
 * Creates the three-level folder hierarchy on demand:
 *   <attachmentRoot>/<convFolderName>/<userSubfolderName>/
 *
 * and ensures a TYPE_ROOM share exists on the user subfolder so all
 * room members can access files uploaded there.
 *
 * Team conversations use the folder of the team instead, when it exists and
 * the user can write to it:
 *   <teamFolder>/.system/<userSubfolderName>/
 * It is not shared with the room, as the team has access already. Drafts and
 * attachments of deleted messages stay in the home of the user.
 */
class ConversationFolderService {
	public const UPDATABLE_SUFFIX = ' (u)';
	public const GUESTS_FOLDER = 'Guests';
	/** Not translated, as the folder is the same for the whole team */
	public const TEAM_ATTACHMENT_FOLDER = '.system';

	public function __construct(
		private readonly TalkConfig $talkConfig,
		private readonly IRootFolder $rootFolder,
		private readonly IShareManager $shareManager,
		private readonly IFilenameValidator $filenameValidator,
		private readonly LoggerInterface $logger,
		private readonly ITeamManager $teamManager,
	) {
	}

	/**
	 * Ensure the user's base attachment folder (e.g. /Talk) exists,
	 * creating it if necessary.
	 */
	public function ensureAttachmentFolderExists(string $userId): void {
		$userFolder = $this->rootFolder->getUserFolder($userId);
		$attachmentFolder = ltrim($this->talkConfig->getAttachmentFolder($userId), '/');

		try {
			$node = $userFolder->get($attachmentFolder);
			if (!$node instanceof Folder) {
				throw new \RuntimeException('Attachment folder path is not a directory: ' . $attachmentFolder);
			}
		} catch (NotFoundException) {
			$userFolder->newFolder($attachmentFolder);
		}
	}

	/**
	 * Returns the user's conversation subfolder for the given room,
	 * creating the full folder hierarchy and the share if not yet present.
	 *
	 * @throws NotEnoughSpaceException if the storage quota of the user or the team folder is exhausted
	 * @throws \RuntimeException if a path component exists but is not a folder
	 * @throws \OCP\Files\NotPermittedException if a folder cannot be created
	 */
	public function getOrCreateSubfolder(string $userId, Room $room, bool $allowUpdate): Folder {
		$teamSubfolder = $this->getOrCreateTeamSubfolder($userId, $room);
		if ($teamSubfolder !== null) {
			if ($teamSubfolder->getFreeSpace() === 0) {
				throw new NotEnoughSpaceException('Team folder of conversation ' . $room->getToken() . ' has no free storage quota');
			}
			return $teamSubfolder;
		}

		$subfolderName = $this->talkConfig->getConversationSubfolderName($userId, $allowUpdate);
		return $this->getOrCreateNamedSubfolder($userId, $room, $subfolderName, $allowUpdate);
	}

	/**
	 * Returns the Guests folder of the user (e.g. Talk/Room Name-token/Guests/),
	 * creating it and the room share if not yet present.
	 *
	 * @throws NotEnoughSpaceException if the user's quota is exhausted
	 * @throws \RuntimeException if a path component exists but is not a folder
	 * @throws \OCP\Files\NotPermittedException if a folder cannot be created
	 */
	public function getOrCreateGuestsFolder(string $userId, Room $room): Folder {
		return $this->getOrCreateNamedSubfolder($userId, $room, self::GUESTS_FOLDER, false);
	}

	/**
	 * Share the Guests folder with the conversation again, in case its owner removed the share
	 */
	public function shareGuestsFolder(Folder $guestsFolder, string $userId, Room $room): void {
		$this->ensureSubfolderShared($guestsFolder, $userId, $room->getToken(), false);
	}

	/**
	 * Returns the subfolder of the user in the team folder, or null when the home
	 * of the user has to be used: no team conversation, no team folder, or the
	 * user can not write to it
	 */
	private function getOrCreateTeamSubfolder(string $userId, Room $room): ?Folder {
		if ($room->getObjectType() !== Room::OBJECT_TYPE_TEAM) {
			return null;
		}

		try {
			$teamFolder = $this->teamManager->getTeamFolderProvider()?->getTeamFolder($room->getObjectId());
			if ($teamFolder === null) {
				return null;
			}

			$folder = $this->rootFolder->getUserFolder($userId)->get($teamFolder->getMountPoint());
			// An empty internal path is the mount itself, not a folder of the user with the same name
			if (!$folder instanceof Folder || $folder->getInternalPath() !== '' || !$folder->isCreatable()) {
				return null;
			}

			// The permissions of the team folder apply, so there is no separate folder for updatable files
			return $this->getOrCreateChildFolder(
				$this->getOrCreateChildFolder($folder, self::TEAM_ATTACHMENT_FOLDER),
				$this->talkConfig->getConversationSubfolderName($userId, false),
			);
		} catch (NotFoundException) {
			return null;
		} catch (\Exception $e) {
			$this->logger->warning('Team folder of conversation ' . $room->getToken() . ' can not be used for attachments', ['exception' => $e]);
			return null;
		}
	}

	private function isTeamSubfolder(Folder $folder): bool {
		$attachmentFolder = $folder->getParent();
		return $attachmentFolder->getName() === self::TEAM_ATTACHMENT_FOLDER
			&& $attachmentFolder->getParent()->getInternalPath() === '';
	}

	/**
	 * Returns the conversation folder in the home of the user (e.g. Talk/Room Name-token/)
	 */
	private function getOrCreateConversationFolder(string $userId, Room $room): Folder {
		$userFolder = $this->rootFolder->getUserFolder($userId);

		$freeSpace = $userFolder->getFreeSpace();
		if ($freeSpace === 0) {
			throw new NotEnoughSpaceException('User ' . $userId . ' has no free storage quota');
		}
		$attachmentFolder = ltrim($this->talkConfig->getAttachmentFolder($userId), '/');

		// Get or create attachment root (e.g. Talk/)
		try {
			$attachmentNode = $userFolder->get($attachmentFolder);
			if (!$attachmentNode instanceof Folder) {
				throw new \RuntimeException('Attachment folder path is not a directory: ' . $attachmentFolder);
			}
		} catch (NotFoundException) {
			$attachmentNode = $userFolder->newFolder($attachmentFolder);
		}

		// Get or create conversation folder (e.g. Talk/Room Name-token/).
		// Use getConversationFolderName() (based on getDisplayName()) so the name
		// matches what the client computes from conversation.displayName.
		$convFolderName = $this->talkConfig->getConversationFolderName($room, $userId);
		try {
			$convFolder = $attachmentNode->get($convFolderName);
			if (!$convFolder instanceof Folder) {
				throw new \RuntimeException('Conversation folder path is not a directory: ' . $convFolderName);
			}
		} catch (NotFoundException) {
			$convFolder = $attachmentNode->newFolder($convFolderName);
		}

		return $convFolder;
	}

	private function getOrCreateNamedSubfolder(string $userId, Room $room, string $subfolderName, bool $allowUpdate): Folder {
		$convFolder = $this->getOrCreateConversationFolder($userId, $room);

		// Get or create user subfolder (e.g. Talk/Room Name-token/Alice-alice/)
		try {
			$subfolder = $convFolder->get($subfolderName);
			if (!$subfolder instanceof Folder) {
				throw new \RuntimeException('User subfolder path is not a directory: ' . $subfolderName);
			}
		} catch (NotFoundException) {
			$subfolder = $convFolder->newFolder($subfolderName);
		}

		$this->ensureSubfolderShared($subfolder, $userId, $room->getToken(), $allowUpdate);

		return $subfolder;
	}

	/**
	 * Returns the draft upload folder for the given conversation subfolder.
	 *
	 * The Draft folder is a sibling of the user subfolder inside the conversation
	 * folder (e.g. Talk/Group Chat-abc123/Draft/).  It is NOT shared with the room,
	 * so room members cannot see files while they are being composed.  Files are
	 * moved into the shared user subfolder atomically when the message is posted.
	 *
	 * @throws \RuntimeException if the Draft path exists but is not a directory
	 */
	public function getOrCreateDraftFolder(Folder $subfolder): Folder {
		return $this->getOrCreateChildFolder($subfolder->getParent(), 'Draft');
	}

	/**
	 * Same as getOrCreateDraftFolder(), but always in the home of the user, so the
	 * team can not see files in the team folder while they are being composed.
	 *
	 * @throws NotEnoughSpaceException if the user's storage quota is exhausted
	 * @throws \RuntimeException if the Draft path exists but is not a directory
	 */
	public function getOrCreateDraftFolderInHome(string $userId, Room $room, Folder $subfolder): Folder {
		if ($this->isTeamSubfolder($subfolder)) {
			return $this->getOrCreateChildFolder($this->getOrCreateConversationFolder($userId, $room), 'Draft');
		}
		return $this->getOrCreateDraftFolder($subfolder);
	}

	/**
	 * Returns the folder for attachments of deleted messages, a non-shared
	 * sibling of the user subfolder (e.g. Talk/Group Chat-abc123/Deleted/).
	 *
	 * @throws \RuntimeException if the Deleted path exists but is not a directory
	 */
	public function getOrCreateDeletedFolder(Folder $subfolder): Folder {
		return $this->getOrCreateChildFolder($subfolder->getParent(), 'Deleted');
	}

	private function getOrCreateChildFolder(Folder $parent, string $name): Folder {
		try {
			$folder = $parent->get($name);
			if (!$folder instanceof Folder) {
				throw new \RuntimeException('Path is not a directory: ' . $name);
			}
			return $folder;
		} catch (NotFoundException) {
			return $parent->newFolder($name);
		}
	}

	/**
	 * Move an attachment out of the room-shared user subfolder or the team folder
	 * into the non-shared Deleted folder, so only the owner can still access it.
	 * Does nothing when the file is no longer where it was posted.
	 *
	 * @throws \OCP\Files\NotPermittedException
	 */
	public function moveToDeletedFolder(string $ownerId, string $token, int $fileId): void {
		$node = $this->rootFolder->getUserFolder($ownerId)->getFirstNodeById($fileId);
		if ($node === null || $node->getType() !== FileInfo::TYPE_FILE) {
			return;
		}

		$parent = $node->getParent();
		if ($this->isTeamSubfolder($parent)) {
			$teamFolderName = $parent->getParent()->getParent()->getName();
			$convFolder = $this->findOrCreateConversationFolder($ownerId, $token, $teamFolderName);
			$this->finalizeUploadedFile($this->getOrCreateChildFolder($convFolder, 'Deleted'), $node, $node->getName());
			return;
		}

		$shares = $this->shareManager->getSharesBy($ownerId, IShare::TYPE_ROOM, $parent, false, -1);
		foreach ($shares as $share) {
			if ($share->getSharedWith() === $token) {
				$this->finalizeUploadedFile($this->getOrCreateDeletedFolder($parent), $node, $node->getName());
				return;
			}
		}
	}

	/**
	 * Same as getOrCreateConversationFolder() when only the token is known. The
	 * folder usually exists from the Draft, but can have a former room name.
	 */
	private function findOrCreateConversationFolder(string $userId, string $token, string $displayName): Folder {
		$attachmentNode = $this->getOrCreateChildFolder(
			$this->rootFolder->getUserFolder($userId),
			ltrim($this->talkConfig->getAttachmentFolder($userId), '/'),
		);
		foreach ($attachmentNode->getDirectoryListing() as $node) {
			if ($node instanceof Folder && str_ends_with($node->getName(), '-' . $token)) {
				return $node;
			}
		}
		return $attachmentNode->newFolder($this->talkConfig->buildConversationFolderName($displayName, $token));
	}

	/**
	 * Return the path of $folder relative to the user's home folder root
	 * (e.g. "Talk/Group Chat-abc123/alice-alice").
	 */
	public function getRelativePath(string $userId, Folder $folder): string {
		$userFolder = $this->rootFolder->getUserFolder($userId);
		return ltrim((string)$userFolder->getRelativePath($folder->getPath()), '/');
	}

	/**
	 * Look up a file node by path inside the given user's home folder.
	 *
	 * @throws NotFoundException if the path does not exist
	 */
	public function getFileNode(string $userId, string $filePath): Node {
		return $this->rootFolder->getUserFolder($userId)->get($filePath);
	}

	/**
	 * Ensure the uploaded file node is stored under $desiredName inside
	 * $subfolder, renaming to a unique variant (e.g. "photo (1).jpg") if
	 * $desiredName is already taken by a different file.
	 *
	 * Typical use: the client uploaded to a temp path; pass that node plus the
	 * original file name and this method moves/renames it in one step.
	 *
	 * @return array{from: string, to: string, node: Node}
	 * @throws NotEnoughSpaceException if the file does not fit into the team folder
	 */
	public function finalizeUploadedFile(Folder $subfolder, Node $node, string $desiredName): array {
		if ($this->isTeamSubfolder($subfolder)) {
			// Unlike in the home of the user, the file is moved to another storage with its own quota
			$freeSpace = $subfolder->getFreeSpace();
			if ($freeSpace >= 0 && $node->getSize() > $freeSpace) {
				throw new NotEnoughSpaceException('File does not fit into the team folder');
			}
		}

		$finalName = $this->findUniqueName($subfolder, $this->filenameValidator->sanitizeFilename($desiredName), $node);
		$targetPath = $subfolder->getPath() . '/' . $finalName;
		$finalNode = $node;
		if ($node->getPath() !== $targetPath) {
			$finalNode = $node->move($targetPath);
		}
		return ['from' => $desiredName, 'to' => $finalName, 'node' => $finalNode];
	}

	/**
	 * Simulate rename-on-conflict for a batch of desired filenames without
	 * requiring the files to already exist.  Intra-batch name reservations are
	 * tracked so that two files with the same desired name in the same batch get
	 * distinct final names (e.g. "photo.jpg" and "photo (1).jpg").
	 *
	 * @param list<string> $desiredNames
	 * @return list<array<string, string>>
	 */
	public function probeFilenames(Folder $subfolder, array $desiredNames): array {
		$reserved = [];
		$result = [];
		foreach ($desiredNames as $desiredName) {
			$finalName = $this->findUniqueNameForProbe($subfolder, $desiredName, $reserved);
			$result[] = [$desiredName => $finalName];
			$reserved[] = $finalName;
		}
		return $result;
	}

	/**
	 * Find the first available name in $folder for $desiredName, treating
	 * $reserved (names claimed by earlier entries in the same probe batch) as
	 * already taken even if they do not yet exist on disk.
	 *
	 * @param list<string> $reserved
	 */
	private function findUniqueNameForProbe(Folder $folder, string $desiredName, array $reserved): string {
		$desiredName = $this->filenameValidator->sanitizeFilename($desiredName);
		if (!$this->isProbeNameTaken($folder, $desiredName, $reserved)) {
			return $desiredName;
		}

		$ext = pathinfo($desiredName, PATHINFO_EXTENSION);
		$base = $ext !== '' ? mb_substr($desiredName, 0, -(mb_strlen($ext) + 1)) : $desiredName;

		for ($i = 1; $i < 1000; $i++) {
			$candidate = $ext !== '' ? "$base ($i).$ext" : "$base ($i)";
			if (!$this->isProbeNameTaken($folder, $candidate, $reserved)) {
				return $candidate;
			}
		}

		do {
			$suffix = uniqid();
			$candidate = $ext !== '' ? "{$base}_{$suffix}.{$ext}" : "{$base}_{$suffix}";
		} while ($this->isProbeNameTaken($folder, $candidate, $reserved));
		return $candidate;
	}

	/**
	 * @param list<string> $reserved
	 */
	private function isProbeNameTaken(Folder $folder, string $name, array $reserved): bool {
		return in_array($name, $reserved, true) || $folder->nodeExists($name);
	}

	/**
	 * Find the first available name in $folder for $desiredName that does not
	 * conflict with any file other than $excludeNode itself.
	 * Tries "base (1).ext", "base (2).ext", … up to 999 before falling back
	 * to a uniqid suffix.
	 */
	private function findUniqueName(Folder $folder, string $desiredName, Node $excludeNode): string {
		try {
			$existing = $folder->get($desiredName);
			if ($existing->getId() === $excludeNode->getId()) {
				// File is already stored at the desired name — nothing to rename.
				return $desiredName;
			}
		} catch (NotFoundException) {
			return $desiredName;
		}

		$ext = pathinfo($desiredName, PATHINFO_EXTENSION);
		$base = $ext !== '' ? mb_substr($desiredName, 0, -(mb_strlen($ext) + 1)) : $desiredName;

		for ($i = 1; $i < 1000; $i++) {
			$candidate = $ext !== '' ? "$base ($i).$ext" : "$base ($i)";
			try {
				$folder->get($candidate);
			} catch (NotFoundException) {
				return $candidate;
			}
		}

		// Very unlikely: all 999 variants are taken — fall back to a unique suffix.
		do {
			$suffix = uniqid();
			$candidate = $ext !== '' ? "{$base}_{$suffix}.{$ext}" : "{$base}_{$suffix}";
			try {
				$existing = $folder->get($candidate);
				if ($existing->getId() === $excludeNode->getId()) {
					return $candidate;
				}
			} catch (NotFoundException) {
				return $candidate;
			}
		} while (true);
	}

	/**
	 * Ensure a TYPE_ROOM share exists on $folder for the given room token.
	 * Uses an optimistic create-and-catch approach so it works correctly even
	 * when the folder is already shared with many rooms (no limit on the check).
	 */
	private function ensureSubfolderShared(Folder $folder, string $userId, string $token, bool $allowUpdate): void {
		$permissions = Constants::PERMISSION_READ;
		if ($allowUpdate) {
			$permissions |= Constants::PERMISSION_UPDATE;
		}

		$share = $this->shareManager->newShare();
		$share->setNode($folder)
			->setShareType(IShare::TYPE_ROOM)
			->setSharedBy($userId)
			->setShareOwner($userId)
			->setSharedWith($token)
			->setPermissions($permissions)
			->setMailSend(false);

		try {
			$this->shareManager->createShare($share);
			$this->logger->debug('ConversationFolderService: created TYPE_ROOM share on {path} for room {token}', [
				'path' => $folder->getPath(),
				'token' => $token,
			]);
		} catch (GenericShareException $e) {
			if ($e->getMessage() !== 'Already shared') {
				throw $e;
			}
			// Share already exists — nothing to do.
		}
	}
}
