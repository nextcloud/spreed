<?php

declare(strict_types=1);
/**
 * SPDX-FileCopyrightText: 2026 Nextcloud GmbH and Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\Talk\Tests\php\Chat;

use OCA\Talk\Chat\MessageParser;
use OCA\Talk\Exceptions\ParticipantNotFoundException;
use OCA\Talk\Matrix\Model\MatrixMemberMapper;
use OCA\Talk\Model\Attendee;
use OCA\Talk\Model\Message;
use OCA\Talk\Participant;
use OCA\Talk\Room;
use OCA\Talk\Service\BotService;
use OCA\Talk\Service\ParticipantService;
use OCP\Comments\IComment;
use OCP\EventDispatcher\IEventDispatcher;
use OCP\IL10N;
use OCP\IUserManager;
use PHPUnit\Framework\Attributes\DataProvider;
use Test\TestCase;

class MessageParserTest extends TestCase {
	public static function dataAddActorRole(): array {
		return [
			'owner' => [Room::TYPE_GROUP, Participant::OWNER, Message::ACTOR_ROLE_OWNER],
			'moderator' => [Room::TYPE_PUBLIC, Participant::MODERATOR, Message::ACTOR_ROLE_MODERATOR],
			'guest moderator' => [Room::TYPE_PUBLIC, Participant::GUEST_MODERATOR, Message::ACTOR_ROLE_MODERATOR],
			'user' => [Room::TYPE_GROUP, Participant::USER, null],
			'guest' => [Room::TYPE_PUBLIC, Participant::GUEST, null],
			'not stored' => [Room::TYPE_GROUP, null, null],
			'one-to-one' => [Room::TYPE_ONE_TO_ONE, Participant::OWNER, null],
			'former one-to-one' => [Room::TYPE_ONE_TO_ONE_FORMER, Participant::OWNER, null],
			'changelog' => [Room::TYPE_CHANGELOG, Participant::OWNER, null],
			'note to self' => [Room::TYPE_NOTE_TO_SELF, Participant::OWNER, null],
		];
	}

	#[DataProvider('dataAddActorRole')]
	public function testAddActorRole(int $roomType, ?int $participantType, ?string $expected): void {
		$parser = new MessageParser(
			$this->createMock(IEventDispatcher::class),
			$this->createMock(IUserManager::class),
			$this->createMock(ParticipantService::class),
			$this->createMock(BotService::class),
			$this->createMock(MatrixMemberMapper::class),
		);
		$room = $this->createMock(Room::class);
		$room->method('getType')->willReturn($roomType);

		$metaData = $participantType === null ? [] : [Message::METADATA_ACTOR_PARTICIPANT_TYPE => $participantType];
		$actual = self::invokePrivate($parser, 'addActorRole', [$room, $metaData]);
		$this->assertSame($expected, $actual[Message::METADATA_ACTOR_ROLE] ?? null);
	}

	public function testNamesOfFormerMatrixMembers(): void {
		$participantService = $this->createMock(ParticipantService::class);
		$participantService->method('getParticipantByActor')->willThrowException(new ParticipantNotFoundException());
		$memberMapper = $this->createMock(MatrixMemberMapper::class);
		$memberMapper->expects($this->exactly(3))
			->method('getDisplayName')
			->willReturnMap([
				['100', '@bob:example.org', 'Bob'],
				['200', '@bob:example.org', 'Bobby'],
				['100', '@carol:example.org', null],
			]);
		$parser = new MessageParser(
			$this->createMock(IEventDispatcher::class),
			$this->createMock(IUserManager::class),
			$participantService,
			$this->createMock(BotService::class),
			$memberMapper,
		);
		$getName = function (int $roomId, string $objectId, string $mxid) use ($parser): string {
			$room = $this->createMock(Room::class);
			$room->method('getId')->willReturn($roomId);
			$room->method('getObjectId')->willReturn($objectId);
			$message = new Message($room, null, $this->createMock(IComment::class), $this->createMock(IL10N::class));
			return self::invokePrivate($parser, 'getActorInformation', [$message, Attendee::ACTOR_MATRIX, $mxid])[2];
		};

		$this->assertSame('Bob', $getName(1, '100', '@bob:example.org'));
		$this->assertSame('Bob', $getName(1, '100', '@bob:example.org'), 'Display name is cached');
		$this->assertSame('Bobby', $getName(2, '200', '@bob:example.org'), 'Names are set per Matrix room');
		$this->assertSame('@carol:example.org', $getName(1, '100', '@carol:example.org'));
	}
}
