<?php

declare(strict_types=1);
/**
 * SPDX-FileCopyrightText: 2026 Nextcloud GmbH and Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\Talk\Matrix\Service;

use OCA\Talk\Config;
use OCA\Talk\Matrix\Client\Crypto\Attachment;
use OCA\Talk\Matrix\ClientFactory;
use OCA\Talk\Matrix\Model\Account;
use OCA\Talk\Matrix\Model\AccountMapper;
use OCA\Talk\Matrix\Model\EventMap;
use OCA\Talk\Matrix\Model\HomeserverMapper;
use OCA\Talk\Matrix\Model\MatrixRoom;
use OCA\Talk\Room;
use OCA\Talk\Service\ConversationFolderService;
use OCP\AppFramework\Utility\ITimeFactory;
use OCP\Files\File;
use OCP\Files\Folder;
use OCP\Files\IRootFolder;
use OCP\Files\NotEnoughSpaceException;
use OCP\Files\NotFoundException;
use OCP\Security\ICrypto;
use Psr\Log\LoggerInterface;

/**
 * Attachments of Matrix rooms are saved decrypted in the conversation folder of
 * the linked account. They are not shared with the conversation, the linked
 * user is its only member and owns the files.
 */
class MediaService {
	public function __construct(
		private readonly Config $talkConfig,
		private readonly ConversationFolderService $conversationFolderService,
		private readonly IRootFolder $rootFolder,
		private readonly AccountMapper $accountMapper,
		private readonly HomeserverMapper $homeserverMapper,
		private readonly ClientFactory $clientFactory,
		private readonly ICrypto $crypto,
		private readonly ITimeFactory $timeFactory,
		private readonly LoggerInterface $logger,
	) {
	}

	/**
	 * @param array{key: string, iv: string, sha256: string}|null $keys Keys of an encrypted attachment
	 * @param ?int $deadline Time at which the download is aborted
	 * @return File|null Null when the attachment could not be saved
	 */
	public function store(Room $room, MatrixRoom $matrixRoom, string $mxc, #[\SensitiveParameter] ?array $keys, string $name, ?int $deadline = null): ?File {
		try {
			$account = $this->accountMapper->getById($matrixRoom->getAccountId());
			if ($account->getStatus() !== Account::STATUS_ACTIVE) {
				return null;
			}
			$folder = $this->getFolder($account->getUserId(), $room);
			// Sanitized and renamed on conflicts like uploads in Talk
			$fileName = array_values($this->conversationFolderService->probeFilenames($folder, [$name])[0])[0];

			$homeserver = $this->homeserverMapper->getById($account->getHomeserverId());
			$timeout = $deadline !== null ? max(1, $deadline - $this->timeFactory->getTime()) : AccountService::MEDIA_TIMEOUT;
			$response = $this->clientFactory->forHomeserver($homeserver, $this->crypto->decrypt($account->getAccessToken()), $timeout, true)
				->downloadMedia($mxc);
			$size = $response->getBody()->getSize();
			$stream = $response->getBody()->detach();
			if (!is_resource($stream)) {
				throw new \RuntimeException('Empty response');
			}
			if ($keys !== null) {
				['stream' => $stream, 'size' => $size] = Attachment::decrypt($stream, $keys);
			}

			$freeSpace = $folder->getFreeSpace();
			if ($size !== null && $freeSpace >= 0 && $size > $freeSpace) {
				throw new NotEnoughSpaceException('Not enough free space for ' . $size . ' bytes');
			}
			return $folder->newFile($fileName, $stream);
		} catch (NotEnoughSpaceException $e) {
			$this->logger->info('Matrix attachment ' . $mxc . ' could not be saved, the storage quota is exceeded', ['exception' => $e]);
		} catch (\Exception $e) {
			$this->logger->warning('Matrix attachment ' . $mxc . ' could not be saved', ['exception' => $e]);
		}
		return null;
	}

	/**
	 * @param string $mediaKeys From {@see self::encryptKeys()}
	 * @param ?int $deadline Time at which the download is aborted
	 * @return File|null Null when the attachment could not be saved
	 */
	public function storeWithEncryptedKeys(Room $room, MatrixRoom $matrixRoom, string $mediaKeys, string $name, ?int $deadline): ?File {
		try {
			$media = json_decode($this->crypto->decrypt($mediaKeys), true, flags: JSON_THROW_ON_ERROR);
		} catch (\Exception $e) {
			$this->logger->warning('Keys of a Matrix attachment could not be decrypted', ['exception' => $e]);
			return null;
		}
		$keys = $media['keys'] !== null ? array_map('base64_decode', $media['keys']) : null;
		return $this->store($room, $matrixRoom, $media['mxc'], $keys, $name, $deadline);
	}

	/**
	 * @param array{key: string, iv: string, sha256: string}|null $keys Keys of an encrypted attachment
	 * @return string For {@see EventMap::$mediaKeys}
	 */
	public function encryptKeys(string $mxc, #[\SensitiveParameter] ?array $keys): string {
		return $this->crypto->encrypt(json_encode([
			'mxc' => $mxc,
			'keys' => $keys !== null ? array_map('base64_encode', $keys) : null,
		], JSON_THROW_ON_ERROR));
	}

	/**
	 * The conversation folder in the attachment folder, the attachment folder
	 * itself when conversation subfolders are disabled
	 */
	protected function getFolder(string $userId, Room $room): Folder {
		$this->conversationFolderService->ensureAttachmentFolderExists($userId);
		$folder = $this->rootFolder->getUserFolder($userId)->get(mb_ltrim($this->talkConfig->getAttachmentFolder($userId), '/'));
		if (!$folder instanceof Folder) {
			throw new \RuntimeException('Attachment folder is not a directory');
		}
		if (!$this->talkConfig->isConversationSubfoldersEnabled()) {
			return $folder;
		}

		$name = $this->talkConfig->getConversationFolderName($room, $userId);
		try {
			$conversationFolder = $folder->get($name);
		} catch (NotFoundException) {
			return $folder->newFolder($name);
		}
		if (!$conversationFolder instanceof Folder) {
			throw new \RuntimeException('Conversation folder is not a directory');
		}
		return $conversationFolder;
	}
}
