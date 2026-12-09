<?php

declare(strict_types=1);
/**
 * SPDX-FileCopyrightText: 2022 Nextcloud GmbH and Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\Talk\Service;

/**
 * Overwrite is_uploaded_file in the OCA\Talk\Service namespace
 * to allow proper unit testing of the postAvatar call.
 */
function is_uploaded_file($filename) {
	return file_exists($filename);
}

namespace OCA\Talk\Tests\php\Service;

use OCA\Talk\Chat\ChatManager;
use OCA\Talk\Config;
use OCA\Talk\Manager;
use OCA\Talk\Model\Attendee;
use OCA\Talk\Participant;
use OCA\Talk\Recording\BackendNotifier;
use OCA\Talk\Room;
use OCA\Talk\Service\ParticipantService;
use OCA\Talk\Service\RecordingService;
use OCA\Talk\Service\RoomService;
use OCP\AppFramework\Services\IAppConfig;
use OCP\AppFramework\Utility\ITimeFactory;
use OCP\Config\IUserConfig;
use OCP\Constants;
use OCP\EventDispatcher\IEventDispatcher;
use OCP\Files\File;
use OCP\Files\Folder;
use OCP\Files\IMimeTypeDetector;
use OCP\Files\IRootFolder;
use OCP\Files\IUserFolder;
use OCP\Files\NotFoundException;
use OCP\IUserManager;
use OCP\L10N\IFactory;
use OCP\Log\Audit\CriticalActionPerformedEvent;
use OCP\Notification\IManager;
use OCP\Notification\INotification;
use OCP\Security\ISecureRandom;
use OCP\Share\Exceptions\ShareNotFound;
use OCP\Share\IManager as ShareManager;
use OCP\Share\IShare;
use OCP\SystemTag\ISystemTagObjectMapper;
use OCP\TaskProcessing\Exception\NotFoundException as TaskNotFoundException;
use OCP\TaskProcessing\IManager as ITaskProcessingManager;
use OCP\TaskProcessing\Task;
use OCP\TaskProcessing\TaskTypes\TextToText;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\MockObject\MockObject;
use Psr\Log\LoggerInterface;
use Test\TestCase;

class RecordingServiceTest extends TestCase {
	private IMimeTypeDetector $mimeTypeDetector;
	protected ParticipantService&MockObject $participantService;
	protected IRootFolder&MockObject $rootFolder;
	protected Config&MockObject $config;
	protected IAppConfig&MockObject $appConfig;
	protected IUserConfig&MockObject $userConfig;
	protected IManager&MockObject $notificationManager;
	protected Manager&MockObject $roomManager;
	protected ITimeFactory&MockObject $timeFactory;
	protected RoomService&MockObject $roomService;
	protected ShareManager&MockObject $shareManager;
	protected ChatManager&MockObject $chatManager;
	protected LoggerInterface&MockObject $logger;
	protected BackendNotifier&MockObject $backendNotifier;
	protected ITaskProcessingManager&MockObject $taskProcessingManager;
	protected ISystemTagObjectMapper&MockObject $systemTagMapper;
	protected IFactory&MockObject $l10nFactory;
	protected IUserManager&MockObject $userManager;
	protected IEventDispatcher&MockObject $eventDispatcher;
	protected ISecureRandom&MockObject $secureRandom;
	protected RecordingService $recordingService;

	public function setUp(): void {
		parent::setUp();

		$this->mimeTypeDetector = \OCP\Server::get(IMimeTypeDetector::class);
		$this->participantService = $this->createMock(ParticipantService::class);
		$this->rootFolder = $this->createMock(IRootFolder::class);
		$this->notificationManager = $this->createMock(IManager::class);
		$this->roomManager = $this->createMock(Manager::class);
		$this->timeFactory = $this->createMock(ITimeFactory::class);
		$this->config = $this->createMock(Config::class);
		$this->appConfig = $this->createMock(IAppConfig::class);
		$this->userConfig = $this->createMock(IUserConfig::class);
		$this->roomService = $this->createMock(RoomService::class);
		$this->shareManager = $this->createMock(ShareManager::class);
		$this->chatManager = $this->createMock(ChatManager::class);
		$this->logger = $this->createMock(LoggerInterface::class);
		$this->backendNotifier = $this->createMock(BackendNotifier::class);
		$this->taskProcessingManager = $this->createMock(ITaskProcessingManager::class);
		$this->systemTagMapper = $this->createMock(ISystemTagObjectMapper::class);
		$this->l10nFactory = $this->createMock(IFactory::class);
		$this->userManager = $this->createMock(IUserManager::class);
		$this->eventDispatcher = $this->createMock(IEventDispatcher::class);
		$this->secureRandom = $this->createMock(ISecureRandom::class);

		$this->recordingService = new RecordingService(
			$this->mimeTypeDetector,
			$this->participantService,
			$this->rootFolder,
			$this->notificationManager,
			$this->roomManager,
			$this->timeFactory,
			$this->config,
			$this->appConfig,
			$this->userConfig,
			$this->roomService,
			$this->shareManager,
			$this->chatManager,
			$this->logger,
			$this->backendNotifier,
			$this->taskProcessingManager,
			$this->systemTagMapper,
			$this->l10nFactory,
			$this->userManager,
			$this->eventDispatcher,
			$this->secureRandom,
		);
	}

	public static function dataValidateFileFormat(): array {
		return [
			# file_invalid_path
			['', '', 'file_invalid_path'],
			# file_mimetype
			['', realpath(__DIR__ . '/../../../img/app.svg'), 'file_mimetype'],
			['name.ogg', realpath(__DIR__ . '/../../../img/app.svg'), 'file_mimetype'],
			# file_extension
			['', realpath(__DIR__ . '/../../../img/join_call.ogg'), 'file_extension'],
			['name', realpath(__DIR__ . '/../../../img/join_call.ogg'), 'file_extension'],
			['name.mp3', realpath(__DIR__ . '/../../../img/join_call.ogg'), 'file_extension'],
			# Success
			['name.ogg', realpath(__DIR__ . '/../../../img/join_call.ogg'), ''],
		];
	}

	#[DataProvider('dataValidateFileFormat')]
	public function testValidateFileFormat(string $fileName, string $fileRealPath, string $exceptionMessage): void {
		if ($exceptionMessage) {
			$this->expectExceptionMessage($exceptionMessage);
		} else {
			$this->expectNotToPerformAssertions();
		}
		$this->recordingService->validateFileFormat($fileName, $fileRealPath);
	}

	public static function dataGetResourceFromFileArray(): array {
		$fileWithContent = tempnam(sys_get_temp_dir(), 'txt');
		file_put_contents($fileWithContent, 'bla');
		return [
			[['error' => 1, 'tmp_name' => ''], '', 'invalid_file'],
			[['error' => 1, 'tmp_name' => 'a'], '', 'invalid_file'],
			# Empty file
			[['error' => 0, 'tmp_name' => tempnam(sys_get_temp_dir(), 'txt')], '', 'empty_file'],
			# file with content
			[['error' => 0, 'tmp_name' => $fileWithContent], 'bla', ''],
		];
	}

	#[DataProvider('dataGetResourceFromFileArray')]
	public function testGetResourceFromFileArray(array $file, string $expected, string $exceptionMessage): void {
		if ($exceptionMessage) {
			$this->expectExceptionMessage($exceptionMessage);
		}

		$room = $this->createStub(Room::class);
		$attendee = Attendee::fromRow([
			'actor_type' => Attendee::ACTOR_USERS,
			'actor_id' => 'participant1',
		]);
		$participant = new Participant($room, $attendee, null);

		$actual = stream_get_contents($this->recordingService->getResourceFromFileArray($file, $room, $participant));
		$this->assertEquals($expected, $actual);
	}

	protected function createRoom(string $token = 'token123'): Room&MockObject {
		$room = $this->createMock(Room::class);
		$room->method('getToken')->willReturn($token);
		return $room;
	}

	protected function createParticipant(Room $room, string $actorId = 'user1'): Participant {
		$attendee = Attendee::fromRow([
			'actor_type' => Attendee::ACTOR_USERS,
			'actor_id' => $actorId,
		]);
		return new Participant($room, $attendee, null);
	}

	public function testStartThrowsForClassifiedRoom(): void {
		$room = $this->createRoom();
		$room->method('isClassified')->willReturn(true);
		$participant = $this->createParticipant($room);

		$this->expectException(\InvalidArgumentException::class);
		$this->expectExceptionMessage('classified');

		$this->recordingService->start($room, Room::RECORDING_VIDEO, 'user1', $participant);
	}

	protected function mockRecordingFolder(string $owner, string $token): Folder&MockObject {
		$userFolder = $this->createMock(IUserFolder::class);
		$this->rootFolder->method('getUserFolder')->with($owner)->willReturn($userFolder);
		$this->config->method('getRecordingFolder')->with($owner)->willReturn('/Talk');

		$rootRecordingFolder = $this->createMock(Folder::class);
		$userFolder->method('get')->with('/Talk')->willReturn($rootRecordingFolder);
		$rootRecordingFolder->method('isShared')->willReturn(false);

		$recordingFolder = $this->createMock(Folder::class);
		$rootRecordingFolder->method('get')->with($token)->willReturn($recordingFolder);

		return $recordingFolder;
	}

	protected function mockNotification(): void {
		$notification = $this->createMock(INotification::class);
		$notification->method('setApp')->willReturnSelf();
		$notification->method('setDateTime')->willReturnSelf();
		$notification->method('setObject')->willReturnSelf();
		$notification->method('setUser')->willReturnSelf();
		$notification->method('setSubject')->willReturnSelf();
		$this->notificationManager->method('createNotification')->willReturn($notification);
		$this->timeFactory->method('getDateTime')->willReturnCallback(fn () => new \DateTime());
	}

	public function testRequestUpload(): void {
		$owner = 'user1';
		$room = $this->createRoom();
		$participant = $this->createParticipant($room, $owner);
		$this->participantService->method('getParticipant')
			->with($room, $owner)
			->willReturn($participant);

		$recordingFolder = $this->mockRecordingFolder($owner, 'token123');

		$this->shareManager->method('shareApiAllowLinks')->willReturn(true);
		$this->shareManager->method('shareApiLinkAllowPublicUpload')->willReturn(true);

		$this->secureRandom->method('generate')->willReturn('s3cr3tp4ssw0rd');
		$this->timeFactory->method('getDateTime')->willReturnCallback(fn () => new \DateTime());

		$share = $this->createMock(IShare::class);
		$share->expects($this->once())->method('setNode')->with($recordingFolder);
		$share->expects($this->once())->method('setShareType')->with(IShare::TYPE_LINK);
		$share->expects($this->once())->method('setPermissions')->with(Constants::PERMISSION_CREATE);
		$share->expects($this->once())->method('setPassword')->with('s3cr3tp4ssw0rd');
		$share->method('getToken')->willReturn('shareToken');
		$this->shareManager->method('newShare')->willReturn($share);
		$this->shareManager->expects($this->once())->method('createShare')->with($share)->willReturn($share);

		$this->appConfig->expects($this->once())
			->method('setAppValueString')
			->with(RecordingService::APPCONFIG_UPLOAD_PREFIX . sha1('token123/recording.mp4'), 'shareToken', true, true);

		// The active-recording marker is cleared once the upload share is created,
		// so a new recording can start while this one is still being uploaded.
		$this->appConfig->expects($this->once())
			->method('deleteAppValue')
			->with(RecordingService::APPCONFIG_PREFIX . 'token123');

		$result = $this->recordingService->requestUpload($room, $owner, 'recording.mp4');

		$this->assertSame([
			'token' => 'shareToken',
			'password' => 's3cr3tp4ssw0rd',
			'fileName' => 'recording.mp4',
		], $result);
	}

	public function testRequestUploadSharingDisabled(): void {
		$owner = 'user1';
		$room = $this->createRoom();
		$participant = $this->createParticipant($room, $owner);
		$this->participantService->method('getParticipant')
			->with($room, $owner)
			->willReturn($participant);

		$this->shareManager->method('shareApiAllowLinks')->willReturn(true);
		$this->shareManager->method('shareApiLinkAllowPublicUpload')->willReturn(false);
		$this->shareManager->expects($this->never())->method('createShare');

		$this->expectExceptionMessage('sharing_disabled');
		$this->recordingService->requestUpload($room, $owner, 'recording.mp4');
	}

	public function testRequestUploadInvalidExtension(): void {
		$owner = 'user1';
		$room = $this->createRoom();
		$participant = $this->createParticipant($room, $owner);
		$this->participantService->method('getParticipant')
			->with($room, $owner)
			->willReturn($participant);

		$this->shareManager->expects($this->never())->method('createShare');

		$this->expectExceptionMessage('file_extension');
		$this->recordingService->requestUpload($room, $owner, 'recording.exe');
	}

	public function testFinishUpload(): void {
		$owner = 'user1';
		$room = $this->createRoom();
		$participant = $this->createParticipant($room, $owner);
		$this->participantService->method('getParticipant')
			->with($room, $owner)
			->willReturn($participant);

		$recordingFolder = $this->mockRecordingFolder($owner, 'token123');

		$file = $this->createMock(File::class);
		$file->method('getName')->willReturn('name.ogg');
		$file->method('getMimeType')->willReturn('audio/ogg');
		$file->method('getSize')->willReturn(1024);
		$file->method('getId')->willReturn(42);
		$recordingFolder->method('get')->with('name.ogg')->willReturn($file);

		$this->mockNotification();
		// Disable both AI tasks to keep the finalize path simple
		$this->appConfig->method('getAppValueBool')->willReturnCallback(
			fn (string $key, bool $default = false) => $key === 'call_recording_summary'
		);

		// Cleanup of the temporary share
		$this->appConfig->method('getAppValueString')->willReturn('shareToken');
		$share = $this->createStub(IShare::class);
		$this->shareManager->method('getShareByToken')->with('shareToken')->willReturn($share);
		$this->shareManager->expects($this->once())->method('deleteShare')->with($share);
		// Only the temporary upload share's tracking value is cleared here; the
		// active-recording marker was already removed in requestUpload().
		$this->appConfig->expects($this->once())->method('deleteAppValue')
			->with(RecordingService::APPCONFIG_UPLOAD_PREFIX . sha1('token123/name.ogg'));

		$this->notificationManager->expects($this->once())->method('notify');

		$auditEvents = [];
		$this->eventDispatcher->method('dispatchTyped')
			->willReturnCallback(function (object $event) use (&$auditEvents): void {
				if ($event instanceof CriticalActionPerformedEvent) {
					$auditEvents[] = $event;
				}
			});

		$this->recordingService->finishUpload($room, $owner, 'name.ogg');

		$this->assertCount(1, $auditEvents);
		$this->assertSame('spreed.recording.stored', $auditEvents[0]->getOperation());
		$this->assertSame(['token' => 'token123', 'fileId' => 42, 'owner' => 'user1'], $auditEvents[0]->getParameters());
	}

	public function testFinishUploadMissingFile(): void {
		$owner = 'user1';
		$room = $this->createRoom();
		$participant = $this->createParticipant($room, $owner);
		$this->participantService->method('getParticipant')
			->with($room, $owner)
			->willReturn($participant);

		$recordingFolder = $this->mockRecordingFolder($owner, 'token123');
		$recordingFolder->method('get')->with('name.ogg')->willThrowException(new NotFoundException());

		$this->appConfig->method('getAppValueString')->willReturn('');

		$this->expectExceptionMessage('invalid_file');
		$this->recordingService->finishUpload($room, $owner, 'name.ogg');
	}

	public function testFinishUploadEmptyFile(): void {
		$owner = 'user1';
		$room = $this->createRoom();
		$participant = $this->createParticipant($room, $owner);
		$this->participantService->method('getParticipant')
			->with($room, $owner)
			->willReturn($participant);

		$recordingFolder = $this->mockRecordingFolder($owner, 'token123');

		$file = $this->createMock(File::class);
		$file->method('getSize')->willReturn(0);
		$file->expects($this->once())->method('delete');
		$recordingFolder->method('get')->with('name.ogg')->willReturn($file);

		$this->appConfig->method('getAppValueString')->willReturn('');

		$this->expectExceptionMessage('empty_file');
		$this->recordingService->finishUpload($room, $owner, 'name.ogg');
	}

	public function testFinishUploadInvalidFormat(): void {
		$owner = 'user1';
		$room = $this->createRoom();
		$participant = $this->createParticipant($room, $owner);
		$this->participantService->method('getParticipant')
			->with($room, $owner)
			->willReturn($participant);

		$recordingFolder = $this->mockRecordingFolder($owner, 'token123');

		$file = $this->createMock(File::class);
		$file->method('getName')->willReturn('name.ogg');
		$file->method('getMimeType')->willReturn('image/svg+xml');
		$file->method('getSize')->willReturn(1024);
		$file->expects($this->once())->method('delete');
		$recordingFolder->method('get')->with('name.ogg')->willReturn($file);

		$this->appConfig->method('getAppValueString')->willReturn('shareToken');
		$share = $this->createStub(IShare::class);
		$this->shareManager->method('getShareByToken')->willReturn($share);
		$this->shareManager->expects($this->once())->method('deleteShare')->with($share);

		$this->expectExceptionMessage('file_mimetype');
		$this->recordingService->finishUpload($room, $owner, 'name.ogg');
	}

	public function testStoreTranscriptWithCustomPrompt(): void {
		$owner = 'user1';
		$roomToken = 'token123';
		$recordingFileId = 42;
		$output = 'This is the transcript contents.';
		$aiTask = 'transcript';
		$customPrompt = 'Summarize this transcript:';

		$userFolder = $this->createMock(IUserFolder::class);
		$this->rootFolder->method('getUserFolder')->with($owner)->willReturn($userFolder);
		$recordingFolder = $this->createMock(Folder::class);
		$recordingFolder->method('getName')->willReturn($roomToken);
		$recording = $this->createMock(File::class);
		$recording->method('getName')->willReturn('recording.ogg');
		$recording->method('getParent')->willReturn($recordingFolder);
		$recording->method('getMTime')->willReturn(1_000_000);
		$userFolder->method('getById')->with($recordingFileId)->willReturn([$recording]);

		$room = $this->createRoom($roomToken);
		$participant = $this->createParticipant($room, $owner);
		$this->roomManager->method('getRoomForUserByToken')->with($roomToken, $owner)->willReturn($room);
		$this->participantService->method('getParticipant')->with($room, $owner)->willReturn($participant);
		$this->participantService->method('getParticipantsJoinedCurrentCall')->with($room, 1_000_000 - 6 * 3600)->willReturn(array_map(
			fn (array $row): Participant => new Participant($room, Attendee::fromRow($row), null),
			[
				['display_name' => 'Alice', 'permissions' => Attendee::PERMISSIONS_CUSTOM | Attendee::PERMISSIONS_PUBLISH_AUDIO],
				['display_name' => '', 'permissions' => Attendee::PERMISSIONS_CUSTOM | Attendee::PERMISSIONS_PUBLISH_AUDIO],
				['display_name' => 'Listener', 'permissions' => Attendee::PERMISSIONS_CUSTOM | Attendee::PERMISSIONS_CALL_JOIN],
				['display_name' => 'Bob', 'permissions' => Attendee::PERMISSIONS_CUSTOM | Attendee::PERMISSIONS_PUBLISH_AUDIO],
				['display_name' => 'Alice', 'permissions' => Attendee::PERMISSIONS_CUSTOM | Attendee::PERMISSIONS_PUBLISH_AUDIO],
			],
		));

		$this->appConfig->method('getAppValueBool')
			->willReturnCallback(
				fn (string $key, bool $default = false): bool => $key === Config::CALL_RECORDING_SUMMARY
			);

		$this->appConfig->method('getAppValueString')
			->willReturnCallback(
				fn (string $key, string $default = ''): string => $key === Config::CALL_RECORDING_SUMMARY_PROMPT ? $customPrompt : $default
			);

		$this->taskProcessingManager->method('getAvailableTaskTypeIds')->willReturn([TextToText::ID]);

		$this->taskProcessingManager->expects($this->once())->method('scheduleTask')
			->with($this->callback(
				function (Task $task) use ($customPrompt, $output): bool {
					if ($task->getTaskTypeId() !== TextToText::ID) {
						return false;
					}

					return $task->getInput() === [
						'input' => $customPrompt . "\n\nPossible speakers in the transcript: Alice, Bob\n\n" . $output,
					];
				}
			));

		$this->recordingService->storeTranscript(
			$owner,
			$roomToken,
			$recordingFileId,
			$output,
			$aiTask,
		);
	}

	public function testGetRecordingUploadOwnerReturnsShareOwner(): void {
		$this->appConfig->method('getAppValueString')
			->with(RecordingService::APPCONFIG_UPLOAD_PREFIX . sha1('token123/name.ogg'), '', true)
			->willReturn('shareToken');

		$share = $this->createStub(IShare::class);
		$share->method('getShareOwner')->willReturn('user1');
		$this->shareManager->method('getShareByToken')->with('shareToken')->willReturn($share);

		$this->assertSame('user1', $this->recordingService->getRecordingUploadOwner('token123', 'name.ogg'));
	}

	public function testGetRecordingUploadOwnerReturnsNullWithoutPendingUpload(): void {
		$this->appConfig->method('getAppValueString')->willReturn('');
		$this->shareManager->expects($this->never())->method('getShareByToken');

		$this->assertNull($this->recordingService->getRecordingUploadOwner('token123', 'name.ogg'));
	}

	public function testGetRecordingUploadOwnerReturnsNullWhenShareIsGone(): void {
		$this->appConfig->method('getAppValueString')->willReturn('shareToken');
		$this->shareManager->method('getShareByToken')->willThrowException(new ShareNotFound());

		$this->assertNull($this->recordingService->getRecordingUploadOwner('token123', 'name.ogg'));
	}

	public function testGetRecordingUploadOwnerWithLongRoomToken(): void {
		$roomToken = str_repeat('a', 30);
		$this->appConfig->method('getAppValueString')
			->willReturnCallback(function (string $key) use ($roomToken): string {
				$this->assertSame(RecordingService::APPCONFIG_UPLOAD_PREFIX . sha1($roomToken . '/name.ogg'), $key);
				$this->assertLessThanOrEqual(64, strlen($key));
				return 'shareToken';
			});

		$share = $this->createStub(IShare::class);
		$share->method('getShareOwner')->willReturn('user1');
		$this->shareManager->method('getShareByToken')->with('shareToken')->willReturn($share);

		$this->assertSame('user1', $this->recordingService->getRecordingUploadOwner($roomToken, 'name.ogg'));
	}

	public static function dataRetryTask(): array {
		return [
			['call/transcription/token123', 'call/transcription/token123/retry'],
			['call/transcription/token123/retry', 'call/transcription/token123/retry'],
		];
	}

	#[DataProvider('dataRetryTask')]
	public function testRetryTask(string $customId, string $expectedCustomId): void {
		$task = new Task('type', ['input' => 42], 'spreed', 'user1', $customId);

		$this->taskProcessingManager->expects($this->once())
			->method('scheduleTask')
			->with($this->callback(fn (Task $retry): bool => $retry->getCustomId() === $expectedCustomId
				&& $retry->getInput() === ['input' => 42]
				&& $retry->getUserId() === 'user1'
				&& $retry->getTaskTypeId() === 'type'));

		$this->assertTrue($this->recordingService->retryTask($task));
	}

	public static function dataRetryFailedTask(): array {
		return [
			'transcript' => ['call/transcription/token123', 'spreed', 'user1', Task::STATUS_FAILED, 'transcript_failed'],
			'transcript retried' => ['call/transcription/token123/retry', 'spreed', 'user1', Task::STATUS_FAILED, 'transcript_failed'],
			'summary' => ['call/summary/token123/42/retry', 'spreed', 'user1', Task::STATUS_FAILED, 'summary_failed'],
			'other token prefix' => ['call/transcription/token1234', 'spreed', 'user1', Task::STATUS_FAILED, null],
			'other room' => ['call/summary/token456/42', 'spreed', 'user1', Task::STATUS_FAILED, null],
			'other app' => ['call/transcription/token123', 'assistant', 'user1', Task::STATUS_FAILED, null],
			'other user' => ['call/transcription/token123', 'spreed', 'user2', Task::STATUS_FAILED, null],
			'not failed' => ['call/transcription/token123', 'spreed', 'user1', Task::STATUS_SUCCESSFUL, null],
		];
	}

	#[DataProvider('dataRetryFailedTask')]
	public function testRetryFailedTask(string $customId, string $appId, string $userId, int $status, ?string $dismissedSubject): void {
		$room = $this->createRoom();
		$participant = $this->createParticipant($room);

		$task = new Task('type', ['input' => 42], $appId, $userId, $customId);
		$task->setStatus($status);
		$this->taskProcessingManager->method('getTask')->with(7)->willReturn($task);

		if ($dismissedSubject === null) {
			$this->taskProcessingManager->expects($this->never())->method('scheduleTask');
			$this->notificationManager->expects($this->never())->method('markProcessed');
			$this->expectExceptionMessage('task');
		} else {
			$notification = $this->createMock(INotification::class);
			$notification->method('setApp')->willReturnSelf();
			$notification->method('setObject')->willReturnSelf();
			$notification->method('setDateTime')->willReturnSelf();
			$notification->method('setUser')->willReturnSelf();
			$notification->expects($this->once())->method('setSubject')->with($dismissedSubject)->willReturnSelf();
			$this->notificationManager->method('createNotification')->willReturn($notification);
			$this->timeFactory->method('getDateTime')->willReturn(new \DateTime('@1234'));

			$this->taskProcessingManager->expects($this->once())->method('scheduleTask');
			$this->notificationManager->expects($this->once())->method('markProcessed')->with($notification);
		}

		$this->recordingService->retryFailedTask($room, $participant, 7, 1234);
	}

	public function testRetryFailedTaskNotFound(): void {
		$room = $this->createRoom();
		$participant = $this->createParticipant($room);

		$this->taskProcessingManager->method('getTask')->willThrowException(new TaskNotFoundException());
		$this->taskProcessingManager->expects($this->never())->method('scheduleTask');

		$this->expectExceptionMessage('task');
		$this->recordingService->retryFailedTask($room, $participant, 7, 1234);
	}
}
