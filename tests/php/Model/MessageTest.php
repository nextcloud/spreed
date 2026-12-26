<?php

declare(strict_types=1);
/**
 * SPDX-FileCopyrightText: 2026 Nextcloud GmbH and Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\Talk\Tests\php\Model;

use OCA\Talk\Chat\ChatManager;
use OCA\Talk\Model\Attendee;
use OCA\Talk\Model\Message;
use OCA\Talk\Room;
use OCP\Comments\IComment;
use OCP\IL10N;
use PHPUnit\Framework\Attributes\DataProvider;
use Test\TestCase;

class MessageTest extends TestCase {
	public static function dataIsReplyable(): array {
		return [
			'user' => [Attendee::ACTOR_USERS, ChatManager::VERB_MESSAGE, true],
			'matrix user' => [Attendee::ACTOR_MATRIX, ChatManager::VERB_MESSAGE, true],
			'matrix attachment' => [Attendee::ACTOR_MATRIX, ChatManager::VERB_OBJECT_SHARED, true],
			'deleted message of matrix user' => [Attendee::ACTOR_MATRIX, ChatManager::VERB_MESSAGE_DELETED, false],
			'bridged' => [Attendee::ACTOR_BRIDGED, ChatManager::VERB_MESSAGE, false],
		];
	}

	#[DataProvider('dataIsReplyable')]
	public function testIsReplyable(string $actorType, string $messageType, bool $expected): void {
		$message = new Message($this->createMock(Room::class), null, null, $this->createMock(IL10N::class));
		$message->setActor($actorType, 'actor', 'Actor');
		$message->setMessageType($messageType);

		self::assertSame($expected, $message->isReplyable());
	}

	public static function dataMatrixAuthenticated(): array {
		return [
			'confirmed key' => [[Message::METADATA_MATRIX_AUTHENTICATED => true], ['matrixAuthenticated' => true]],
			'forwarded or backed up key' => [[Message::METADATA_MATRIX_AUTHENTICATED => false], ['matrixAuthenticated' => false]],
			'not encrypted' => [[], null],
		];
	}

	#[DataProvider('dataMatrixAuthenticated')]
	public function testMatrixAuthenticatedIsExposed(array $metaData, ?array $expected): void {
		$comment = $this->createMock(IComment::class);
		$comment->method('getId')->willReturn('42');
		$comment->method('getCreationDateTime')->willReturn(new \DateTime('@1700000000'));
		$comment->method('getReactions')->willReturn([]);
		$comment->method('getMetaData')->willReturn($metaData);
		$message = new Message($this->createMock(Room::class), null, $comment, $this->createMock(IL10N::class));
		$message->setActor(Attendee::ACTOR_MATRIX, '@bob:example.org', 'Bob');
		$message->setMessageType(ChatManager::VERB_MESSAGE);
		$message->setMetaData($metaData);

		self::assertSame($expected, $message->toArray('json', null)['metaData'] ?? null);
	}
}
