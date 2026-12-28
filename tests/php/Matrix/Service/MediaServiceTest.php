<?php

declare(strict_types=1);
/**
 * SPDX-FileCopyrightText: 2026 Nextcloud GmbH and Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\Talk\Tests\php\Matrix\Service;

use GuzzleHttp\Psr7\Response;
use GuzzleHttp\Psr7\Utils;
use OCA\Talk\Config;
use OCA\Talk\Matrix\Client\Client;
use OCA\Talk\Matrix\Client\Crypto\Attachment;
use OCA\Talk\Matrix\ClientFactory;
use OCA\Talk\Matrix\Model\Account;
use OCA\Talk\Matrix\Model\AccountMapper;
use OCA\Talk\Matrix\Model\Homeserver;
use OCA\Talk\Matrix\Model\HomeserverMapper;
use OCA\Talk\Matrix\Model\MatrixRoom;
use OCA\Talk\Matrix\Service\MediaService;
use OCA\Talk\Room;
use OCA\Talk\Service\ConversationFolderService;
use OCP\AppFramework\Utility\ITimeFactory;
use OCP\Files\File;
use OCP\Files\Folder;
use OCP\Files\IRootFolder;
use OCP\Files\IUserFolder;
use OCP\Files\NotFoundException;
use OCP\Security\ICrypto;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\MockObject\MockObject;
use Psr\Log\LoggerInterface;
use Test\TestCase;

class MediaServiceTest extends TestCase {
	private Config&MockObject $talkConfig;
	private ConversationFolderService&MockObject $conversationFolderService;
	private IRootFolder&MockObject $rootFolder;
	private AccountMapper&MockObject $accountMapper;
	private ClientFactory&MockObject $clientFactory;
	private Client&MockObject $client;
	private Folder&MockObject $folder;
	private Room&MockObject $room;
	private MatrixRoom $matrixRoom;
	private MediaService $service;

	protected function setUp(): void {
		parent::setUp();
		$this->talkConfig = $this->createMock(Config::class);
		$this->conversationFolderService = $this->createMock(ConversationFolderService::class);
		$this->conversationFolderService->method('probeFilenames')->willReturnCallback(static fn (Folder $folder, array $names): array => [[$names[0] => 'renamed ' . $names[0]]]);
		$this->rootFolder = $this->createMock(IRootFolder::class);
		$this->accountMapper = $this->createMock(AccountMapper::class);
		$this->accountMapper->method('getById')->with('7')->willReturn(Account::fromRow(['id' => '7', 'user_id' => 'alice', 'homeserver_id' => '3', 'mxid' => '@alice:example.org', 'access_token' => 'encrypted-token']));
		$homeserverMapper = $this->createMock(HomeserverMapper::class);
		$homeserverMapper->method('getById')->with('3')->willReturn(Homeserver::fromRow(['id' => '3', 'base_url' => 'https://matrix.example.org']));
		$this->client = $this->createMock(Client::class);
		$this->clientFactory = $this->createMock(ClientFactory::class);
		$this->clientFactory->method('forHomeserver')->willReturn($this->client);
		$crypto = $this->createMock(ICrypto::class);
		$crypto->method('encrypt')->willReturnCallback(static fn (string $plaintext): string => 'encrypted-' . $plaintext);
		$crypto->method('decrypt')->willReturnCallback(static fn (string $encrypted): string => substr($encrypted, strlen('encrypted-')));
		$timeFactory = $this->createMock(ITimeFactory::class);
		$timeFactory->method('getTime')->willReturn(1000);

		$this->folder = $this->createMock(Folder::class);
		$this->folder->method('getFreeSpace')->willReturn(1000);
		$this->room = $this->createMock(Room::class);
		$this->matrixRoom = MatrixRoom::fromRow(['id' => '100', 'account_id' => '7', 'room_id' => 23, 'matrix_room_id' => '!room:example.org']);

		$this->service = new MediaService(
			$this->talkConfig,
			$this->conversationFolderService,
			$this->rootFolder,
			$this->accountMapper,
			$homeserverMapper,
			$this->clientFactory,
			$crypto,
			$timeFactory,
			$this->createMock(LoggerInterface::class),
		);
	}

	/**
	 * @param bool $exists Whether the conversation folder already exists
	 */
	private function subfolders(bool $enabled, bool $exists = true): void {
		$this->talkConfig->method('isConversationSubfoldersEnabled')->willReturn($enabled);
		$this->talkConfig->method('getAttachmentFolder')->with('alice')->willReturn('/Talk');
		$attachmentFolder = $enabled ? $this->createMock(Folder::class) : $this->folder;
		$userFolder = $this->createMock(IUserFolder::class);
		$userFolder->method('get')->with('Talk')->willReturn($attachmentFolder);
		$this->rootFolder->method('getUserFolder')->with('alice')->willReturn($userFolder);
		// Saved files stay with their owner, the folder is never shared with the conversation
		$this->conversationFolderService->expects(self::never())->method('getOrCreateSubfolder');

		if ($enabled) {
			$this->talkConfig->method('getConversationFolderName')->with($this->room, 'alice')->willReturn('Room-tok');
			if ($exists) {
				$attachmentFolder->method('get')->with('Room-tok')->willReturn($this->folder);
				$attachmentFolder->expects(self::never())->method('newFolder');
			} else {
				$attachmentFolder->method('get')->with('Room-tok')->willThrowException(new NotFoundException());
				$attachmentFolder->expects(self::once())->method('newFolder')->with('Room-tok')->willReturn($this->folder);
			}
		}
	}

	private function download(string $content): void {
		$this->client->method('downloadMedia')->with('mxc://example.org/abc')->willReturn(new Response(200, [], $content));
	}

	public function testStoresInConversationFolder(): void {
		$this->subfolders(true);
		$this->download('content');
		$file = $this->createMock(File::class);
		$this->folder->expects(self::once())
			->method('newFile')
			->willReturnCallback(static function (string $name, $content) use ($file): File {
				self::assertSame('renamed cat.jpg', $name);
				self::assertSame('content', stream_get_contents($content));
				return $file;
			});

		self::assertSame($file, $this->service->store($this->room, $this->matrixRoom, 'mxc://example.org/abc', null, 'cat.jpg'));
	}

	public function testCreatesConversationFolder(): void {
		$this->subfolders(true, false);
		$this->download('content');
		$this->folder->expects(self::once())->method('newFile')->willReturn($this->createMock(File::class));

		self::assertNotNull($this->service->store($this->room, $this->matrixRoom, 'mxc://example.org/abc', null, 'cat.jpg'));
	}

	public function testStoresDecryptedAttachment(): void {
		$this->subfolders(true);
		$plaintext = Utils::tryFopen('php://memory', 'r+b');
		fwrite($plaintext, 'secret');
		rewind($plaintext);
		$encrypted = Attachment::encrypt($plaintext);
		$this->download(stream_get_contents($encrypted['stream']));
		$this->folder->expects(self::once())
			->method('newFile')
			->willReturnCallback(function (string $name, $content): File {
				self::assertSame('secret', stream_get_contents($content));
				return $this->createMock(File::class);
			});

		$this->service->store($this->room, $this->matrixRoom, 'mxc://example.org/abc', Attachment::getKeys($encrypted['file']), 'secret.txt');
	}

	public function testStoresWithEncryptedKeys(): void {
		$this->subfolders(true);
		$plaintext = Utils::tryFopen('php://memory', 'r+b');
		fwrite($plaintext, 'secret');
		rewind($plaintext);
		$encrypted = Attachment::encrypt($plaintext);
		$this->download(stream_get_contents($encrypted['stream']));
		$this->folder->expects(self::once())
			->method('newFile')
			->willReturnCallback(function (string $name, $content): File {
				self::assertSame('secret', stream_get_contents($content));
				return $this->createMock(File::class);
			});

		$keys = $this->service->encryptKeys('mxc://example.org/abc', Attachment::getKeys($encrypted['file']));
		self::assertNotNull($this->service->storeWithEncryptedKeys($this->room, $this->matrixRoom, $keys, 'secret.txt', 1015));
	}

	public function testStoresUnencryptedAttachmentWithEncryptedKeys(): void {
		$this->subfolders(true);
		$this->download('content');
		$this->folder->expects(self::once())->method('newFile')->willReturn($this->createMock(File::class));

		self::assertNotNull($this->service->storeWithEncryptedKeys($this->room, $this->matrixRoom, $this->service->encryptKeys('mxc://example.org/abc', null), 'cat.jpg', null));
	}

	public static function dataTimeout(): array {
		return [
			'no deadline' => [null, 600],
			'time left' => [1015, 15],
			'deadline passed' => [1000, 1],
		];
	}

	#[DataProvider('dataTimeout')]
	public function testTimeout(?int $deadline, int $timeout): void {
		$this->subfolders(true);
		$this->download('content');
		$this->folder->method('newFile')->willReturn($this->createMock(File::class));
		$this->clientFactory->expects(self::once())->method('forHomeserver')->with(self::anything(), 'token', $timeout, true);

		self::assertNotNull($this->service->store($this->room, $this->matrixRoom, 'mxc://example.org/abc', null, 'cat.jpg', $deadline));
	}

	public function testEncryptKeys(): void {
		self::assertSame('encrypted-{"mxc":"mxc:\/\/example.org\/abc","keys":{"key":"a2V5","iv":"aXY=","sha256":"aGFzaA=="}}', $this->service->encryptKeys('mxc://example.org/abc', ['key' => 'key', 'iv' => 'iv', 'sha256' => 'hash']));
		self::assertSame('encrypted-{"mxc":"mxc:\/\/example.org\/abc","keys":null}', $this->service->encryptKeys('mxc://example.org/abc', null));
	}

	public function testStoresInAttachmentFolderWithoutConversationSubfolders(): void {
		$this->subfolders(false);
		$this->talkConfig->expects(self::never())->method('getConversationFolderName');
		$this->download('content');
		$this->folder->expects(self::once())->method('newFile')->willReturn($this->createMock(File::class));

		self::assertNotNull($this->service->store($this->room, $this->matrixRoom, 'mxc://example.org/abc', null, 'cat.jpg'));
	}

	public function testQuotaExceeded(): void {
		$this->subfolders(true);
		$this->download(str_repeat('x', 1001));
		$this->folder->expects(self::never())->method('newFile');

		self::assertNull($this->service->store($this->room, $this->matrixRoom, 'mxc://example.org/abc', null, 'big.bin'));
	}

	public function testDownloadFailure(): void {
		$this->subfolders(true);
		$this->client->method('downloadMedia')->willThrowException(new \RuntimeException('unreachable'));
		$this->folder->expects(self::never())->method('newFile');

		self::assertNull($this->service->store($this->room, $this->matrixRoom, 'mxc://example.org/abc', null, 'cat.jpg'));
	}
}
