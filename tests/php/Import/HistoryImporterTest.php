<?php

declare(strict_types=1);
/**
 * SPDX-FileCopyrightText: 2026 Nextcloud GmbH and Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\Talk\Tests\php\Import;

use OCA\Files_Sharing\Event\UserShareAccessUpdatedEvent;
use OCA\Talk\BackgroundJob\ExpireObjectRooms;
use OCA\Talk\BackgroundJob\RemoveEmptyRooms;
use OCA\Talk\Chat\ChatManager;
use OCA\Talk\Chat\CommentsManager;
use OCA\Talk\Chat\ReactionManager;
use OCA\Talk\Events\AAttendeeRemovedEvent;
use OCA\Talk\Exceptions\ParticipantNotFoundException;
use OCA\Talk\Import\CanonicalForm;
use OCA\Talk\Import\HistoryImporter;
use OCA\Talk\Import\ImportedShares;
use OCA\Talk\Import\ImportException;
use OCA\Talk\Import\ImportMessage;
use OCA\Talk\Import\ImportMessageStat;
use OCA\Talk\Import\ImportParticipant;
use OCA\Talk\Import\ImportReaction;
use OCA\Talk\Import\ImportRef;
use OCA\Talk\Import\ImportRefMapper;
use OCA\Talk\Import\ImportResult;
use OCA\Talk\Manager;
use OCA\Talk\Model\Attachment;
use OCA\Talk\Model\Attendee;
use OCA\Talk\Model\AttendeeMapper;
use OCA\Talk\Model\Message;
use OCA\Talk\Notification\Notifier;
use OCA\Talk\Participant;
use OCA\Talk\Room;
use OCA\Talk\Service\BanService;
use OCA\Talk\Service\ParticipantService;
use OCA\Talk\Service\RoomFormatter;
use OCA\Talk\Service\ThreadService;
use OCA\Talk\Share\RoomShareProvider;
use OCP\Collaboration\Reference\IReferenceManager;
use OCP\Constants;
use OCP\EventDispatcher\IEventDispatcher;
use OCP\Files\IRootFolder;
use OCP\IURLGenerator;
use OCP\IUserManager;
use OCP\Notification\IManager as INotificationManager;
use OCP\Server;
use OCP\Share\Exceptions\GenericShareException;
use OCP\Share\IManager as IShareManager;
use OCP\Share\IShare;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Group;

#[Group('DB')]
class HistoryImporterTest extends ImportTestCase {
	private CommentsManager $comments;

	protected function setUp(): void {
		parent::setUp();
		$this->comments = Server::get(CommentsManager::class);
	}

	public function testEnsureConversationIsFoundAgainAndQuiet(): void {
		$service = $this->createUser('service');
		$this->startRecordingEvents();
		$sideEffects = $this->countSideEffects();

		$room = $this->createGroupRoom($service);
		$again = $this->importer->ensureConversation(self::APP, $this->prefix . '/room', Room::TYPE_GROUP, 'Other name', '',
			new \DateTimeImmutable(), false, '', '', $service);

		$this->assertSame($room->getToken(), $again->getToken());
		$this->assertSame('Imported channel', $again->getName());
		$this->assertSame('2024-01-01T08:00:00+00:00', $room->getLastActivity()?->format(\DATE_ATOM));
		$this->assertSame($room->getToken(), $this->importer->findConversation(self::APP, $this->prefix . '/room')?->getToken());
		$this->assertNull($this->importer->findConversation(self::APP, $this->prefix . '/other'));
		$this->assertSame($room->getId(), $this->importer->getConversation(self::APP, $room->getToken())->getId());

		$owner = $this->participant($room, $service);
		$this->assertSame(Participant::OWNER, $owner->getAttendee()->getParticipantType());
		$this->assertSame(0, $this->countComments($room), 'no "conversation created" message');
		$this->assertSame([], $this->recordedEvents);
		$this->assertSame($sideEffects, $this->countSideEffects());
	}

	public function testReadOnlyAndObjectLink(): void {
		$service = $this->createUser('service');
		// Exchange UIDs are longer than the 64 characters of the object ID
		$uid = '040000008200E00074C5B7101A82E00800000000' . str_repeat('A1B2C3D4', 12) . '#1';
		$room = $this->importer->ensureConversation(self::APP, $this->prefix . '/meeting', Room::TYPE_GROUP, 'Weekly', 'Notes',
			new \DateTimeImmutable('2024-01-01T08:00:00Z'), true, Room::OBJECT_TYPE_EVENT, $uid, $service);
		$this->rooms[] = $room;

		$this->assertSame(Room::READ_ONLY, $room->getReadOnly());
		$this->assertSame(Room::OBJECT_TYPE_EVENT, $room->getObjectType());
		$this->assertSame(hash('sha256', $uid), $room->getObjectId());
		$this->assertSame($room->getId(), Server::get(Manager::class)->getRoomByObject(Room::OBJECT_TYPE_EVENT, hash('sha256', $uid))->getId());
		$this->assertSame('Notes', $room->getDescription());
	}

	public static function dataInvalidConversation(): array {
		return [
			'public' => [Room::TYPE_PUBLIC, 'Name', '', '', ImportException::CODE_INVALID],
			'empty name' => [Room::TYPE_GROUP, ' ', '', '', ImportException::CODE_INVALID],
			'event without uid' => [Room::TYPE_GROUP, 'Name', Room::OBJECT_TYPE_EVENT, '', ImportException::CODE_INVALID],
			'event uid too long' => [Room::TYPE_GROUP, 'Name', Room::OBJECT_TYPE_EVENT, str_repeat('x', 1025), ImportException::CODE_INVALID],
			'file without id' => [Room::TYPE_GROUP, 'Name', Room::OBJECT_TYPE_FILE, 'abc', ImportException::CODE_INVALID],
			'phone' => [Room::TYPE_GROUP, 'Name', Room::OBJECT_TYPE_PHONE_PERSIST, '123', ImportException::CODE_INVALID],
			'one-to-one name' => [Room::TYPE_ONE_TO_ONE, 'Name', '', '', ImportException::CODE_INVALID],
			'name not UTF-8' => [Room::TYPE_GROUP, "Name\xff", '', '', ImportException::CODE_INVALID],
			'name with NUL' => [Room::TYPE_GROUP, "Na\0me", '', '', ImportException::CODE_INVALID],
			'description not UTF-8' => [Room::TYPE_GROUP, 'Name', '', '', ImportException::CODE_INVALID, "Text\xff"],
			'description with NUL' => [Room::TYPE_GROUP, 'Name', '', '', ImportException::CODE_INVALID, "Te\0xt"],
		];
	}

	#[DataProvider('dataInvalidConversation')]
	public function testInvalidConversation(int $type, string $name, string $objectType, string $objectId, string $code, string $description = ''): void {
		$service = $this->createUser('service');
		try {
			$this->importer->ensureConversation(self::APP, $this->prefix . '/bad', $type, $name, $description, new \DateTimeImmutable(), false, $objectType, $objectId, $service);
			$this->fail('Expected an ImportException');
		} catch (ImportException $e) {
			$this->assertSame($code, $e->getImportCode());
		}
		$this->assertNull($this->importer->findConversation(self::APP, $this->prefix . '/bad'));
	}

	public function testRefusesConversationsOfOthers(): void {
		$service = $this->createUser('service');
		$room = Server::get(Manager::class)->createRoom(Room::TYPE_GROUP, 'Live');
		$this->rooms[] = $room;

		$this->expectException(ImportException::class);
		$this->importer->importMessages(self::APP, $room, [$this->text('m1', $this->user($service), '2024-01-01T09:00:00Z', 'Hi')]);
	}

	public function testRefusesConversationsOfAnotherApp(): void {
		$service = $this->createUser('service');
		$room = $this->createGroupRoom($service);

		try {
			$this->importer->getConversation('otherapp', $room->getToken());
			$this->fail('Expected an ImportException');
		} catch (ImportException $e) {
			$this->assertSame(ImportException::CODE_NOT_IMPORTED, $e->getImportCode());
		}
	}

	public function testOneToOneConversation(): void {
		$alice = $this->createUser('alice');
		$bob = $this->createUser('bob');
		$service = $this->createUser('service');
		$name = json_encode([$bob, $alice]);

		$room = $this->importer->ensureConversation(self::APP, $this->prefix . '/dm', Room::TYPE_ONE_TO_ONE, $name, '',
			new \DateTimeImmutable('2024-01-01T08:00:00Z'), false, '', '', $service);
		$this->rooms[] = $room;
		$this->assertSame(Room::TYPE_ONE_TO_ONE, $room->getType());
		$this->assertSame(json_encode([$alice, $bob]), $room->getName());
		$this->assertSame([], Server::get(\OCA\Talk\Service\ParticipantService::class)->getParticipantUserIds($room), 'nobody until the participants are set');

		$results = $this->importer->setParticipants(self::APP, $room, [new ImportParticipant($alice), new ImportParticipant($bob)]);
		$this->assertSame([ImportResult::STATUS_OK, ImportResult::STATUS_OK], array_map(static fn (ImportResult $r): string => $r->status, $results));
		$this->assertSame(Participant::OWNER, $this->participant($room, $bob)->getAttendee()->getParticipantType());

		try {
			$this->importer->setParticipants(self::APP, $room, [new ImportParticipant($alice)]);
			$this->fail('Expected an ImportException');
		} catch (ImportException $e) {
			$this->assertSame(ImportException::CODE_INVALID, $e->getImportCode());
		}

		// A live one-to-one conversation of two other users blocks an import of theirs
		$carol = $this->createUser('carol');
		$live = Server::get(Manager::class)->createRoom(Room::TYPE_ONE_TO_ONE, json_encode([$alice, $carol]));
		$this->rooms[] = $live;
		try {
			$this->importer->ensureConversation(self::APP, $this->prefix . '/dm2', Room::TYPE_ONE_TO_ONE, json_encode([$alice, $carol]), '',
				new \DateTimeImmutable(), false, '', '', $service);
			$this->fail('Expected an ImportException');
		} catch (ImportException $e) {
			$this->assertSame(ImportException::CODE_EXISTS, $e->getImportCode());
		}
	}

	public function testCleanupJobsKeepImportedConversations(): void {
		$alice = $this->createUser('alice');
		$bob = $this->createUser('bob');
		$service = $this->createUser('service');

		// A one-to-one conversation has no participant until the switch-over
		$dm = $this->importer->ensureConversation(self::APP, $this->prefix . '/dm', Room::TYPE_ONE_TO_ONE, json_encode([$alice, $bob]), '',
			new \DateTimeImmutable('2020-01-01T08:00:00Z'), false, '', '', $service);
		$this->rooms[] = $dm;
		$this->importer->importMessages(self::APP, $dm, [$this->text('m1', $this->user($alice), '2020-01-01T09:00:00Z', 'Hi')]);
		$live = Server::get(Manager::class)->createRoom(Room::TYPE_GROUP, 'Empty live room');
		$this->rooms[] = $live;

		$removeEmpty = Server::get(RemoveEmptyRooms::class);
		$removeEmpty->callback($this->freshRoom($dm));
		$removeEmpty->callback($this->freshRoom($live));
		$this->assertSame($dm->getToken(), $this->freshRoom($dm)->getToken());
		$this->expectExceptionObjectRoomGone($live);

		// An event conversation the calendar integration gave a "start#end" ID
		// is not expired by the retention of event conversations
		$meeting = $this->importer->ensureConversation(self::APP, $this->prefix . '/meeting', Room::TYPE_GROUP, 'Weekly', '',
			new \DateTimeImmutable('2020-01-01T08:00:00Z'), false, Room::OBJECT_TYPE_EVENT, 'uid-1@example.org', $service);
		$this->rooms[] = $meeting;
		Server::get(\OCA\Talk\Service\RoomService::class)->setObject($meeting, Room::OBJECT_TYPE_EVENT, '1577865600#1577869200');
		self::invokePrivate(Server::get(ExpireObjectRooms::class), 'executeRetention', [Room::OBJECT_TYPE_EVENT, 24 * 3600]);
		$this->assertSame($meeting->getToken(), $this->freshRoom($meeting)->getToken());
	}

	public function testLastImportWriteIsRecorded(): void {
		$service = $this->createUser('service');
		$alice = $this->createUser('alice');
		$room = $this->createGroupRoom($service);
		$this->importer->importMessages(self::APP, $room, [$this->text('m1', $this->user($service), '2020-01-02T09:00:00Z', 'Old')]);
		$mapper = Server::get(\OCA\Talk\Import\ImportRefMapper::class);

		$created = $mapper->getLastWrites([$room->getId()])[$room->getId()];
		$this->assertEqualsWithDelta(time(), $created, 60);

		$this->setLastWrite($room, 1000);
		$this->importer->finish(self::APP, $room);
		$this->assertEqualsWithDelta(time(), $mapper->getLastWrites([$room->getId()])[$room->getId()], 60, 'finish() counts as a write');

		$this->setLastWrite($room, 1000);
		$this->importer->setParticipants(self::APP, $room, [new ImportParticipant($alice)]);
		$this->assertEqualsWithDelta(time(), $mapper->getLastWrites([$room->getId()])[$room->getId()], 60, 'the switch-over counts as a write');
		$this->assertSame([], $mapper->getLastWrites([PHP_INT_MAX]));
	}

	private function setLastWrite(Room $room, int $time): void {
		$update = $this->db->getQueryBuilder();
		$update->update('talk_import_refs')
			->set('details', $update->createNamedParameter(json_encode(['lastWrite' => $time])))
			->where($update->expr()->eq('kind', $update->createNamedParameter('room')))
			->andWhere($update->expr()->eq('room_id', $update->createNamedParameter($room->getId())));
		$update->executeStatement();
	}

	private function expectExceptionObjectRoomGone(Room $room): void {
		try {
			$this->freshRoom($room);
			$this->fail('The empty live conversation should be removed');
		} catch (\OCA\Talk\Exceptions\RoomNotFoundException) {
		}
	}

	public function testImportWritesHistoryQuietly(): void {
		$service = $this->createUser('service');
		$alice = $this->createUser('alice');
		$bob = $this->createUser('bob');
		$room = $this->createGroupRoom($service);
		$this->importer->setParticipants(self::APP, $room, [new ImportParticipant($alice), new ImportParticipant($bob)]);
		$alicesReadMarker = $this->participant($room, $alice)->getAttendee()->getLastReadMessage();

		$former = $this->placeholder('ph-' . $this->prefix, 'Dana Departed');
		$messages = [
			new ImportMessage('sys', $former, new \DateTimeImmutable('2024-01-02T09:00:00Z'),
				systemKind: ImportMessage::SYSTEM_USER_ADDED, members: [$this->user($alice), $this->placeholder('ph2-' . $this->prefix, 'Guest Person')]),
			$this->text('post', $former, '2024-01-02T09:05:00Z', 'Kick-off @"' . $bob . '"', threadTitle: 'Kick-off', reactions: [
				new ImportReaction($this->user($alice), '👍', new \DateTimeImmutable('2024-01-02T09:06:00Z')),
				new ImportReaction($this->user($bob), '👍', new \DateTimeImmutable('2024-01-02T09:07:00Z')),
				new ImportReaction($former, '🎉', new \DateTimeImmutable('2024-01-02T09:08:00Z')),
			]),
			$this->text('reply1', $this->user($alice), '2024-01-02T09:10:00Z', 'Sounds good', 'post'),
			new ImportMessage('reply2', $this->user($bob), new \DateTimeImmutable('2024-01-02T09:11:00Z'), 'Edited text', 'post',
				edited: new \DateTimeImmutable('2024-01-02T09:12:00Z')),
		];

		$this->startRecordingEvents();
		$sideEffects = $this->countSideEffects();
		$before = $this->countComments($room);
		$results = $this->importer->importMessages(self::APP, $room, $messages);

		$this->assertSame(['ok', 'ok', 'ok', 'ok'], array_map(static fn (ImportResult $r): string => $r->status, $results));
		foreach ($messages as $i => $message) {
			$this->assertSame(CanonicalForm::hashMessage($message), $results[$i]->sha256);
			$this->assertSame($message->ref, $results[$i]->ref);
		}
		// 2 system messages (one per member), 3 messages, 3 reactions
		$this->assertSame($before + 8, $this->countComments($room));
		$this->assertSame([], $this->recordedEvents, 'no chat, participant, comment or share event');
		$this->assertSame($sideEffects, $this->countSideEffects(), 'no notification, activity, signaling or federation row');

		$post = $this->comments->get((string)$results[1]->id);
		$this->assertSame(Attendee::ACTOR_IMPORTED, $post->getActorType());
		$this->assertSame('ph-' . $this->prefix, $post->getActorId());
		$this->assertSame('2024-01-02T09:05:00+00:00', $post->getCreationDateTime()->format(\DATE_ATOM));
		$this->assertSame(['👍' => 2, '🎉' => 1], $post->getReactions());
		$this->assertSame($results[1]->id, $post->getMetaData()[Message::METADATA_THREAD_ID]);
		$this->assertSame('Kick-off', $post->getMetaData()[Message::METADATA_THREAD_TITLE]);
		$this->assertSame(5, $post->getChildrenCount(), 'two replies and three reactions');

		$reply = $this->comments->get((string)$results[3]->id);
		$this->assertSame((string)$results[1]->id, $reply->getParentId());
		$this->assertSame((string)$results[1]->id, $reply->getTopmostParentId());
		$this->assertSame($results[1]->id, $reply->getMetaData()[Message::METADATA_THREAD_ID]);
		$this->assertSame(Attendee::ACTOR_USERS, $reply->getMetaData()[Message::METADATA_LAST_EDITED_BY_TYPE]);
		$this->assertSame(strtotime('2024-01-02T09:12:00Z'), $reply->getMetaData()[Message::METADATA_LAST_EDITED_TIME]);

		$thread = Server::get(ThreadService::class)->findByThreadId($room->getId(), $results[1]->id);
		$this->assertSame(2, $thread->getNumReplies());
		$this->assertSame($results[3]->id, $thread->getLastMessageId());
		$this->assertSame('Kick-off', $thread->getName());

		$system = $this->comments->get((string)$results[0]->id);
		$this->assertSame(ChatManager::VERB_SYSTEM, $system->getVerb());
		$this->assertSame(['message' => 'user_added', 'parameters' => ['user' => 'ph2-' . $this->prefix, 'actorType' => 'imported']], json_decode($system->getMessage(), true));

		// Nobody is mentioned, nothing is unread, and the room's last message waits for finish()
		$bobParticipant = $this->participant($room, $bob);
		$this->assertSame(0, $bobParticipant->getAttendee()->getLastMentionMessage());
		$this->assertSame(0, $bobParticipant->getAttendee()->getLastMentionDirect());
		$this->assertSame($alicesReadMarker, $this->participant($room, $alice)->getAttendee()->getLastReadMessage());
		$this->assertSame(0, $this->freshRoom($room)->getLastMessageId());

		$this->importer->finish(self::APP, $room);
		$room = $this->freshRoom($room);
		$this->assertSame($results[3]->id, $room->getLastMessageId());
		$this->assertSame('2024-01-02T09:11:00+00:00', $room->getLastActivity()?->format(\DATE_ATOM));
		foreach ([$alice, $bob] as $userId) {
			$attendee = $this->participant($room, $userId)->getAttendee();
			$this->assertGreaterThanOrEqual($results[3]->id, $attendee->getLastReadMessage());
			$this->assertSame(0, Server::get(ChatManager::class)->getUnreadCount($room, $attendee->getLastReadMessage()), 'no unread messages for ' . $userId);
		}
		$this->assertSame([], $this->recordedEvents);
		$this->assertSame($sideEffects, $this->countSideEffects());
	}

	public function testRepeatIsANoOp(): void {
		$service = $this->createUser('service');
		$room = $this->createGroupRoom($service);
		$messages = [
			$this->text('a', $this->user($service), '2024-01-02T09:00:00Z', 'One', threadTitle: 'One'),
			$this->text('b', $this->user($service), '2024-01-02T09:01:00Z', 'Two', 'a', reactions: [
				new ImportReaction($this->user($service), '👍', new \DateTimeImmutable('2024-01-02T09:02:00Z')),
			]),
		];
		$first = $this->importer->importMessages(self::APP, $room, $messages);
		$comments = $this->countComments($room);
		$refs = $this->countRows('talk_import_refs');

		$second = $this->importer->importMessages(self::APP, $room, $messages);

		$this->assertEquals($first, $second);
		$this->assertSame($comments, $this->countComments($room));
		$this->assertSame($refs, $this->countRows('talk_import_refs'));
	}

	public function testRepeatAfterAFileOrAccountIsGone(): void {
		$service = $this->createUser('service');
		$alice = $this->createUser('alice');
		$room = $this->createGroupRoom($service);
		$file = Server::get(IRootFolder::class)->getUserFolder($service)->newFile('report.pdf', '%PDF-1.4 test');
		$first = $this->text('file', $this->user($service), '2024-01-02T09:00:00Z', 'Report', fileIds: [$file->getId()]);
		$second = $this->text('text', $this->user($alice), '2024-01-02T09:01:00Z', 'Thanks');
		$written = $this->importer->importMessages(self::APP, $room, [$first, $second]);

		$file->delete();
		Server::get(IUserManager::class)->get($alice)->delete();
		$later = $this->text('later', $this->user($service), '2024-01-02T09:02:00Z', 'Later');
		$repeated = $this->importer->importMessages(self::APP, $room, [$first, $second, $later]);

		$this->assertSame([ImportResult::STATUS_OK, ImportResult::STATUS_OK, ImportResult::STATUS_OK], array_column($repeated, 'status'));
		$this->assertSame(array_column($written, 'id'), array_slice(array_column($repeated, 'id'), 0, 2));

		$changed = $this->text('text', $this->user($alice), '2024-01-02T09:01:00Z', 'Other text');
		$this->assertSame(ImportException::CODE_UNKNOWN_USER, $this->importer->importMessages(self::APP, $room, [$changed])[0]->errorCode);
	}

	public function testNumericRefs(): void {
		// Teams message IDs are numbers; PHP turns them into integer array keys
		$service = $this->createUser('service');
		$alice = $this->createUser('alice');
		$room = $this->createGroupRoom($service);
		$former = $this->placeholder('42', 'Numeric Placeholder');
		$messages = [
			$this->text('1700000000001', $former, '2024-01-02T09:00:00Z', 'Post', threadTitle: 'Post'),
			$this->text('1700000000002', $this->user($alice), '2024-01-02T09:01:00Z', 'Reply', '1700000000001', reactions: [
				new ImportReaction($former, '👍', new \DateTimeImmutable('2024-01-02T09:02:00Z')),
			]),
		];
		$written = $this->importer->importMessages(self::APP, $room, $messages);
		$this->assertSame(['ok', 'ok'], array_map(static fn (ImportResult $r): string => $r->status, $written));
		$this->assertSame(['1700000000001', '1700000000002'], array_map(static fn (ImportResult $r): string => $r->ref, $written));

		$stats = $this->importer->statMessages(self::APP, $room, ['1700000000001', '1700000000002'], true);
		$this->assertSame([$written[0]->sha256, $written[1]->sha256], array_map(static fn ($stat): string => $stat->sha256, $stats));
		$this->assertSame(['1700000000001', '1700000000002'], array_map(static fn ($stat): string => $stat->ref, $stats));

		$newVersion = new ImportMessage('1700000000002', $this->user($alice), new \DateTimeImmutable('2024-01-02T09:01:00Z'), 'Reply, edited',
			'1700000000001', newVersion: true);
		$this->assertSame(ImportResult::STATUS_OK, $this->importer->importMessages(self::APP, $room, [$newVersion])[0]->status);
		$this->assertSame(['1700000000001', '1700000000002'], array_column($this->importer->listMessages(self::APP, $room, '', 10)['entries'], 'ref'));
		$this->assertSame(ImportResult::STATUS_OK, $this->importer->removeMessages(self::APP, $room, ['1700000000002'])[0]->status);
	}

	public function testChangedContentIsReportedNotOverwritten(): void {
		$service = $this->createUser('service');
		$room = $this->createGroupRoom($service);
		$original = $this->text('m', $this->user($service), '2024-01-02T09:00:00Z', 'Original');
		$written = $this->importer->importMessages(self::APP, $room, [$original])[0];

		$result = $this->importer->importMessages(self::APP, $room, [$this->text('m', $this->user($service), '2024-01-02T09:00:00Z', 'Changed in the source')])[0];

		$this->assertSame(ImportResult::STATUS_CONFLICT, $result->status);
		$this->assertSame(ImportException::CODE_EXISTS, $result->errorCode);
		$this->assertSame($written->id, $result->id);
		$this->assertSame($written->sha256, $result->sha256);
		$this->assertSame('Original', $this->comments->get((string)$written->id)->getMessage());
	}

	public function testNewVersionReplacesUnchangedMessage(): void {
		$service = $this->createUser('service');
		$alice = $this->createUser('alice');
		$room = $this->createGroupRoom($service);
		$written = $this->importer->importMessages(self::APP, $room, [
			$this->text('m', $this->user($service), '2024-01-02T09:00:00Z', 'Original', reactions: [
				new ImportReaction($this->user($alice), '👍', new \DateTimeImmutable('2024-01-02T09:01:00Z')),
			]),
		])[0];

		$newVersion = new ImportMessage('m', $this->user($service), new \DateTimeImmutable('2024-01-02T09:00:00Z'), 'Edited in the source',
			edited: new \DateTimeImmutable('2024-01-02T10:00:00Z'),
			reactions: [new ImportReaction($this->user($alice), '❤️', new \DateTimeImmutable('2024-01-02T09:05:00Z'))],
			newVersion: true);
		$result = $this->importer->importMessages(self::APP, $room, [$newVersion])[0];

		$this->assertSame(ImportResult::STATUS_OK, $result->status);
		$this->assertSame($written->id, $result->id);
		$this->assertSame(CanonicalForm::hashMessage($newVersion), $result->sha256);
		$comment = $this->comments->get((string)$written->id);
		$this->assertSame('Edited in the source', $comment->getMessage());
		$this->assertSame(['❤️' => 1], $comment->getReactions());

		$stat = $this->importer->statMessages(self::APP, $room, ['m'], true)[0];
		$this->assertSame($result->sha256, $stat->sha256);
		$this->assertFalse($stat->changed);

		$moved = new ImportMessage('m', $this->user($service), new \DateTimeImmutable('2024-01-02T09:00:00Z'), 'Edited in the source',
			parentRef: 'other', newVersion: true);
		$this->importer->importMessages(self::APP, $room, [$this->text('other', $this->user($service), '2024-01-01T09:00:00Z', 'Other')]);
		$refused = $this->importer->importMessages(self::APP, $room, [$moved])[0];
		$this->assertSame(ImportResult::STATUS_CONFLICT, $refused->status);
		$this->assertSame(ImportException::CODE_EXISTS, $refused->errorCode);
	}

	public function testNewVersionTakesOverAReactionGivenInTalk(): void {
		$service = $this->createUser('service');
		$alice = $this->createUser('alice');
		$room = $this->createGroupRoom($service);
		$written = $this->importer->importMessages(self::APP, $room, [
			$this->text('m', $this->user($service), '2024-01-02T09:00:00Z', 'Announcement'),
		])[0];
		$this->importer->setParticipants(self::APP, $room, [new ImportParticipant($alice)]);
		Server::get(\OCA\Talk\Chat\ReactionManager::class)->addReactionMessage($this->freshRoom($room), Attendee::ACTOR_USERS, $alice, $alice, $written->id, '👍');

		$newVersion = new ImportMessage('m', $this->user($service), new \DateTimeImmutable('2024-01-02T09:00:00Z'), 'Announcement',
			reactions: [new ImportReaction($this->user($alice), '👍', new \DateTimeImmutable('2024-01-02T09:05:00Z'))],
			newVersion: true);
		$results = $this->importer->importMessages(self::APP, $room, [
			$newVersion,
			$this->text('next', $this->user($service), '2024-01-02T09:10:00Z', 'Next'),
		]);

		$this->assertSame([ImportResult::STATUS_OK, ImportResult::STATUS_OK], array_map(static fn (ImportResult $r): string => $r->status, $results));
		$this->assertSame(['👍' => 1], $this->comments->get((string)$written->id)->getReactions());
		$stat = $this->importer->statMessages(self::APP, $room, ['m'], true)[0];
		$this->assertSame(CanonicalForm::hashMessage($newVersion), $stat->sha256);
		$this->assertFalse($stat->changed);
	}

	public function testTextIsImportedWithoutSurroundingWhitespace(): void {
		$service = $this->createUser('service');
		$room = $this->createGroupRoom($service);
		$written = $this->importer->importMessages(self::APP, $room, [
			$this->text('m', $this->user($service), '2024-01-02T09:00:00Z', "  Hello world \n", threadTitle: " \n"),
		])[0];

		$this->assertSame('Hello world', $this->comments->get((string)$written->id)->getMessage());
		$stat = $this->importer->statMessages(self::APP, $room, ['m'], true)[0];
		$this->assertSame($written->sha256, $stat->sha256);
		$this->assertFalse($stat->changed);
		$this->assertSame(ImportResult::STATUS_OK, $this->importer->removeMessages(self::APP, $room, ['m'])[0]->status);
		$this->assertFalse(Server::get(ThreadService::class)->validateThread($room->getId(), $written->id), 'no thread without a title');
	}

	public function testTextTalkCanNotStoreIsRefused(): void {
		$service = $this->createUser('service');
		$room = $this->createGroupRoom($service);
		$file = Server::get(IRootFolder::class)->getUserFolder($service)->newFile('notes.txt', 'notes');

		foreach ([
			[$this->text('blank', $this->user($service), '2024-01-02T09:00:00Z', " \n\t"), ImportException::CODE_INVALID],
			[$this->text('badText', $this->user($service), '2024-01-02T09:01:00Z', "Text\xff"), ImportException::CODE_INVALID],
			[$this->text('badTitle', $this->user($service), '2024-01-02T09:02:00Z', 'Text', threadTitle: "Title\xff"), ImportException::CODE_INVALID],
			[$this->text('badName', $this->placeholder('ph', "Name\xff"), '2024-01-02T09:03:00Z', 'Who?'), ImportException::CODE_INVALID],
			[$this->text('nulText', $this->user($service), '2024-01-02T09:01:00Z', "Te\0xt"), ImportException::CODE_INVALID],
			[$this->text('nulTitle', $this->user($service), '2024-01-02T09:02:00Z', 'Text', threadTitle: "Ti\0tle"), ImportException::CODE_INVALID],
			[$this->text('nulName', $this->placeholder('ph', "Na\0me"), '2024-01-02T09:03:00Z', 'Who?'), ImportException::CODE_INVALID],
			[$this->text('otherCase', $this->user(strtoupper($service)), '2024-01-02T09:03:00Z', 'Who?'), ImportException::CODE_UNKNOWN_USER],
			[$this->text('caption', $this->user($service), '2024-01-02T09:04:00Z', str_repeat('я', 6000), fileIds: [$file->getId()]), ImportException::CODE_TOO_LONG],
		] as [$message, $code]) {
			$results = $this->importer->importMessages(self::APP, $room, [$message]);
			$this->assertSame([[ImportResult::STATUS_ERROR, $code]], array_map(static fn (ImportResult $r): array => [$r->status, $r->errorCode], $results), $message->ref);
		}
		$this->assertSame(0, $this->countComments($room));
	}

	public function testMessageChangedInTalkIsNeverOverwrittenOrRemoved(): void {
		$service = $this->createUser('service');
		$room = $this->createGroupRoom($service);
		$written = $this->importer->importMessages(self::APP, $room, [$this->text('m', $this->user($service), '2024-01-02T09:00:00Z', 'Original')])[0];

		// The author edits the message in Talk
		$comment = $this->comments->get((string)$written->id);
		$comment->setMessage('Edited in Talk');
		$this->comments->save($comment);

		$stat = $this->importer->statMessages(self::APP, $room, ['m'], true)[0];
		$this->assertTrue($stat->exists);
		$this->assertTrue($stat->changed);
		$this->assertNotSame($written->sha256, $stat->sha256);

		$update = $this->importer->importMessages(self::APP, $room, [
			new ImportMessage('m', $this->user($service), new \DateTimeImmutable('2024-01-02T09:00:00Z'), 'Newer source', newVersion: true),
		])[0];
		$this->assertSame(ImportResult::STATUS_CONFLICT, $update->status);
		$this->assertSame(ImportException::CODE_CHANGED, $update->errorCode);

		$removal = $this->importer->removeMessages(self::APP, $room, ['m'])[0];
		$this->assertSame(ImportResult::STATUS_CONFLICT, $removal->status);
		$this->assertSame(ImportException::CODE_CHANGED, $removal->errorCode);
		$this->assertSame('Edited in Talk', $this->comments->get((string)$written->id)->getMessage());
	}

	public function testRemoveMessages(): void {
		$service = $this->createUser('service');
		$room = $this->createGroupRoom($service);
		[$keep, $remove] = $this->importer->importMessages(self::APP, $room, [
			$this->text('keep', $this->user($service), '2024-01-02T09:00:00Z', 'Stays'),
			$this->text('remove', $this->user($service), '2024-01-02T09:01:00Z', 'Deleted in the source'),
		]);

		$this->startRecordingEvents();
		$results = $this->importer->removeMessages(self::APP, $room, ['remove', 'unknown']);
		$this->assertSame([ImportResult::STATUS_OK, ImportResult::STATUS_OK], array_map(static fn (ImportResult $r): string => $r->status, $results));
		$this->assertSame($remove->id, $results[0]->id);
		$this->assertSame([], $this->recordedEvents);

		$comment = $this->comments->get((string)$remove->id);
		$this->assertSame(ChatManager::VERB_MESSAGE_DELETED, $comment->getVerb());
		$this->assertStringNotContainsString('Deleted in the source', $comment->getMessage());

		$this->assertFalse($this->importer->statMessages(self::APP, $room, ['remove'], false)[0]->exists);
		$this->assertSame([['ref' => 'keep', 'message_id' => $keep->id]], $this->importer->listMessages(self::APP, $room, '', 10)['entries']);
		$this->assertSame(ImportResult::STATUS_OK, $this->importer->removeMessages(self::APP, $room, ['remove'])[0]->status, 'repeated removal');
	}

	public function testRepliesStayUnchangedWhenTheirParentIsImportedAgain(): void {
		$service = $this->createUser('service');
		$room = $this->createGroupRoom($service);
		$parent = $this->text('parent', $this->user($service), '2024-01-02T09:00:00Z', 'Question');
		$this->importer->importMessages(self::APP, $room, [
			$parent,
			$this->text('reply', $this->user($service), '2024-01-02T09:01:00Z', 'Answer', 'parent'),
		]);

		$this->importer->removeMessages(self::APP, $room, ['parent']);
		$this->importer->importMessages(self::APP, $room, [$parent]);

		$this->assertFalse($this->importer->statMessages(self::APP, $room, ['reply'], true)[0]->changed);
		$this->assertSame(ImportResult::STATUS_OK, $this->importer->removeMessages(self::APP, $room, ['reply'])[0]->status);
	}

	public function testInvalidEntriesAreAnsweredOneByOne(): void {
		$service = $this->createUser('service');
		$room = $this->createGroupRoom($service);
		$this->importer->importMessages(self::APP, $room, [$this->text('ok1', $this->user($service), '2024-01-02T09:00:00Z', 'Fine')]);

		foreach ([
			[$this->text('orphan', $this->user($service), '2024-01-02T09:01:00Z', 'Reply', 'never-imported'), ImportException::CODE_PARENT_MISSING],
			[$this->text('reaction', $this->user($service), '2024-01-02T09:02:00Z', 'Text', reactions: [
				new ImportReaction($this->user($service), ':thumbsup:', new \DateTimeImmutable('2024-01-02T09:03:00Z')),
			]), ImportException::CODE_INVALID_REACTION],
			[$this->text('long', $this->user($service), '2024-01-02T09:04:00Z', str_repeat('x', ChatManager::MAX_CHAT_LENGTH + 1)), ImportException::CODE_TOO_LONG],
			[$this->text('nobody', $this->user($this->prefix . '-nobody'), '2024-01-02T09:05:00Z', 'Who?'), ImportException::CODE_UNKNOWN_USER],
			[$this->text('noname', $this->placeholder('ph', ''), '2024-01-02T09:06:00Z', 'Who?'), ImportException::CODE_INVALID],
			[$this->text('future', $this->user($service), '2099-01-01T00:00:00Z', 'Later'), ImportException::CODE_INVALID],
			[new ImportMessage('sysText', $this->user($service), new \DateTimeImmutable('2024-01-02T09:07:00Z'), 'Text',
				systemKind: ImportMessage::SYSTEM_USER_ADDED, members: [$this->user($service)]), ImportException::CODE_INVALID],
			[$this->text('threadReply', $this->user($service), '2024-01-02T09:08:00Z', 'Reply', 'ok1', threadTitle: 'Not allowed'), ImportException::CODE_INVALID],
		] as [$message, $code]) {
			$results = $this->importer->importMessages(self::APP, $room, [$message]);
			$this->assertSame([[ImportResult::STATUS_ERROR, $code]], array_map(static fn (ImportResult $r): array => [$r->status, $r->errorCode], $results), $message->ref);
		}
		$this->assertSame(1, $this->countComments($room));
	}

	public function testStopsAtTheFirstRefusedEntry(): void {
		$service = $this->createUser('service');
		$room = $this->createGroupRoom($service);
		$ok1 = $this->text('ok1', $this->user($service), '2024-01-02T09:00:00Z', 'Fine');
		$later = [
			$this->text('ok2', $this->user($service), '2024-01-02T09:09:00Z', 'Also fine', 'ok1'),
			$this->text('ok3', $this->user($service), '2024-01-02T09:10:00Z', 'Last'),
		];

		// A refused message holds the later ones of the request back: written
		// now, they would stand before it.
		$results = $this->importer->importMessages(self::APP, $room, [
			$ok1,
			$this->text('orphan', $this->user($service), '2024-01-02T09:01:00Z', 'Reply', 'never-imported'),
			...$later,
		]);
		$this->assertSame([
			[ImportResult::STATUS_OK, ''],
			[ImportResult::STATUS_ERROR, ImportException::CODE_PARENT_MISSING],
			[ImportResult::STATUS_ERROR, ImportException::CODE_HELD_BACK],
			[ImportResult::STATUS_ERROR, ImportException::CODE_HELD_BACK],
		], array_map(static fn (ImportResult $r): array => [$r->status, $r->errorCode], $results));
		$this->assertSame(1, $this->countComments($room));

		// So does a message refused before it is written (invalid input).
		$results = $this->importer->importMessages(self::APP, $room, [
			$this->text('long', $this->user($service), '2024-01-02T09:04:00Z', str_repeat('x', ChatManager::MAX_CHAT_LENGTH + 1)),
			...$later,
		]);
		$this->assertSame([ImportException::CODE_TOO_LONG, ImportException::CODE_HELD_BACK, ImportException::CODE_HELD_BACK],
			array_map(static fn (ImportResult $r): string => $r->errorCode, $results));
		$this->assertSame(1, $this->countComments($room));

		// A conflict leaves the stored message in its place and doesn't stop
		// the request; the held back messages are written when sent again.
		$results = $this->importer->importMessages(self::APP, $room, [
			$this->text('ok1', $this->user($service), '2024-01-02T09:00:00Z', 'Other content'),
			...$later,
		]);
		$this->assertSame([
			[ImportResult::STATUS_CONFLICT, ImportException::CODE_EXISTS],
			[ImportResult::STATUS_OK, ''],
			[ImportResult::STATUS_OK, ''],
		], array_map(static fn (ImportResult $r): array => [$r->status, $r->errorCode], $results));
		$this->assertSame(3, $this->countComments($room));
	}

	public function testFilesAreSharedIntoTheConversation(): void {
		$service = $this->createUser('service');
		$alice = $this->createUser('alice');
		$room = $this->createGroupRoom($service);
		$folder = Server::get(IRootFolder::class)->getUserFolder($alice);
		$report = $folder->newFile('report.pdf', '%PDF-1.4 test');
		$photo = $folder->newFile('photo.jpg', 'not really a photo');

		$this->startRecordingEvents();
		$message = $this->text('files', $this->user($alice), '2024-01-02T09:00:00Z', 'Have a look', fileIds: [$report->getId(), $photo->getId()]);
		$result = $this->importer->importMessages(self::APP, $room, [$message])[0];
		$this->assertSame(ImportResult::STATUS_OK, $result->status);
		$this->assertSame([], $this->recordedEvents, 'no share events, so no "shared a file" message of its own');

		// One file share message per file, the text as caption of the last
		$this->assertSame(2, $this->countComments($room));
		$main = $this->comments->get((string)$result->id);
		$this->assertSame(ChatManager::VERB_OBJECT_SHARED, $main->getVerb());
		$data = json_decode($main->getMessage(), true);
		$this->assertSame('file_shared', $data['message']);
		$this->assertSame('Have a look', $data['parameters']['metaData']['caption']);

		$shares = Server::get(\OCA\Talk\Share\RoomShareProvider::class)->getSharesByPath($photo);
		$this->assertCount(1, $shares);
		$this->assertSame($room->getToken(), $shares[0]->getSharedWith());
		$this->assertSame($alice, $shares[0]->getShareOwner());
		$this->assertSame(IShare::TYPE_ROOM, $shares[0]->getShareType());
		$this->assertSame(strtotime('2024-01-02T09:00:00Z'), $shares[0]->getShareTime()->getTimestamp());

		$attachments = Server::get(\OCA\Talk\Service\AttachmentService::class);
		$this->assertCount(1, $attachments->getAttachmentsByType($room, Attachment::TYPE_FILE, 0, 10));
		$this->assertCount(1, $attachments->getAttachmentsByType($room, Attachment::TYPE_MEDIA, 0, 10));

		$stat = $this->importer->statMessages(self::APP, $room, ['files'], true)[0];
		$this->assertSame(CanonicalForm::hashMessage($message), $stat->sha256);
		$this->assertFalse($stat->changed);

		// The same file again reuses the share; removing one message keeps it for the other
		$second = $this->importer->importMessages(self::APP, $room, [
			$this->text('again', $this->user($alice), '2024-01-03T09:00:00Z', '', fileIds: [$photo->getId()]),
		])[0];
		$this->assertSame(ImportResult::STATUS_OK, $second->status);
		$shares = Server::get(\OCA\Talk\Share\RoomShareProvider::class)->getSharesByPath($photo);
		$this->assertCount(1, $shares);
		$this->assertSame(strtotime('2024-01-03T09:00:00Z'), $shares[0]->getShareTime()->getTimestamp(), 'the share follows the newest message');

		$this->importer->removeMessages(self::APP, $room, ['again']);
		$this->assertCount(1, Server::get(\OCA\Talk\Share\RoomShareProvider::class)->getSharesByPath($photo));
		$this->importer->removeMessages(self::APP, $room, ['files']);
		$this->assertCount(0, Server::get(\OCA\Talk\Share\RoomShareProvider::class)->getSharesByPath($photo));
		$this->assertCount(0, $attachments->getAttachmentsByType($room, Attachment::TYPE_FILE, 0, 10));
		$this->assertCount(0, $attachments->getAttachmentsByType($room, Attachment::TYPE_MEDIA, 0, 10));

		$missing = $this->importer->importMessages(self::APP, $room, [
			$this->text('missing', $this->user($alice), '2024-01-02T09:00:00Z', 'Gone', fileIds: [PHP_INT_MAX]),
		])[0];
		$this->assertSame(ImportException::CODE_FILE_NOT_FOUND, $missing->errorCode);
	}

	public function testFilesAreReceivedInTheAttachmentFolder(): void {
		$service = $this->createUser('service');
		$alice = $this->createUser('alice');
		$bob = $this->createUser('bob');
		$room = $this->createGroupRoom($service);
		$report = Server::get(IRootFolder::class)->getUserFolder($alice)->newFile('report.pdf', '%PDF-1.4 test');
		$this->importer->importMessages(self::APP, $room, [
			$this->text('files', $this->user($alice), '2024-01-02T09:00:00Z', '', fileIds: [$report->getId()]),
		]);
		$this->importer->setParticipants(self::APP, $room, [new ImportParticipant($bob)]);

		$folder = Server::get(IRootFolder::class)->getUserFolder($bob);
		$this->assertFalse($folder->nodeExists('report.pdf'));
		$this->assertTrue($folder->nodeExists('Talk/report.pdf'));
	}

	public function testFileStaysWhenOneOfItsMessagesIsDeletedInTalk(): void {
		$service = $this->createUser('service');
		$alice = $this->createUser('alice');
		$room = $this->createGroupRoom($service);
		$fileId = Server::get(IRootFolder::class)->getUserFolder($alice)->newFile('report.txt', 'report')->getId();
		$results = $this->importer->importMessages(self::APP, $room, [
			$this->text('one', $this->user($alice), '2024-01-02T09:00:00Z', 'First', fileIds: [$fileId]),
			$this->text('two', $this->user($alice), '2024-01-03T09:00:00Z', 'Second', fileIds: [$fileId]),
		]);
		$shares = fn (): array => array_values(array_map(static fn (IShare $share): string => $share->getShareTime()->format(\DATE_ATOM), Server::get(RoomShareProvider::class)->getSharesByPath(Server::get(IRootFolder::class)->getUserFolder($alice)->get('report.txt'))));
		$delete = fn (int $id) => Server::get(ChatManager::class)->deleteMessage($this->freshRoom($room), $this->comments->get((string)$id), $this->participant($room, $service), new \DateTime());

		$delete($results[1]->id);
		$this->assertSame(['2024-01-02T09:00:00+00:00'], $shares());
		$this->assertFalse($this->importer->statMessages(self::APP, $room, ['one'], true)[0]->changed);

		$delete($results[0]->id);
		$this->assertSame([], $shares());
	}

	public function testFileStaysForMessagesInTalk(): void {
		$service = $this->createUser('service');
		$alice = $this->createUser('alice');
		$room = $this->createGroupRoom($service);
		$this->importer->setParticipants(self::APP, $room, [new ImportParticipant($alice)]);
		$file = Server::get(IRootFolder::class)->getUserFolder($alice)->newFile('report.txt', 'report');
		$this->importer->importMessages(self::APP, $room, [
			$this->text('one', $this->user($alice), '2024-01-02T09:00:00Z', 'First', fileIds: [$file->getId()]),
		]);

		self::loginAsUser($alice);
		$shareManager = Server::get(IShareManager::class);
		$share = $shareManager->newShare()
			->setNode($file)
			->setShareType(IShare::TYPE_ROOM)
			->setSharedBy($alice)
			->setSharedWith($room->getToken())
			->setPermissions(Constants::PERMISSION_READ);
		try {
			$shareManager->createShare($share);
			$this->fail('The file is already shared');
		} catch (GenericShareException) {
		}
		self::logout();
		$this->importer->removeMessages(self::APP, $room, ['one']);

		$shares = array_values(Server::get(RoomShareProvider::class)->getSharesByPath($file));
		$this->assertCount(1, $shares, 'the message written in Talk still uses it');
		$this->assertEqualsWithDelta(time(), $shares[0]->getShareTime()->getTimestamp(), 60);
	}

	public function testAuthorDeletesAMessageWithTheFileOfAnotherAccount(): void {
		$service = $this->createUser('service');
		$alice = $this->createUser('alice');
		$room = $this->createGroupRoom($service);
		$file = Server::get(IRootFolder::class)->getUserFolder($service)->newFile('report.txt', 'report');
		$results = $this->importer->importMessages(self::APP, $room, [
			$this->text('one', $this->user($alice), '2024-01-02T09:00:00Z', 'First', fileIds: [$file->getId()]),
			$this->text('two', $this->user($alice), '2024-01-03T09:00:00Z', 'Second', fileIds: [$file->getId()]),
		]);
		$this->importer->setParticipants(self::APP, $room, [new ImportParticipant($service, Participant::OWNER), new ImportParticipant($alice)]);
		$delete = fn (int $id) => Server::get(ChatManager::class)->deleteMessage($this->freshRoom($room), $this->comments->get((string)$id), $this->participant($room, $alice), new \DateTime());

		$delete($results[0]->id);
		$this->assertCount(1, Server::get(RoomShareProvider::class)->getSharesByPath($file), 'the second message still uses it');

		$delete($results[1]->id);
		$this->assertSame([], Server::get(RoomShareProvider::class)->getSharesByPath($file));
	}

	public function testMessagesOfDeletedAccountsAreNotChanged(): void {
		$service = $this->createUser('service');
		$bob = $this->createUser('bob');
		$room = $this->createGroupRoom($service);
		$time = new \DateTimeImmutable('2024-01-05T09:00:00Z');
		$this->importer->importMessages(self::APP, $room, [
			$this->text('by-bob', $this->user($bob), '2024-01-05T09:00:00Z', 'One'),
			new ImportMessage('reacted', $this->user($service), $time, 'Two', reactions: [new ImportReaction($this->user($bob), '👍', $time)]),
		]);
		Server::get(IUserManager::class)->get($bob)->delete();

		$stats = $this->importer->statMessages(self::APP, $room, ['by-bob', 'reacted'], true);
		$this->assertSame([false, false], array_map(static fn (ImportMessageStat $stat): bool => $stat->changed, $stats));

		$results = $this->importer->importMessages(self::APP, $room, [
			new ImportMessage('by-bob', $this->placeholder('ph-bob', 'Bob'), $time, 'One', newVersion: true),
		]);
		$this->assertSame(ImportResult::STATUS_OK, $results[0]->status);

		$results = $this->importer->removeMessages(self::APP, $room, ['by-bob', 'reacted']);
		$this->assertSame([ImportResult::STATUS_OK, ImportResult::STATUS_OK], array_map(static fn (ImportResult $result): string => $result->status, $results));
	}

	public function testReminderNamesThePlaceholder(): void {
		$service = $this->createUser('service');
		$room = $this->createGroupRoom($service);
		$message = $this->importer->importMessages(self::APP, $room, [
			$this->text('one', $this->placeholder($service, 'Paula Former'), '2024-01-05T09:00:00Z', 'Hello'),
		])[0];
		$notification = Server::get(INotificationManager::class)->createNotification()
			->setApp('spreed')
			->setUser($service)
			->setObject('reminder', $room->getToken())
			->setDateTime(new \DateTime())
			->setSubject('reminder', ['token' => $room->getToken(), 'message' => $message->id, 'userType' => Attendee::ACTOR_IMPORTED, 'userId' => $service])
			->setMessage('reminder', ['commentId' => $message->id]);

		$prepared = Server::get(Notifier::class)->prepare($notification, 'en');
		$this->assertStringContainsString('{user}', $prepared->getRichSubject());
		$this->assertSame(['type' => 'highlight', 'id' => 'imported/' . $service, 'name' => 'Paula Former'], $prepared->getRichSubjectParameters()['user'] ?? null);
	}

	public function testPinsFollowRemovedAndMovedMessages(): void {
		$service = $this->createUser('service');
		$bob = $this->createUser('bob');
		$room = $this->createGroupRoom($service);
		$results = $this->importer->importMessages(self::APP, $room, [
			$this->text('first', $this->user($service), '2024-01-05T09:00:00Z', 'First'),
			$this->text('moved', $this->user($service), '2024-01-05T10:00:00Z', 'Moved'),
			$this->text('removed', $this->user($service), '2024-01-05T11:00:00Z', 'Removed'),
		]);
		$this->importer->setParticipants(self::APP, $room, [
			new ImportParticipant($service, Participant::OWNER),
			new ImportParticipant($bob, historySince: new \DateTimeImmutable('2024-01-04T00:00:00Z')),
		]);
		$chatManager = Server::get(ChatManager::class);
		foreach ($results as $result) {
			$chatManager->pinMessage($this->freshRoom($room), $this->comments->get((string)$result->id), $this->participant($room, $service), 0);
		}
		$lastPinnedId = fn (string $userId): int => $chatManager->getLastPinnedId($this->freshRoom($room), $this->participant($room, $userId));

		$this->startRecordingEvents();
		$this->importer->removeMessages(self::APP, $room, ['removed']);
		$this->stopRecordingEvents();
		$this->assertSame([], $this->recordedEvents);
		$this->assertSame($results[1]->id, $lastPinnedId($service));
		$this->assertSame($results[1]->id, $lastPinnedId($bob));

		$this->importer->importMessages(self::APP, $room, [
			new ImportMessage('moved', $this->user($service), new \DateTimeImmutable('2024-01-02T09:00:00Z'), 'Moved', newVersion: true),
		]);
		$this->assertSame($results[1]->id, $lastPinnedId($service));
		$this->assertSame($results[0]->id, $lastPinnedId($bob));

		$this->importer->removeMessages(self::APP, $room, ['first', 'moved']);
		$this->assertSame(0, $this->freshRoom($room)->getLastPinnedId());
	}

	public function testFilesOfLaterRoundsReachTheParticipants(): void {
		$service = $this->createUser('service');
		$bob = $this->createUser('bob');
		$room = $this->createGroupRoom($service);
		$this->importer->setParticipants(self::APP, $room, [new ImportParticipant($service, Participant::OWNER), new ImportParticipant($bob)]);
		$report = Server::get(IRootFolder::class)->getUserFolder($service)->newFile('report.pdf', '%PDF-1.4 test');

		$updated = [];
		$listener = static function (UserShareAccessUpdatedEvent $event) use (&$updated): void {
			foreach ($event->getUsers() as $user) {
				$updated[] = $user->getUID();
			}
		};
		$dispatcher = Server::get(IEventDispatcher::class);
		$dispatcher->addListener(UserShareAccessUpdatedEvent::class, $listener);
		try {
			$this->importer->importMessages(self::APP, $room, [
				$this->text('file', $this->user($service), '2024-01-02T09:00:00Z', '', fileIds: [$report->getId()]),
			]);
			$this->assertEqualsCanonicalizing([$service, $bob], $updated);

			$updated = [];
			$this->importer->importMessages(self::APP, $room, [
				$this->text('again', $this->user($service), '2024-01-03T09:00:00Z', '', fileIds: [$report->getId()]),
				$this->text('text', $this->user($service), '2024-01-03T10:00:00Z', 'No file'),
			]);
			$this->assertSame([], $updated, 'the file was in the conversation before');

			$this->importer->setParticipants(self::APP, $room, [
				new ImportParticipant($service, Participant::OWNER),
				new ImportParticipant($bob, historySince: new \DateTimeImmutable('2024-02-01T00:00:00Z')),
			]);
			$updated = [];
			$this->importer->importMessages(self::APP, $room, [
				$this->text('later', $this->user($service), '2024-02-02T09:00:00Z', '', fileIds: [$report->getId()]),
			]);
			$this->assertSame([$bob], $updated, 'the file came into the history bob sees');

			$updated = [];
			Server::get(ImportedShares::class)->recordUseInTalk($room->getId(), (int)Server::get(RoomShareProvider::class)->getSharesByPath($report)[0]->getId(), 1, 1735689600);
			$this->assertSame([$bob], $updated);
		} finally {
			$dispatcher->removeListener(UserShareAccessUpdatedEvent::class, $listener);
		}
	}

	public function testNewVersionMovesTheShareTime(): void {
		$service = $this->createUser('service');
		$alice = $this->createUser('alice');
		$room = $this->createGroupRoom($service);
		$report = Server::get(IRootFolder::class)->getUserFolder($alice)->newFile('report.pdf', '%PDF-1.4 test');
		$this->importer->importMessages(self::APP, $room, [
			$this->text('files', $this->user($alice), '2024-01-05T09:00:00Z', '', fileIds: [$report->getId()]),
		]);

		$result = $this->importer->importMessages(self::APP, $room, [
			new ImportMessage('files', $this->user($alice), new \DateTimeImmutable('2024-01-02T09:00:00Z'), fileIds: [$report->getId()], newVersion: true),
		])[0];

		$this->assertSame(ImportResult::STATUS_OK, $result->status);
		$shares = Server::get(\OCA\Talk\Share\RoomShareProvider::class)->getSharesByPath($report);
		$this->assertSame(strtotime('2024-01-02T09:00:00Z'), $shares[0]->getShareTime()->getTimestamp());
		$attachments = Server::get(\OCA\Talk\Service\AttachmentService::class)->getAttachmentsByType($room, Attachment::TYPE_FILE, 0, 10);
		$this->assertSame([strtotime('2024-01-02T09:00:00Z')], array_map(static fn (Attachment $a): int => $a->getMessageTime(), $attachments));
	}

	public function testLinksAreListedInTheSharedItems(): void {
		$service = $this->createUser('service');
		$room = $this->createGroupRoom($service);
		$linkTimes = static fn (): array => array_map(
			static fn (Attachment $a): int => $a->getMessageTime(),
			Server::get(\OCA\Talk\Service\AttachmentService::class)->getAttachmentsByType($room, Attachment::TYPE_LINK, 0, 10),
		);
		$import = fn (string $time, string $text): string => $this->importer->importMessages(self::APP, $room, [
			new ImportMessage('link', $this->user($service), new \DateTimeImmutable($time), $text, newVersion: true),
		])[0]->status;

		$this->assertSame(ImportResult::STATUS_OK, $import('2024-01-05T09:00:00Z', 'See https://nextcloud.com for more'));
		$this->assertSame([strtotime('2024-01-05T09:00:00Z')], $linkTimes());
		$this->assertSame(ImportResult::STATUS_OK, $import('2024-01-02T09:00:00Z', 'See https://nextcloud.com instead'));
		$this->assertSame([strtotime('2024-01-02T09:00:00Z')], $linkTimes());
		$this->assertSame(ImportResult::STATUS_OK, $import('2024-01-02T09:00:00Z', 'No link'));
		$this->assertSame([], $linkTimes());
	}

	public function testParticipantsWithUserIdInOtherCase(): void {
		$service = $this->createUser('service');
		$alice = $this->createUser('alice');
		$room = $this->createGroupRoom($service);

		$results = $this->importer->setParticipants(self::APP, $room, [new ImportParticipant($alice), new ImportParticipant(strtoupper($alice))]);

		$this->assertSame(['', ImportException::CODE_UNKNOWN_USER], array_map(static fn (ImportResult $r): string => $r->errorCode, $results));
		$this->assertSame([$alice], Server::get(\OCA\Talk\Service\ParticipantService::class)->getParticipantUserIds($this->freshRoom($room)));
	}

	public function testHistoryStartBefore1970IsTheWholeHistory(): void {
		$service = $this->createUser('service');
		$bob = $this->createUser('bob');
		$room = $this->createGroupRoom($service);

		$this->importer->setParticipants(self::APP, $room, [new ImportParticipant($bob, historySince: new \DateTimeImmutable('0001-01-01T00:00:00Z'))]);

		$this->assertSame(0, $this->participant($room, $bob)->getAttendee()->getHistorySince());
	}

	public function testReactionsDontCountForReadMarkers(): void {
		$service = $this->createUser('service');
		$alice = $this->createUser('alice');
		$bob = $this->createUser('bob');
		$room = $this->createGroupRoom($service);
		$written = $this->importer->importMessages(self::APP, $room, [
			$this->text('m1', $this->user($service), '2024-01-02T10:00:00Z', 'One', reactions: [
				new ImportReaction($this->user($service), '👍', new \DateTimeImmutable('2024-01-02T12:00:00Z')),
			]),
			$this->text('m2', $this->user($service), '2024-01-02T11:00:00Z', 'Two'),
		]);
		$this->importer->setParticipants(self::APP, $room, [
			new ImportParticipant($alice, lastRead: new \DateTimeImmutable('2024-01-02T12:30:00Z')),
			new ImportParticipant($bob, historySince: new \DateTimeImmutable('2024-01-02T12:30:00Z'), lastRead: new \DateTimeImmutable('2024-01-01T00:00:00Z')),
		]);

		$this->assertSame($written[1]->id, $this->participant($room, $alice)->getAttendee()->getLastReadMessage());
		$this->assertSame($written[1]->id, $this->participant($room, $bob)->getAttendee()->getLastReadMessage());
	}

	public function testRepeatedParticipantsKeepWhatWasReadInTalk(): void {
		$service = $this->createUser('service');
		$alice = $this->createUser('alice');
		$bob = $this->createUser('bob');
		$room = $this->createGroupRoom($service);
		$participants = [
			new ImportParticipant($alice, lastRead: new \DateTimeImmutable('2024-01-02T09:00:30Z')),
			new ImportParticipant($bob, lastRead: new \DateTimeImmutable('2024-01-02T09:00:30Z')),
		];
		$this->importer->setParticipants(self::APP, $room, $participants);
		$written = $this->importer->importMessages(self::APP, $room, [
			$this->text('m1', $this->user($service), '2024-01-02T09:00:00Z', 'One'),
			$this->text('m2', $this->user($service), '2024-01-02T09:01:00Z', 'Two'),
		]);
		$this->importer->finish(self::APP, $room);
		$this->importer->setParticipants(self::APP, $room, $participants);
		$this->assertSame($written[0]->id, $this->participant($room, $alice)->getAttendee()->getLastReadMessage(), 'nobody read it in Talk, so the source decides');

		Server::get(\OCA\Talk\Service\ParticipantService::class)->updateLastReadMessage($this->participant($room, $alice), $written[1]->id);
		$this->importer->setParticipants(self::APP, $room, $participants);

		$this->assertSame($written[1]->id, $this->participant($room, $alice)->getAttendee()->getLastReadMessage());
		$this->assertSame($written[0]->id, $this->participant($room, $bob)->getAttendee()->getLastReadMessage());

		Server::get(\OCA\Talk\Service\ParticipantService::class)->updateLastReadMessage($this->participant($room, $bob), 0);
		$this->importer->setParticipants(self::APP, $room, $participants);
		$this->assertSame(0, $this->participant($room, $bob)->getAttendee()->getLastReadMessage(), 'marked as unread in Talk');
	}

	public function testListMessagesPages(): void {
		$service = $this->createUser('service');
		$room = $this->createGroupRoom($service);
		$messages = [];
		for ($i = 0; $i < 5; $i++) {
			$messages[] = $this->text('m' . $i, $this->user($service), '2024-01-02T09:0' . $i . ':00Z', 'Message ' . $i);
		}
		$results = $this->importer->importMessages(self::APP, $room, $messages);

		$page1 = $this->importer->listMessages(self::APP, $room, '', 3);
		$this->assertSame(['m0', 'm1', 'm2'], array_column($page1['entries'], 'ref'));
		$this->assertSame((string)$results[2]->id, $page1['next_cursor']);
		$page2 = $this->importer->listMessages(self::APP, $room, $page1['next_cursor'], 3);
		$this->assertSame(['m3', 'm4'], array_column($page2['entries'], 'ref'));
		$this->assertSame('', $page2['next_cursor']);
	}

	public function testParticipantsWhoLeftInTalkAreNotAddedAgain(): void {
		$service = $this->createUser('service');
		$alice = $this->createUser('alice');
		$bob = $this->createUser('bob');
		$room = $this->createGroupRoom($service);
		$participants = [new ImportParticipant($alice), new ImportParticipant($bob)];
		$this->importer->setParticipants(self::APP, $room, $participants);

		$participantService = Server::get(\OCA\Talk\Service\ParticipantService::class);
		$participantService->removeUser($this->freshRoom($room), Server::get(\OCP\IUserManager::class)->get($bob), \OCA\Talk\Events\AAttendeeRemovedEvent::REASON_LEFT);

		$results = $this->importer->setParticipants(self::APP, $room, $participants);
		$this->assertSame([
			[ImportResult::STATUS_OK, ''], [ImportResult::STATUS_CONFLICT, ImportException::CODE_CHANGED],
		], array_map(static fn (ImportResult $r): array => [$r->status, $r->errorCode], $results));
		$this->assertSame([$alice], $participantService->getParticipantUserIds($this->freshRoom($room)));

		$this->importer->setParticipants(self::APP, $room, [new ImportParticipant($alice)]);
		$results = $this->importer->setParticipants(self::APP, $room, $participants);
		$this->assertSame(ImportResult::STATUS_OK, $results[1]->status, 'listed again after the importer had dropped them');
		$userIds = $participantService->getParticipantUserIds($this->freshRoom($room));
		sort($userIds);
		$this->assertSame([$alice, $bob], $userIds);
	}

	public function testImportedReactionsAreReadInOneToOne(): void {
		$alice = $this->createUser('alice');
		$bob = $this->createUser('bob');
		$name = json_encode([$alice, $bob]);
		$room = $this->importer->ensureConversation(self::APP, $this->prefix . '/dm', Room::TYPE_ONE_TO_ONE, $name, '',
			new \DateTimeImmutable('2024-01-01T08:00:00Z'), false, '', '', $alice);
		$this->rooms[] = $room;
		$chatManager = Server::get(ChatManager::class);
		$unread = fn (string $userId): int => $chatManager->getUnreadCount($this->freshRoom($room), $this->participant($room, $userId)->getAttendee()->getLastReadMessage());

		$reactions = [new ImportReaction($this->user($bob), '👍', new \DateTimeImmutable('2024-01-02T09:05:00Z'))];
		$this->importer->importMessages(self::APP, $room, [
			$this->text('m1', $this->user($alice), '2024-01-02T09:00:00Z', 'One', reactions: $reactions),
			$this->text('m2', $this->user($alice), '2024-01-02T09:01:00Z', 'Two', reactions: $reactions),
		]);
		$this->importer->setParticipants(self::APP, $room, [
			new ImportParticipant($alice, lastRead: new \DateTimeImmutable('2024-01-02T10:00:00Z')),
			new ImportParticipant($bob, lastRead: new \DateTimeImmutable('2024-01-02T09:00:30Z')),
		]);
		$this->assertSame(0, $unread($alice));
		$this->assertSame(1, $unread($bob), 'the second message, not its reaction');

		$written = $this->importer->importMessages(self::APP, $room, [
			$this->text('m3', $this->user($alice), '2024-01-03T09:00:00Z', 'Three', reactions: $reactions),
		])[0];
		$this->importer->finish(self::APP, $room);
		$this->assertSame(0, $unread($alice));

		$live = Server::get(ReactionManager::class)->addReactionMessage($this->freshRoom($room), Attendee::ACTOR_USERS, $bob, 'Bob', (int)$written->id, '🎉');
		$this->importer->finish(self::APP, $room);
		$this->assertLessThan((int)$live->getId(), $this->participant($room, $alice)->getAttendee()->getLastReadMessage(), 'a reaction given in Talk does not move the read marker');
	}

	public function testFinishIgnoresALiveReactionInOneToOne(): void {
		$alice = $this->createUser('alice');
		$bob = $this->createUser('bob');
		$room = $this->importer->ensureConversation(self::APP, $this->prefix . '/dm', Room::TYPE_ONE_TO_ONE, json_encode([$alice, $bob]), '',
			new \DateTimeImmutable('2024-01-01T08:00:00Z'), false, '', '', $alice);
		$this->rooms[] = $room;
		$message = $this->importer->importMessages(self::APP, $room, [
			$this->text('m1', $this->user($alice), '2024-01-02T09:00:00Z', 'Imported'),
		])[0];
		$this->importer->setParticipants(self::APP, $room, [new ImportParticipant($alice), new ImportParticipant($bob)]);
		$this->importer->finish(self::APP, $room);

		Server::get(ReactionManager::class)->addReactionMessage($this->freshRoom($room), Attendee::ACTOR_USERS, $bob, 'Bob', $message->id, '🎉');
		$this->importer->finish(self::APP, $room);

		$room = $this->freshRoom($room);
		$this->assertSame($message->id, $room->getLastMessageId());
		$this->assertSame(0, Server::get(RoomFormatter::class)->formatRoom('json', [], $room, $this->participant($room, $alice))['unreadMessages']);
	}

	public function testBannedPeopleAreNotAdded(): void {
		$service = $this->createUser('service');
		$bob = $this->createUser('bob');
		$room = $this->createGroupRoom($service);
		Server::get(BanService::class)->createBan($room, Attendee::ACTOR_USERS, $service, 'Service', Attendee::ACTOR_USERS, $bob, new \DateTime(), '');

		$results = $this->importer->setParticipants(self::APP, $room, [new ImportParticipant($service, Participant::OWNER), new ImportParticipant($bob)]);

		$this->assertSame([ImportResult::STATUS_OK, ImportResult::STATUS_CONFLICT], array_column($results, 'status'));
		$this->assertSame(ImportException::CODE_CHANGED, $results[1]->errorCode);
		$this->expectException(ParticipantNotFoundException::class);
		Server::get(ParticipantService::class)->getParticipant($room, $bob, false);
	}

	public function testParticipantsAddedAgainInTalkStay(): void {
		$service = $this->createUser('service');
		$bob = $this->createUser('bob');
		$room = $this->createGroupRoom($service);
		$this->importer->setParticipants(self::APP, $room, [new ImportParticipant($bob, Participant::MODERATOR)]);

		$participants = Server::get(ParticipantService::class);
		$participants->removeAttendee($this->freshRoom($room), $this->participant($room, $bob), AAttendeeRemovedEvent::REASON_REMOVED);
		$participants->addUsers($this->freshRoom($room), [['actorType' => Attendee::ACTOR_USERS, 'actorId' => $bob, 'displayName' => 'Bob']]);

		$result = $this->importer->setParticipants(self::APP, $room, [new ImportParticipant($bob, Participant::MODERATOR)])[0];
		$this->assertSame(ImportException::CODE_EXISTS, $result->errorCode);
		$this->assertSame(Participant::USER, $this->participant($room, $bob)->getAttendee()->getParticipantType());

		$this->importer->setParticipants(self::APP, $room, []);
		$this->assertSame($bob, $this->participant($room, $bob)->getAttendee()->getActorId());
	}

	public function testSetParticipants(): void {
		$service = $this->createUser('service');
		$alice = $this->createUser('alice');
		$bob = $this->createUser('bob');
		$carol = $this->createUser('carol');
		$room = $this->createGroupRoom($service);
		$written = $this->importer->importMessages(self::APP, $room, [
			$this->text('m1', $this->user($service), '2024-01-02T09:00:00Z', 'Before'),
			$this->text('m2', $this->user($service), '2024-01-03T09:00:00Z', 'After'),
		]);

		// Carol was added by a moderator in Talk
		$liveRoom = $this->freshRoom($room);
		Server::get(\OCA\Talk\Service\ParticipantService::class)->addUsers($liveRoom, [[
			'actorType' => Attendee::ACTOR_USERS,
			'actorId' => $carol,
			'displayName' => $carol,
		]]);

		$this->startRecordingEvents();
		$sideEffects = $this->countSideEffects();
		$results = $this->importer->setParticipants(self::APP, $room, [
			new ImportParticipant($alice, Participant::MODERATOR),
			new ImportParticipant($bob, Participant::USER, new \DateTimeImmutable('2024-01-03T00:00:00Z'), archived: true, muted: true, favorite: true,
				lastRead: new \DateTimeImmutable('2024-01-02T12:00:00Z')),
			new ImportParticipant($carol),
			new ImportParticipant($this->prefix . '-nobody'),
		]);
		$this->assertSame([
			['ok', ''], ['ok', ''], ['conflict', ImportException::CODE_EXISTS], ['error', ImportException::CODE_UNKNOWN_USER],
		], array_map(static fn (ImportResult $r): array => [$r->status, $r->errorCode], $results));
		$this->assertSame([], $this->recordedEvents);
		$this->assertSame($sideEffects, $this->countSideEffects());

		$aliceAttendee = $this->participant($room, $alice)->getAttendee();
		$this->assertSame(Participant::MODERATOR, $aliceAttendee->getParticipantType());
		$this->assertGreaterThanOrEqual($written[1]->id, $aliceAttendee->getLastReadMessage());
		$this->assertSame(0, Server::get(ChatManager::class)->getUnreadCount($this->freshRoom($room), $aliceAttendee->getLastReadMessage()));
		$this->assertSame(0, $aliceAttendee->getHistorySince());

		$bobParticipant = $this->participant($room, $bob);
		$bobAttendee = $bobParticipant->getAttendee();
		$this->assertSame(strtotime('2024-01-03T00:00:00Z'), $bobAttendee->getHistorySince());
		$this->assertSame('2024-01-03T00:00:00+00:00', $bobParticipant->getHistorySince()?->format(\DATE_ATOM));
		$this->assertTrue($bobAttendee->isArchived());
		$this->assertTrue($bobAttendee->isFavorite());
		$this->assertSame(Participant::NOTIFY_NEVER, $bobAttendee->getNotificationLevel());
		$this->assertSame($written[0]->id, $bobAttendee->getLastReadMessage());

		// The service account and alice are not in the list anymore; carol stays
		$this->importer->setParticipants(self::APP, $room, [
			new ImportParticipant($bob, Participant::USER, null, muted: false),
		]);
		$userIds = Server::get(\OCA\Talk\Service\ParticipantService::class)->getParticipantUserIds($this->freshRoom($room));
		sort($userIds);
		$expected = [$bob, $carol];
		sort($expected);
		$this->assertSame($expected, $userIds);
		$bobAttendee = $this->participant($room, $bob)->getAttendee();
		$this->assertSame(0, $bobAttendee->getHistorySince());
		$this->assertSame(Participant::NOTIFY_DEFAULT, $bobAttendee->getNotificationLevel());
		$this->assertTrue($bobAttendee->isArchived(), 'unset state keeps the current value');
	}

	public function testStateChangedInTalkStays(): void {
		$service = $this->createUser('service');
		$bob = $this->createUser('bob');
		$room = $this->createGroupRoom($service);
		$set = fn (bool $value) => $this->importer->setParticipants(self::APP, $room, [new ImportParticipant($bob, archived: $value, muted: $value, favorite: $value)]);
		$state = function () use ($room, $bob): array {
			$attendee = Server::get(AttendeeMapper::class)->findByActor($room->getId(), Attendee::ACTOR_USERS, $bob);
			return [$attendee->isArchived(), $attendee->getNotificationLevel() === Participant::NOTIFY_NEVER, $attendee->isFavorite()];
		};

		$set(true);
		$this->assertSame([true, true, true], $state());

		$participants = Server::get(ParticipantService::class);
		$participants->unarchiveConversation($this->participant($room, $bob));
		$participants->updateNotificationLevel($this->participant($room, $bob), Participant::NOTIFY_ALWAYS);
		$participants->updateFavoriteStatus($this->participant($room, $bob), false);
		$set(true);
		$this->assertSame([false, false, false], $state());

		$set(false);
		$set(true);
		$this->assertSame([true, true, true], $state(), 'changed in the source');
	}

	public function testChangesDropTheCachedPreviews(): void {
		$service = $this->createUser('service');
		$room = $this->createGroupRoom($service);
		$message = fn (string $text, bool $newVersion = false): ImportMessage => new ImportMessage('one', $this->user($service), new \DateTimeImmutable('2024-01-02T09:00:00Z'), $text, newVersion: $newVersion);
		$id = $this->importer->importMessages(self::APP, $room, [$message('Old text')])[0]->id;

		$references = Server::get(IReferenceManager::class);
		$link = Server::get(IURLGenerator::class)->linkToRouteAbsolute('spreed.Page.showCall', ['token' => $room->getToken()]) . '#message_' . $id;
		$changes = [
			'participants' => fn () => $this->importer->setParticipants(self::APP, $room, [new ImportParticipant($this->createUser('bob'))]),
			'new version' => fn () => $this->importer->importMessages(self::APP, $room, [$message('New text', true)]),
			'removal' => fn () => $this->importer->removeMessages(self::APP, $room, ['one']),
		];
		foreach ($changes as $name => $change) {
			$references->resolveReference($link);
			$this->assertNotNull($references->getReferenceFromCache($link), $name);
			$change();
			$this->assertNull($references->getReferenceFromCache($link), $name);
		}
	}

	public function testFinishAfterAFailedOne(): void {
		$service = $this->createUser('service');
		$room = $this->createGroupRoom($service);
		$results = $this->importer->importMessages(self::APP, $room, [
			$this->text('one', $this->user($service), '2024-01-02T09:00:00Z', 'One'),
		]);

		// What a rolled back finish() leaves in the object
		$room->setLastMessageId($results[0]->id);
		$this->importer->finish(self::APP, $room);

		$this->assertSame($results[0]->id, $this->freshRoom($room)->getLastMessageId());
		$this->assertSame('2024-01-02T09:00:00+00:00', $this->freshRoom($room)->getLastActivity()?->format(\DATE_ATOM));
	}

	public function testHiddenHistoryIsNeverUnread(): void {
		$service = $this->createUser('service');
		$bob = $this->createUser('bob');
		$room = $this->createGroupRoom($service);
		$written = $this->importer->importMessages(self::APP, $room, [
			$this->text('m1', $this->user($service), '2024-01-01T09:00:00Z', 'One'),
			$this->text('m2', $this->user($service), '2024-01-02T09:00:00Z', 'Two'),
			$this->text('m3', $this->user($service), '2024-01-05T09:00:00Z', 'Three'),
		]);

		$this->importer->setParticipants(self::APP, $room, [
			new ImportParticipant($bob, historySince: new \DateTimeImmutable('2024-01-03T00:00:00Z'), lastRead: new \DateTimeImmutable('2024-01-01T12:00:00Z')),
		]);

		$attendee = $this->participant($room, $bob)->getAttendee();
		$this->assertSame($written[1]->id, $attendee->getLastReadMessage());
		$this->assertSame(1, Server::get(ChatManager::class)->getUnreadCount($this->freshRoom($room), $attendee->getLastReadMessage()));
	}

	public function testFinishAdvancesReadMarkersOverLaterImports(): void {
		$service = $this->createUser('service');
		$alice = $this->createUser('alice');
		$bob = $this->createUser('bob');
		$room = $this->createGroupRoom($service);
		$first = $this->importer->importMessages(self::APP, $room, [
			$this->text('m1', $this->user($service), '2024-01-02T09:00:00Z', 'One'),
			$this->text('m2', $this->user($service), '2024-01-02T09:01:00Z', 'Two'),
		]);
		$this->importer->finish(self::APP, $room);
		$this->importer->setParticipants(self::APP, $room, [
			new ImportParticipant($alice),
			new ImportParticipant($bob, lastRead: new \DateTimeImmutable('2024-01-02T09:00:30Z')),
		]);
		$this->assertSame($first[0]->id, $this->participant($room, $bob)->getAttendee()->getLastReadMessage());

		$later = $this->importer->importMessages(self::APP, $room, [
			$this->text('m3', $this->user($service), '2024-01-03T09:00:00Z', 'Three'),
		]);
		$this->importer->finish(self::APP, $room);

		$this->assertSame($later[0]->id, $this->participant($room, $alice)->getAttendee()->getLastReadMessage(), 'had read everything imported');
		$this->assertSame($first[0]->id, $this->participant($room, $bob)->getAttendee()->getLastReadMessage(), 'keeps the unread messages of the source');
		$this->assertSame($later[0]->id, $this->freshRoom($room)->getLastMessageId());
	}

	public function testTimesOfOtherTimeZones(): void {
		$service = $this->createUser('service');
		$bob = $this->createUser('bob');
		$room = $this->importer->ensureConversation(self::APP, $this->prefix . '/zone', Room::TYPE_GROUP, 'Other time zone', '',
			new \DateTimeImmutable('2024-01-01T08:00:00+02:00'), false, '', '', $service);
		$this->rooms[] = $room;
		$this->assertSame(strtotime('2024-01-01T06:00:00Z'), $this->freshRoom($room)->getLastActivity()->getTimestamp());

		$written = $this->importer->importMessages(self::APP, $room, [
			$this->text('m1', $this->user($service), '2024-01-02T09:00:00Z', 'One'),
			$this->text('m2', $this->user($service), '2024-01-02T10:30:00Z', 'Two'),
		]);
		$this->importer->setParticipants(self::APP, $room, [
			new ImportParticipant($bob, lastRead: new \DateTimeImmutable('2024-01-02T12:00:00+02:00')),
		]);
		$this->assertSame($written[0]->id, $this->participant($room, $bob)->getAttendee()->getLastReadMessage());
	}

	public function testFirstFinishKeepsUnreadMessagesOfTheSource(): void {
		$service = $this->createUser('service');
		$alice = $this->createUser('alice');
		$bob = $this->createUser('bob');
		$room = $this->createGroupRoom($service);
		$first = $this->importer->importMessages(self::APP, $room, [
			$this->text('m1', $this->user($service), '2024-01-02T09:00:00Z', 'One'),
			$this->text('m2', $this->user($service), '2024-01-02T09:01:00Z', 'Two'),
		]);
		$this->importer->setParticipants(self::APP, $room, [
			new ImportParticipant($service, Participant::OWNER),
			new ImportParticipant($alice),
			new ImportParticipant($bob, lastRead: new \DateTimeImmutable('2024-01-02T09:00:30Z')),
		]);
		$this->assertSame($first[1]->id, $this->participant($room, $service)->getAttendee()->getLastReadMessage(), 'the owner was a participant before the messages');
		$later = $this->importer->importMessages(self::APP, $room, [
			$this->text('m3', $this->user($service), '2024-01-03T09:00:00Z', 'Three'),
		]);
		$this->importer->finish(self::APP, $room);

		$this->assertSame($later[0]->id, $this->participant($room, $service)->getAttendee()->getLastReadMessage(), 'had read everything imported');
		$this->assertSame($later[0]->id, $this->participant($room, $alice)->getAttendee()->getLastReadMessage(), 'had read everything imported');
		$this->assertSame($first[0]->id, $this->participant($room, $bob)->getAttendee()->getLastReadMessage(), 'keeps the unread messages of the source');
	}

	public function testLaterRoundsKeepUnreadMessagesOfTheSource(): void {
		$service = $this->createUser('service');
		$alice = $this->createUser('alice');
		$bob = $this->createUser('bob');
		$room = $this->createGroupRoom($service);
		$this->importer->importMessages(self::APP, $room, [
			$this->text('m1', $this->user($service), '2024-01-02T09:00:00Z', 'One'),
		]);
		$this->importer->setParticipants(self::APP, $room, [
			new ImportParticipant($alice),
			new ImportParticipant($bob, lastRead: new \DateTimeImmutable('2024-01-02T10:00:00Z')),
		]);
		$this->importer->finish(self::APP, $room);

		$later = $this->importer->importMessages(self::APP, $room, [
			$this->text('m2', $this->user($service), '2024-01-03T09:00:00Z', 'Two'),
			$this->text('m3', $this->user($service), '2024-01-03T09:01:00Z', 'Three'),
		]);
		$this->importer->setParticipants(self::APP, $room, [
			new ImportParticipant($alice),
			new ImportParticipant($bob, lastRead: new \DateTimeImmutable('2024-01-03T09:00:30Z')),
		]);
		$this->importer->finish(self::APP, $room);

		$this->assertSame($later[1]->id, $this->participant($room, $alice)->getAttendee()->getLastReadMessage(), 'had read everything imported');
		$this->assertSame($later[0]->id, $this->participant($room, $bob)->getAttendee()->getLastReadMessage(), 'keeps the unread messages of the source');
	}

	public function testMessagesImportedWhileParticipantsAreSetAreRead(): void {
		$service = $this->createUser('service');
		$bob = $this->createUser('bob');
		$room = $this->createGroupRoom($service);
		$this->importer->importMessages(self::APP, $room, [
			$this->text('m1', $this->user($service), '2024-01-02T09:00:00Z', 'One'),
		]);

		// Another worker imports a message after the read marker was chosen
		$later = [];
		$refMapper = $this->getMockBuilder(ImportRefMapper::class)
			->setConstructorArgs([$this->db])
			->onlyMethods(['insert'])
			->getMock();
		$refMapper->method('insert')->willReturnCallback(function (ImportRef $ref) use ($room, $service, &$later): ImportRef {
			$later = $this->importer->importMessages(self::APP, $room, [
				$this->text('m2', $this->user($service), '2024-01-02T09:01:00Z', 'Two'),
			]);
			return Server::get(ImportRefMapper::class)->insert($ref);
		});
		$other = new HistoryImporter(...array_map(
			static fn (\ReflectionParameter $parameter): object => $parameter->getName() === 'refMapper' ? $refMapper : Server::get((string)$parameter->getType()),
			(new \ReflectionMethod(HistoryImporter::class, '__construct'))->getParameters(),
		));
		$other->setParticipants(self::APP, $room, [new ImportParticipant($bob)]);
		$this->importer->finish(self::APP, $room);

		$this->assertSame($later[0]->id, $this->participant($room, $bob)->getAttendee()->getLastReadMessage());
	}

	public function testParallelImportersShareTheReadMarkerState(): void {
		$service = $this->createUser('service');
		$bob = $this->createUser('bob');
		$other = clone $this->importer;
		$room = $this->createGroupRoom($service);
		$written = $this->importer->importMessages(self::APP, $room, [
			$this->text('m1', $this->user($service), '2024-01-02T09:00:00Z', 'One'),
			$this->text('m2', $this->user($service), '2024-01-02T09:01:00Z', 'Two'),
		]);
		$other->setParticipants(self::APP, $room, [new ImportParticipant($bob, lastRead: new \DateTimeImmutable('2024-01-02T09:00:30Z'))]);
		$this->importer->importMessages(self::APP, $room, [
			$this->text('m3', $this->user($service), '2024-01-02T09:02:00Z', 'Three'),
		]);
		$this->importer->finish(self::APP, $room);

		$this->assertSame($written[0]->id, $this->participant($room, $bob)->getAttendee()->getLastReadMessage());
	}
}
