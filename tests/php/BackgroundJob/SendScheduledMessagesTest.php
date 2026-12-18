<?php

declare(strict_types=1);
/**
 * SPDX-FileCopyrightText: 2026 Nextcloud GmbH and Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\Talk\Tests\php\BackgroundJob;

use OCA\Talk\BackgroundJob\SendScheduledMessages;
use OCA\Talk\Chat\ChatManager;
use OCA\Talk\Chat\MessageParser;
use OCA\Talk\Manager;
use OCA\Talk\Matrix\Service\SendException;
use OCA\Talk\Matrix\Service\SendService;
use OCA\Talk\Model\Attendee;
use OCA\Talk\Model\ScheduledMessage;
use OCA\Talk\Model\Thread;
use OCA\Talk\Participant;
use OCA\Talk\Room;
use OCA\Talk\Service\ParticipantService;
use OCA\Talk\Service\ScheduledMessageService;
use OCA\Talk\Service\ThreadService;
use OCA\Talk\Webinary;
use OCP\AppFramework\Http;
use OCP\AppFramework\Utility\ITimeFactory;
use OCP\Comments\IComment;
use OCP\IL10N;
use PHPUnit\Framework\MockObject\MockObject;
use Psr\Log\LoggerInterface;
use Test\TestCase;

class SendScheduledMessagesTest extends TestCase {
	private ScheduledMessageService&MockObject $scheduledMessageService;
	private ParticipantService&MockObject $participantService;
	private ChatManager&MockObject $chatManager;
	private SendService&MockObject $matrixSendService;
	private Room&MockObject $room;
	private Participant&MockObject $participant;
	private ScheduledMessage $message;
	private SendScheduledMessages $job;

	public function setUp(): void {
		parent::setUp();
		$this->scheduledMessageService = $this->createMock(ScheduledMessageService::class);
		$this->participantService = $this->createMock(ParticipantService::class);
		$this->chatManager = $this->createMock(ChatManager::class);
		$this->matrixSendService = $this->createMock(SendService::class);

		$this->room = $this->createMock(Room::class);
		$this->room->method('getId')->willReturn(23);
		$this->room->method('getType')->willReturn(Room::TYPE_GROUP);
		$this->room->method('getReadOnly')->willReturn(Room::READ_WRITE);
		$this->room->method('getLobbyState')->willReturn(Webinary::LOBBY_NONE);
		$manager = $this->createMock(Manager::class);
		$manager->method('getRoomById')->with(23)->willReturn($this->room);

		$this->participant = $this->createMock(Participant::class);
		$this->participant->method('getPermissions')->willReturn(Attendee::PERMISSIONS_CHAT);
		$this->participant->method('getAttendee')->willReturn(Attendee::fromRow(['actor_type' => Attendee::ACTOR_USERS, 'actor_id' => 'alice']));
		$this->participantService->method('getParticipantByActor')->with($this->room, Attendee::ACTOR_USERS, 'alice')->willReturn($this->participant);

		$this->message = new ScheduledMessage();
		$this->message->generateId();
		$this->message->setRoomId(23);
		$this->message->setActorType(Attendee::ACTOR_USERS);
		$this->message->setActorId('alice');
		$this->message->setMessage('Hello');
		$this->message->setMetaData([ScheduledMessage::METADATA_SILENT => true, ScheduledMessage::METADATA_THREAD_ID => Thread::THREAD_NONE, ScheduledMessage::METADATA_SEND_AT => null]);
		$this->scheduledMessageService->method('getDue')->willReturn([$this->message]);

		$timeFactory = $this->createMock(ITimeFactory::class);
		$timeFactory->method('getDateTime')->willReturn(new \DateTime('2026-12-16 12:00:00'));
		$this->job = new SendScheduledMessages(
			$timeFactory,
			$this->scheduledMessageService,
			$this->participantService,
			$manager,
			$this->chatManager,
			$this->createMock(MessageParser::class),
			$this->createMock(ThreadService::class),
			$this->matrixSendService,
			$this->createMock(IL10N::class),
			$this->createMock(LoggerInterface::class),
		);
	}

	public function testMessageToMatrixConversationIsSentToTheMatrixRoom(): void {
		$this->room->method('getObjectType')->willReturn(Room::OBJECT_TYPE_MATRIX);
		$this->matrixSendService->expects(self::once())
			->method('sendMessage')
			->with($this->room, $this->participant, 'Hello', null, '', true, Thread::THREAD_NONE, '')
			->willReturn($this->createMock(IComment::class));
		$this->chatManager->expects(self::never())->method('sendMessage');
		$this->scheduledMessageService->expects(self::once())->method('deleteMessage')->with($this->room, $this->message->getId(), Attendee::ACTOR_USERS, 'alice');
		$this->scheduledMessageService->expects(self::never())->method('markAsFailed');

		self::invokePrivate($this->job, 'run', [null]);
	}

	public function testMessageRejectedByTheMatrixRoomFails(): void {
		$this->room->method('getObjectType')->willReturn(Room::OBJECT_TYPE_MATRIX);
		$this->matrixSendService->method('sendMessage')->willThrowException(new SendException('matrix', Http::STATUS_BAD_GATEWAY));
		$this->scheduledMessageService->expects(self::once())->method('markAsFailed')->with($this->message);
		$this->scheduledMessageService->expects(self::never())->method('deleteMessage');
		$this->participantService->expects(self::once())->method('setHasScheduledMessages')->with($this->participant, Participant::ERROR_SCHEDULED_MESSAGE);

		self::invokePrivate($this->job, 'run', [null]);
	}

	public function testMessageToOtherConversationIsPosted(): void {
		$this->room->method('getObjectType')->willReturn('');
		$this->chatManager->expects(self::once())
			->method('sendMessage')
			->with($this->room, $this->participant, Attendee::ACTOR_USERS, 'alice', 'Hello')
			->willReturn($this->createMock(IComment::class));
		$this->matrixSendService->expects(self::never())->method('sendMessage');

		self::invokePrivate($this->job, 'run', [null]);
	}
}
