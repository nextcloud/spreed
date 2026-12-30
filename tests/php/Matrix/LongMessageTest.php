<?php

declare(strict_types=1);
/**
 * SPDX-FileCopyrightText: 2026 Nextcloud GmbH and Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\Talk\Tests\php\Matrix;

use OCA\Talk\Chat\ChatManager;
use OCA\Talk\Chat\CommentsManager;
use OCA\Talk\Matrix\Model\EventMap;
use OCA\Talk\Matrix\Service\SendService;
use OCA\Talk\Matrix\Sync\MessageSyncService;
use OCP\Comments\IComment;
use OCP\Server;
use PHPUnit\Framework\Attributes\Group;
use Test\TestCase;

/**
 * The comments manager of the server only loads messages up to 1000 characters.
 * Mocks do not have that limit, so the services are used with the real manager.
 */
#[Group('DB')]
class LongMessageTest extends TestCase {
	protected CommentsManager $commentsManager;
	protected IComment $comment;

	public function setUp(): void {
		parent::setUp();
		$this->commentsManager = Server::get(CommentsManager::class);
		$this->comment = $this->commentsManager->create('users', 'alice', 'chat', '1');
		$this->comment->setVerb(ChatManager::VERB_MESSAGE);
		$this->comment->setMessage(str_repeat('a', IComment::MAX_MESSAGE_LENGTH + 1), ChatManager::MAX_CHAT_LENGTH);
		$this->commentsManager->save($this->comment);
		$this->commentsManager->removeFromCache($this->comment->getId());
	}

	public function tearDown(): void {
		$this->commentsManager->delete($this->comment->getId());
		parent::tearDown();
	}

	public function testSyncLoadsLongMessage(): void {
		$eventMap = new EventMap();
		$eventMap->setCommentId((int)$this->comment->getId());

		$comment = self::invokePrivate(Server::get(MessageSyncService::class), 'getComment', [$eventMap]);

		self::assertSame($this->comment->getMessage(), $comment?->getMessage());
	}

	public function testReplyToLongMessageLoadsParent(): void {
		$reply = $this->commentsManager->create('users', 'alice', 'chat', '1');
		$reply->setParentId($this->comment->getId());

		$parent = self::invokePrivate(Server::get(SendService::class), 'getParentComment', [$reply]);

		self::assertSame($this->comment->getMessage(), $parent?->getMessage());
	}
}
