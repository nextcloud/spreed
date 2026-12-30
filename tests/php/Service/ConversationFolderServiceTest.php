<?php

declare(strict_types=1);
/**
 * SPDX-FileCopyrightText: 2026 Nextcloud GmbH and Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\Talk\Tests\php\Service;

use OCA\Talk\Config as TalkConfig;
use OCA\Talk\Room;
use OCA\Talk\Service\ConversationFolderService;
use OCP\Constants;
use OCP\Files\FileInfo;
use OCP\Files\Folder;
use OCP\Files\IFilenameValidator;
use OCP\Files\IRootFolder;
use OCP\Files\IUserFolder;
use OCP\Files\Node;
use OCP\Files\NotEnoughSpaceException;
use OCP\Files\NotFoundException;
use OCP\Share\Exceptions\GenericShareException;
use OCP\Share\IManager as IShareManager;
use OCP\Share\IShare;
use OCP\Teams\ITeamFolderProvider;
use OCP\Teams\ITeamManager;
use OCP\Teams\TeamFolder;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\MockObject\MockObject;
use Psr\Log\LoggerInterface;
use Test\TestCase;

class ConversationFolderServiceTest extends TestCase {
	protected TalkConfig&MockObject $talkConfig;
	protected IRootFolder&MockObject $rootFolder;
	protected IShareManager&MockObject $shareManager;
	protected IFilenameValidator&MockObject $filenameValidator;
	protected LoggerInterface&MockObject $logger;
	protected ITeamManager&MockObject $teamManager;
	protected ConversationFolderService $service;

	public function setUp(): void {
		parent::setUp();

		$this->talkConfig = $this->createMock(TalkConfig::class);
		$this->rootFolder = $this->createMock(IRootFolder::class);
		$this->shareManager = $this->createMock(IShareManager::class);
		$this->filenameValidator = $this->createMock(IFilenameValidator::class);
		$this->filenameValidator->method('sanitizeFilename')->willReturnArgument(0);
		$this->logger = $this->createMock(LoggerInterface::class);
		$this->teamManager = $this->createMock(ITeamManager::class);

		$this->service = new ConversationFolderService(
			$this->talkConfig,
			$this->rootFolder,
			$this->shareManager,
			$this->filenameValidator,
			$this->logger,
			$this->teamManager,
		);
	}

	private function makeRoom(string $token = 'abc123'): Room&MockObject {
		$room = $this->createMock(Room::class);
		$room->method('getToken')->willReturn($token);
		return $room;
	}

	/**
	 * Create a user-folder mock with getFreeSpace() pre-configured.
	 * Defaults to SPACE_UNLIMITED so tests that don't care about quota
	 * don't trip the quota check.
	 */
	private function makeUserFolderMock(int|float $freeSpace = FileInfo::SPACE_UNLIMITED): IUserFolder&MockObject {
		$userFolder = $this->createMock(IUserFolder::class);
		$userFolder->method('getFreeSpace')->willReturn($freeSpace);
		return $userFolder;
	}

	/** Set up a share mock that accepts all fluent setters and returns itself. */
	private function makeShareMock(): IShare&MockObject {
		$share = $this->createMock(IShare::class);
		$share->method('setNode')->willReturnSelf();
		$share->method('setShareType')->willReturnSelf();
		$share->method('setSharedBy')->willReturnSelf();
		$share->method('setShareOwner')->willReturnSelf();
		$share->method('setSharedWith')->willReturnSelf();
		$share->method('setPermissions')->willReturnSelf();
		$share->method('setMailSend')->willReturnSelf();
		return $share;
	}

	// -------------------------------------------------------------------------
	// getOrCreateSubfolder — quota check
	// -------------------------------------------------------------------------

	public function testGetOrCreateSubfolderThrowsWhenQuotaExhausted(): void {
		$room = $this->makeRoom();
		$userId = 'alice';

		$userFolder = $this->makeUserFolderMock(0);
		$this->rootFolder->method('getUserFolder')->with($userId)->willReturn($userFolder);

		$this->expectException(NotEnoughSpaceException::class);
		$this->service->getOrCreateSubfolder($userId, $room, false);
	}

	public function testGetOrCreateSubfolderProceedsWithUnlimitedQuota(): void {
		$room = $this->makeRoom('tok0a');
		$userId = 'alice';

		$userFolder = $this->makeUserFolderMock(FileInfo::SPACE_UNLIMITED);
		$attachmentNode = $this->createMock(Folder::class);
		$convFolder = $this->createMock(Folder::class);
		$subfolder = $this->createStub(Folder::class);

		$this->talkConfig->method('getAttachmentFolder')->willReturn('/Talk');
		$this->talkConfig->method('getConversationFolderName')->willReturn('Room-tok0a');
		$this->talkConfig->method('getConversationSubfolderName')->willReturn('Alice-alice');

		$this->rootFolder->method('getUserFolder')->willReturn($userFolder);
		$userFolder->method('get')->willReturn($attachmentNode);
		$attachmentNode->method('get')->willReturn($convFolder);
		$convFolder->method('get')->willReturn($subfolder);
		$this->shareManager->method('newShare')->willReturn($this->makeShareMock());

		// No exception expected
		$result = $this->service->getOrCreateSubfolder($userId, $room, false);
		$this->assertSame($subfolder, $result);
	}

	public function testGetOrCreateSubfolderProceedsWithNotComputedQuota(): void {
		$room = $this->makeRoom('tok0b');
		$userId = 'alice';

		$userFolder = $this->makeUserFolderMock(FileInfo::SPACE_NOT_COMPUTED);
		$attachmentNode = $this->createMock(Folder::class);
		$convFolder = $this->createMock(Folder::class);
		$subfolder = $this->createStub(Folder::class);

		$this->talkConfig->method('getAttachmentFolder')->willReturn('/Talk');
		$this->talkConfig->method('getConversationFolderName')->willReturn('Room-tok0b');
		$this->talkConfig->method('getConversationSubfolderName')->willReturn('Alice-alice');

		$this->rootFolder->method('getUserFolder')->willReturn($userFolder);
		$userFolder->method('get')->willReturn($attachmentNode);
		$attachmentNode->method('get')->willReturn($convFolder);
		$convFolder->method('get')->willReturn($subfolder);
		$this->shareManager->method('newShare')->willReturn($this->makeShareMock());

		$result = $this->service->getOrCreateSubfolder($userId, $room, false);
		$this->assertSame($subfolder, $result);
	}

	public function testGetOrCreateSubfolderProceedsWhenSpaceAvailable(): void {
		$room = $this->makeRoom('tok0c');
		$userId = 'alice';

		$userFolder = $this->makeUserFolderMock(1024 * 1024); // 1 MB free
		$attachmentNode = $this->createMock(Folder::class);
		$convFolder = $this->createMock(Folder::class);
		$subfolder = $this->createStub(Folder::class);

		$this->talkConfig->method('getAttachmentFolder')->willReturn('/Talk');
		$this->talkConfig->method('getConversationFolderName')->willReturn('Room-tok0c');
		$this->talkConfig->method('getConversationSubfolderName')->willReturn('Alice-alice');

		$this->rootFolder->method('getUserFolder')->willReturn($userFolder);
		$userFolder->method('get')->willReturn($attachmentNode);
		$attachmentNode->method('get')->willReturn($convFolder);
		$convFolder->method('get')->willReturn($subfolder);
		$this->shareManager->method('newShare')->willReturn($this->makeShareMock());

		$result = $this->service->getOrCreateSubfolder($userId, $room, false);
		$this->assertSame($subfolder, $result);
	}

	// -------------------------------------------------------------------------
	// getOrCreateSubfolder — happy paths
	// -------------------------------------------------------------------------

	public function testGetOrCreateSubfolderAllFoldersExist(): void {
		$room = $this->makeRoom('tok1');
		$userId = 'alice';

		$subfolder = $this->createStub(Folder::class);
		$convFolder = $this->createMock(Folder::class);
		$attachmentNode = $this->createMock(Folder::class);
		$userFolder = $this->makeUserFolderMock();

		$this->talkConfig->method('getAttachmentFolder')->with($userId)->willReturn('/Talk');
		$this->talkConfig->method('getConversationFolderName')->willReturn('My Room-tok1');
		$this->talkConfig->method('getConversationSubfolderName')->with($userId)->willReturn('Alice-alice');

		$this->rootFolder->method('getUserFolder')->with($userId)->willReturn($userFolder);
		$userFolder->method('get')->with('Talk')->willReturn($attachmentNode);
		$attachmentNode->method('get')->with('My Room-tok1')->willReturn($convFolder);
		$convFolder->method('get')->with('Alice-alice')->willReturn($subfolder);

		$this->shareManager->method('newShare')->willReturn($this->makeShareMock());
		$this->shareManager->expects($this->once())->method('createShare');

		$result = $this->service->getOrCreateSubfolder($userId, $room, false);
		$this->assertSame($subfolder, $result);
	}

	public function testGetOrCreateSubfolderCreatesAttachmentFolder(): void {
		$room = $this->makeRoom('tok2');
		$userId = 'bob';

		$userFolder = $this->makeUserFolderMock();
		$attachmentNode = $this->createMock(Folder::class);
		$convFolder = $this->createMock(Folder::class);
		$subfolder = $this->createStub(Folder::class);

		$this->talkConfig->method('getAttachmentFolder')->willReturn('Talk');
		$this->talkConfig->method('getConversationFolderName')->willReturn('Room-tok2');
		$this->talkConfig->method('getConversationSubfolderName')->willReturn('Bob-bob');

		$this->rootFolder->method('getUserFolder')->willReturn($userFolder);

		// Attachment folder doesn't exist yet
		$userFolder->method('get')->with('Talk')->willThrowException(new NotFoundException());
		$userFolder->method('newFolder')->with('Talk')->willReturn($attachmentNode);

		$attachmentNode->method('get')->with('Room-tok2')->willReturn($convFolder);
		$convFolder->method('get')->with('Bob-bob')->willReturn($subfolder);

		$this->shareManager->method('newShare')->willReturn($this->makeShareMock());

		$result = $this->service->getOrCreateSubfolder($userId, $room, false);
		$this->assertSame($subfolder, $result);
	}

	public function testGetOrCreateSubfolderCreatesConvFolder(): void {
		$room = $this->makeRoom('tok3');
		$userId = 'carol';

		$userFolder = $this->makeUserFolderMock();
		$attachmentNode = $this->createMock(Folder::class);
		$convFolder = $this->createMock(Folder::class);
		$subfolder = $this->createStub(Folder::class);

		$this->talkConfig->method('getAttachmentFolder')->willReturn('/Talk');
		$this->talkConfig->method('getConversationFolderName')->willReturn('Room-tok3');
		$this->talkConfig->method('getConversationSubfolderName')->willReturn('Carol-carol');

		$this->rootFolder->method('getUserFolder')->willReturn($userFolder);
		$userFolder->method('get')->with('Talk')->willReturn($attachmentNode);

		// Conv folder doesn't exist yet
		$attachmentNode->method('get')->with('Room-tok3')->willThrowException(new NotFoundException());
		$attachmentNode->method('newFolder')->with('Room-tok3')->willReturn($convFolder);

		$convFolder->method('get')->with('Carol-carol')->willReturn($subfolder);

		$this->shareManager->method('newShare')->willReturn($this->makeShareMock());

		$result = $this->service->getOrCreateSubfolder($userId, $room, false);
		$this->assertSame($subfolder, $result);
	}

	public function testGetOrCreateSubfolderCreatesUserSubfolder(): void {
		$room = $this->makeRoom('tok4');
		$userId = 'dave';

		$userFolder = $this->makeUserFolderMock();
		$attachmentNode = $this->createMock(Folder::class);
		$convFolder = $this->createMock(Folder::class);
		$subfolder = $this->createStub(Folder::class);

		$this->talkConfig->method('getAttachmentFolder')->willReturn('/Talk');
		$this->talkConfig->method('getConversationFolderName')->willReturn('Room-tok4');
		$this->talkConfig->method('getConversationSubfolderName')->willReturn('Dave-dave');

		$this->rootFolder->method('getUserFolder')->willReturn($userFolder);
		$userFolder->method('get')->with('Talk')->willReturn($attachmentNode);
		$attachmentNode->method('get')->with('Room-tok4')->willReturn($convFolder);

		// User subfolder doesn't exist yet
		$convFolder->method('get')->with('Dave-dave')->willThrowException(new NotFoundException());
		$convFolder->method('newFolder')->with('Dave-dave')->willReturn($subfolder);

		$this->shareManager->method('newShare')->willReturn($this->makeShareMock());

		$result = $this->service->getOrCreateSubfolder($userId, $room, false);
		$this->assertSame($subfolder, $result);
	}

	// -------------------------------------------------------------------------
	// getOrCreateSubfolder — error: path component is a file, not a folder
	// -------------------------------------------------------------------------

	public function testGetOrCreateSubfolderThrowsWhenAttachmentFolderIsFile(): void {
		$room = $this->makeRoom();
		$userId = 'alice';

		$userFolder = $this->makeUserFolderMock();
		$fileNode = $this->createStub(Node::class); // not a Folder

		$this->talkConfig->method('getAttachmentFolder')->willReturn('/Talk');
		$this->talkConfig->method('getConversationFolderName')->willReturn('My Room-abc123');
		$this->talkConfig->method('getConversationSubfolderName')->willReturn('Alice-alice');

		$this->rootFolder->method('getUserFolder')->willReturn($userFolder);
		$userFolder->method('get')->with('Talk')->willReturn($fileNode);

		$this->expectException(\RuntimeException::class);
		$this->service->getOrCreateSubfolder($userId, $room, false);
	}

	public function testGetOrCreateSubfolderThrowsWhenConvFolderIsFile(): void {
		$room = $this->makeRoom();
		$userId = 'alice';

		$userFolder = $this->makeUserFolderMock();
		$attachmentNode = $this->createMock(Folder::class);
		$fileNode = $this->createStub(Node::class); // not a Folder

		$this->talkConfig->method('getAttachmentFolder')->willReturn('/Talk');
		$this->talkConfig->method('getConversationFolderName')->willReturn('My Room-abc123');
		$this->talkConfig->method('getConversationSubfolderName')->willReturn('Alice-alice');

		$this->rootFolder->method('getUserFolder')->willReturn($userFolder);
		$userFolder->method('get')->willReturn($attachmentNode);
		$attachmentNode->method('get')->willReturn($fileNode);

		$this->expectException(\RuntimeException::class);
		$this->service->getOrCreateSubfolder($userId, $room, false);
	}

	public function testGetOrCreateSubfolderThrowsWhenUserSubfolderIsFile(): void {
		$room = $this->makeRoom();
		$userId = 'alice';

		$userFolder = $this->makeUserFolderMock();
		$attachmentNode = $this->createMock(Folder::class);
		$convFolder = $this->createMock(Folder::class);
		$fileNode = $this->createStub(Node::class); // not a Folder

		$this->talkConfig->method('getAttachmentFolder')->willReturn('/Talk');
		$this->talkConfig->method('getConversationFolderName')->willReturn('My Room-abc123');
		$this->talkConfig->method('getConversationSubfolderName')->willReturn('Alice-alice');

		$this->rootFolder->method('getUserFolder')->willReturn($userFolder);
		$userFolder->method('get')->willReturn($attachmentNode);
		$attachmentNode->method('get')->willReturn($convFolder);
		$convFolder->method('get')->willReturn($fileNode);

		$this->expectException(\RuntimeException::class);
		$this->service->getOrCreateSubfolder($userId, $room, false);
	}

	// -------------------------------------------------------------------------
	// ensureSubfolderShared — duplicate share is silently ignored
	// -------------------------------------------------------------------------

	public function testGetOrCreateSubfolderSilentlyIgnoresDuplicateShare(): void {
		$room = $this->makeRoom('tok5');
		$userId = 'alice';

		$userFolder = $this->makeUserFolderMock();
		$attachmentNode = $this->createMock(Folder::class);
		$convFolder = $this->createMock(Folder::class);
		$subfolder = $this->createStub(Folder::class);

		$this->talkConfig->method('getAttachmentFolder')->willReturn('/Talk');
		$this->talkConfig->method('getConversationFolderName')->willReturn('Room-tok5');
		$this->talkConfig->method('getConversationSubfolderName')->willReturn('Alice-alice');

		$this->rootFolder->method('getUserFolder')->willReturn($userFolder);
		$userFolder->method('get')->willReturn($attachmentNode);
		$attachmentNode->method('get')->willReturn($convFolder);
		$convFolder->method('get')->willReturn($subfolder);

		$this->shareManager->method('newShare')->willReturn($this->makeShareMock());
		// createShare throws "already shared" — must be swallowed, not propagated
		$this->shareManager->method('createShare')
			->willThrowException(new GenericShareException('Already shared', 'Already shared', 403));

		// No exception expected
		$result = $this->service->getOrCreateSubfolder($userId, $room, false);
		$this->assertSame($subfolder, $result);
	}

	// -------------------------------------------------------------------------
	// ensureSubfolderShared — non-duplicate exceptions are re-thrown
	// -------------------------------------------------------------------------

	public function testGetOrCreateSubfolderRethrowsUnexpectedShareException(): void {
		$room = $this->makeRoom('tok6');
		$userId = 'alice';

		$userFolder = $this->makeUserFolderMock();
		$attachmentNode = $this->createMock(Folder::class);
		$convFolder = $this->createMock(Folder::class);
		$subfolder = $this->createStub(Folder::class);

		$this->talkConfig->method('getAttachmentFolder')->willReturn('/Talk');
		$this->talkConfig->method('getConversationFolderName')->willReturn('Room-tok6');
		$this->talkConfig->method('getConversationSubfolderName')->willReturn('Alice-alice');

		$this->rootFolder->method('getUserFolder')->willReturn($userFolder);
		$userFolder->method('get')->willReturn($attachmentNode);
		$attachmentNode->method('get')->willReturn($convFolder);
		$convFolder->method('get')->willReturn($subfolder);

		$this->shareManager->method('newShare')->willReturn($this->makeShareMock());
		$this->shareManager->method('createShare')
			->willThrowException(new \RuntimeException('Unexpected DB error'));

		$this->expectException(\RuntimeException::class);
		$this->expectExceptionMessage('Unexpected DB error');

		$this->service->getOrCreateSubfolder($userId, $room, false);
	}

	public function testGetOrCreateSubfolderRethrowsNonDuplicateGenericShareException(): void {
		$room = $this->makeRoom('tok6b');
		$userId = 'alice';

		$userFolder = $this->makeUserFolderMock();
		$attachmentNode = $this->createMock(Folder::class);
		$convFolder = $this->createMock(Folder::class);
		$subfolder = $this->createStub(Folder::class);

		$this->talkConfig->method('getAttachmentFolder')->willReturn('/Talk');
		$this->talkConfig->method('getConversationFolderName')->willReturn('Room-tok6b');
		$this->talkConfig->method('getConversationSubfolderName')->willReturn('Alice-alice');

		$this->rootFolder->method('getUserFolder')->willReturn($userFolder);
		$userFolder->method('get')->willReturn($attachmentNode);
		$attachmentNode->method('get')->willReturn($convFolder);
		$convFolder->method('get')->willReturn($subfolder);

		$this->shareManager->method('newShare')->willReturn($this->makeShareMock());
		// A GenericShareException whose message is NOT 'Already shared' must be rethrown.
		$this->shareManager->method('createShare')
			->willThrowException(new GenericShareException('Room not found', 'Conversation not found', 404));

		$this->expectException(GenericShareException::class);
		$this->expectExceptionMessage('Room not found');

		$this->service->getOrCreateSubfolder($userId, $room, false);
	}

	// -------------------------------------------------------------------------
	// ensureSubfolderShared — share properties
	// -------------------------------------------------------------------------

	public function testGetOrCreateSubfolderSetsCorrectShareProperties(): void {
		$room = $this->makeRoom('tok7');
		$userId = 'alice';

		$userFolder = $this->makeUserFolderMock();
		$attachmentNode = $this->createMock(Folder::class);
		$convFolder = $this->createMock(Folder::class);
		$subfolder = $this->createStub(Folder::class);

		$this->talkConfig->method('getAttachmentFolder')->willReturn('/Talk');
		$this->talkConfig->method('getConversationFolderName')->willReturn('Room-tok7');
		$this->talkConfig->method('getConversationSubfolderName')->willReturn('Alice-alice');

		$this->rootFolder->method('getUserFolder')->willReturn($userFolder);
		$userFolder->method('get')->willReturn($attachmentNode);
		$attachmentNode->method('get')->willReturn($convFolder);
		$convFolder->method('get')->willReturn($subfolder);

		$newShare = $this->createMock(IShare::class);
		$this->shareManager->method('newShare')->willReturn($newShare);

		$newShare->expects($this->once())->method('setNode')->with($subfolder)->willReturnSelf();
		$newShare->expects($this->once())->method('setShareType')->with(IShare::TYPE_ROOM)->willReturnSelf();
		$newShare->expects($this->once())->method('setSharedBy')->with($userId)->willReturnSelf();
		$newShare->expects($this->once())->method('setShareOwner')->with($userId)->willReturnSelf();
		$newShare->expects($this->once())->method('setSharedWith')->with('tok7')->willReturnSelf();
		$newShare->expects($this->once())->method('setPermissions')->with(Constants::PERMISSION_READ)->willReturnSelf();
		$newShare->expects($this->once())->method('setMailSend')->with(false)->willReturnSelf();

		$this->service->getOrCreateSubfolder($userId, $room, false);
	}

	// -------------------------------------------------------------------------
	// getFileNode
	// -------------------------------------------------------------------------

	public function testGetFileNodeReturnsNodeFromUserFolder(): void {
		$userId = 'alice';
		$filePath = 'Talk/Room-tok/Alice-alice/test.txt';

		$userFolder = $this->createMock(IUserFolder::class);
		$node = $this->createStub(Node::class);

		$this->rootFolder->method('getUserFolder')->with($userId)->willReturn($userFolder);
		$userFolder->method('get')->with($filePath)->willReturn($node);

		$result = $this->service->getFileNode($userId, $filePath);
		$this->assertSame($node, $result);
	}

	public function testGetFileNodeThrowsWhenPathNotFound(): void {
		$userId = 'alice';
		$filePath = 'Talk/Room-tok/Alice-alice/missing.txt';

		$userFolder = $this->createMock(IUserFolder::class);

		$this->rootFolder->method('getUserFolder')->with($userId)->willReturn($userFolder);
		$userFolder->method('get')->with($filePath)->willThrowException(new NotFoundException('missing.txt'));

		$this->expectException(NotFoundException::class);
		$this->service->getFileNode($userId, $filePath);
	}

	// -------------------------------------------------------------------------
	// getRelativePath
	// -------------------------------------------------------------------------

	public function testGetRelativePathStripsLeadingSlash(): void {
		$userId = 'alice';

		$subfolder = $this->createMock(Folder::class);
		$subfolder->method('getPath')->willReturn('/alice/files/Talk/Room-tok/Alice-alice');

		$userFolder = $this->createMock(IUserFolder::class);
		$userFolder->method('getRelativePath')
			->with('/alice/files/Talk/Room-tok/Alice-alice')
			->willReturn('/Talk/Room-tok/Alice-alice');

		$this->rootFolder->method('getUserFolder')->with($userId)->willReturn($userFolder);

		$result = $this->service->getRelativePath($userId, $subfolder);
		$this->assertSame('Talk/Room-tok/Alice-alice', $result);
	}

	// -------------------------------------------------------------------------
	// getOrCreateDraftFolder
	// -------------------------------------------------------------------------

	public function testGetOrCreateDraftFolderReturnsExistingDraft(): void {
		$convFolder = $this->createMock(Folder::class);
		$subfolder = $this->createMock(Folder::class);
		$draftFolder = $this->createStub(Folder::class);

		$subfolder->method('getParent')->willReturn($convFolder);
		$convFolder->method('get')->with('Draft')->willReturn($draftFolder);

		$result = $this->service->getOrCreateDraftFolder($subfolder);
		$this->assertSame($draftFolder, $result);
	}

	public function testGetOrCreateDraftFolderCreatesWhenMissing(): void {
		$convFolder = $this->createMock(Folder::class);
		$subfolder = $this->createMock(Folder::class);
		$draftFolder = $this->createStub(Folder::class);

		$subfolder->method('getParent')->willReturn($convFolder);
		$convFolder->method('get')->with('Draft')->willThrowException(new NotFoundException('Draft'));
		$convFolder->expects($this->once())->method('newFolder')->with('Draft')->willReturn($draftFolder);

		$result = $this->service->getOrCreateDraftFolder($subfolder);
		$this->assertSame($draftFolder, $result);
	}

	public function testGetOrCreateDraftFolderThrowsWhenDraftIsFile(): void {
		$convFolder = $this->createMock(Folder::class);
		$subfolder = $this->createMock(Folder::class);
		$fileNode = $this->createStub(Node::class); // not a Folder

		$subfolder->method('getParent')->willReturn($convFolder);
		$convFolder->method('get')->with('Draft')->willReturn($fileNode);

		$this->expectException(\RuntimeException::class);
		$this->service->getOrCreateDraftFolder($subfolder);
	}

	public function testGetOrCreateDeletedFolderCreatesWhenMissing(): void {
		$convFolder = $this->createMock(Folder::class);
		$subfolder = $this->createMock(Folder::class);
		$deletedFolder = $this->createStub(Folder::class);

		$subfolder->method('getParent')->willReturn($convFolder);
		$convFolder->method('get')->with('Deleted')->willThrowException(new NotFoundException('Deleted'));
		$convFolder->expects($this->once())->method('newFolder')->with('Deleted')->willReturn($deletedFolder);

		$this->assertSame($deletedFolder, $this->service->getOrCreateDeletedFolder($subfolder));
	}

	// -------------------------------------------------------------------------
	// moveToDeletedFolder
	// -------------------------------------------------------------------------

	private function makeAttachmentInSubfolder(string $sharedWith): array {
		$convFolder = $this->createMock(Folder::class);
		$subfolder = $this->createMock(Folder::class);
		$subfolder->method('getParent')->willReturn($convFolder);

		$file = $this->createMock(Node::class);
		$file->method('getType')->willReturn(FileInfo::TYPE_FILE);
		$file->method('getParent')->willReturn($subfolder);
		$file->method('getName')->willReturn('photo.jpg');
		$file->method('getPath')->willReturn('/alice/files/Talk/Room-tok/Alice-alice/photo.jpg');

		$userFolder = $this->makeUserFolderMock();
		$userFolder->method('getFirstNodeById')->with(42)->willReturn($file);
		$this->rootFolder->method('getUserFolder')->with('alice')->willReturn($userFolder);

		$share = $this->createMock(IShare::class);
		$share->method('getSharedWith')->willReturn($sharedWith);
		$this->shareManager->method('getSharesBy')
			->with('alice', IShare::TYPE_ROOM, $subfolder, false, -1)
			->willReturn([$share]);

		return [$convFolder, $file];
	}

	public function testMoveToDeletedFolderMovesSharedAttachment(): void {
		[$convFolder, $file] = $this->makeAttachmentInSubfolder('tok');

		$deletedFolder = $this->createMock(Folder::class);
		$deletedFolder->method('get')->with('photo.jpg')->willThrowException(new NotFoundException());
		$deletedFolder->method('getPath')->willReturn('/alice/files/Talk/Room-tok/Deleted');
		$deletedFolder->method('getParent')->willReturn($convFolder);
		$convFolder->method('get')->with('Deleted')->willReturn($deletedFolder);

		$file->expects($this->once())
			->method('move')
			->with('/alice/files/Talk/Room-tok/Deleted/photo.jpg')
			->willReturn($file);

		$this->service->moveToDeletedFolder('alice', 'tok', 42);
	}

	public function testMoveToDeletedFolderSkipsWhenParentNotSharedWithRoom(): void {
		[$convFolder, $file] = $this->makeAttachmentInSubfolder('other');

		$convFolder->expects($this->never())->method('get');
		$file->expects($this->never())->method('move');

		$this->service->moveToDeletedFolder('alice', 'tok', 42);
	}

	public function testMoveToDeletedFolderSkipsMissingFile(): void {
		$userFolder = $this->makeUserFolderMock();
		$userFolder->method('getFirstNodeById')->with(42)->willReturn(null);
		$this->rootFolder->method('getUserFolder')->with('alice')->willReturn($userFolder);

		$this->shareManager->expects($this->never())->method('getSharesBy');

		$this->service->moveToDeletedFolder('alice', 'tok', 42);
	}

	// -------------------------------------------------------------------------
	// Team conversations with a team folder
	// -------------------------------------------------------------------------

	private function makeTeamRoom(): Room&MockObject {
		$room = $this->makeRoom('tok');
		$room->method('getObjectType')->willReturn(Room::OBJECT_TYPE_TEAM);
		$room->method('getObjectId')->willReturn('team1');
		return $room;
	}

	/**
	 * Team A/.system/Alice-alice in the team folder and Talk/Team A-tok in the home of alice
	 *
	 * @return array{subfolder: Folder&MockObject, convFolder: Folder&MockObject, userFolder: IUserFolder&MockObject}
	 */
	private function mockTeamFolder(bool $exists = true, string $internalPath = '', bool $writable = true, int $freeSpace = FileInfo::SPACE_UNLIMITED): array {
		$provider = $this->createMock(ITeamFolderProvider::class);
		$provider->method('getTeamFolder')->with('team1')->willReturn($exists ? new TeamFolder(1, 'Team A') : null);
		$this->teamManager->method('getTeamFolderProvider')->willReturn($provider);

		$teamFolder = $this->createMock(Folder::class);
		$teamFolder->method('getName')->willReturn('Team A');
		$teamFolder->method('getInternalPath')->willReturn($internalPath);
		$teamFolder->method('isCreatable')->willReturn($writable);
		$attachmentFolder = $this->createMock(Folder::class);
		$attachmentFolder->method('getName')->willReturn('.system');
		$attachmentFolder->method('getParent')->willReturn($teamFolder);
		$subfolder = $this->createMock(Folder::class);
		$subfolder->method('getParent')->willReturn($attachmentFolder);
		$subfolder->method('getFreeSpace')->willReturn($freeSpace);
		$teamFolder->method('get')->with('.system')->willReturn($attachmentFolder);
		$attachmentFolder->method('get')->with('Alice-alice')->willReturn($subfolder);

		$talkFolder = $this->createMock(Folder::class);
		$convFolder = $this->createMock(Folder::class);
		$convFolder->method('getName')->willReturn('Team A-tok');
		$talkFolder->method('get')->with('Team A-tok')->willReturn($convFolder);
		$talkFolder->method('getDirectoryListing')->willReturn([$convFolder]);
		$userFolder = $this->makeUserFolderMock();
		$userFolder->method('get')->willReturnMap([['Team A', $teamFolder], ['Talk', $talkFolder]]);
		$this->rootFolder->method('getUserFolder')->with('alice')->willReturn($userFolder);

		$this->talkConfig->method('getAttachmentFolder')->willReturn('/Talk');
		$this->talkConfig->method('getConversationFolderName')->willReturn('Team A-tok');
		$this->talkConfig->method('getConversationSubfolderName')->willReturn('Alice-alice');

		return ['subfolder' => $subfolder, 'convFolder' => $convFolder, 'userFolder' => $userFolder];
	}

	public function testTeamConversationUsesTheTeamFolder(): void {
		['subfolder' => $teamSubfolder, 'convFolder' => $convFolder] = $this->mockTeamFolder();
		$draftFolder = $this->createStub(Folder::class);
		$convFolder->method('get')->with('Draft')->willReturn($draftFolder);
		// The team has access already
		$this->shareManager->expects($this->never())->method('createShare');

		$room = $this->makeTeamRoom();
		$subfolder = $this->service->getOrCreateSubfolder('alice', $room, false);

		$this->assertSame($teamSubfolder, $subfolder);
		$this->assertSame($draftFolder, $this->service->getOrCreateDraftFolderInHome('alice', $room, $subfolder));
	}

	public static function dataTeamFolderNotUsable(): array {
		return [
			'team without folder' => [false, '', true],
			'own folder with the same name' => [true, 'files/Team A', true],
			'read-only' => [true, '', false],
		];
	}

	#[DataProvider('dataTeamFolderNotUsable')]
	public function testTeamConversationFallsBackToTheHome(bool $exists, string $internalPath, bool $writable): void {
		['convFolder' => $convFolder] = $this->mockTeamFolder($exists, $internalPath, $writable);
		$homeSubfolder = $this->createStub(Folder::class);
		$convFolder->method('get')->with('Alice-alice')->willReturn($homeSubfolder);
		$this->shareManager->method('newShare')->willReturn($this->makeShareMock());
		$this->shareManager->expects($this->once())->method('createShare');

		$this->assertSame($homeSubfolder, $this->service->getOrCreateSubfolder('alice', $this->makeTeamRoom(), false));
	}

	public function testFileLargerThanTheTeamFolderSpaceIsNotMoved(): void {
		['subfolder' => $subfolder] = $this->mockTeamFolder(freeSpace: 100);
		$file = $this->createMock(Node::class);
		$file->method('getSize')->willReturn(101);
		$file->expects($this->never())->method('move');

		$this->expectException(NotEnoughSpaceException::class);
		$this->service->finalizeUploadedFile($subfolder, $file, 'photo.jpg');
	}

	public function testDeletedTeamAttachmentIsMovedToTheHomeOfTheAuthor(): void {
		['subfolder' => $subfolder, 'convFolder' => $convFolder, 'userFolder' => $userFolder] = $this->mockTeamFolder();
		$deletedFolder = $this->createMock(Folder::class);
		$deletedFolder->method('get')->willThrowException(new NotFoundException());
		$deletedFolder->method('getPath')->willReturn('/alice/files/Talk/Team A-tok/Deleted');
		$deletedFolder->method('getParent')->willReturn($convFolder);
		$convFolder->method('get')->with('Deleted')->willReturn($deletedFolder);

		$file = $this->createMock(Node::class);
		$file->method('getType')->willReturn(FileInfo::TYPE_FILE);
		$file->method('getParent')->willReturn($subfolder);
		$file->method('getName')->willReturn('photo.jpg');
		$userFolder->method('getFirstNodeById')->with(42)->willReturn($file);

		$file->expects($this->once())
			->method('move')
			->with('/alice/files/Talk/Team A-tok/Deleted/photo.jpg')
			->willReturn($file);

		$this->service->moveToDeletedFolder('alice', 'tok', 42);
	}
}
