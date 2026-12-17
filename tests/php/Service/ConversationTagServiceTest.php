<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 Nextcloud GmbH and Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\Talk\Tests\php\Service;

use OCA\Talk\Model\ConversationTag;
use OCA\Talk\Model\ConversationTagMapper;
use OCA\Talk\Service\ConversationTagService;
use OCP\AppFramework\Db\DoesNotExistException;
use OCP\IL10N;
use PHPUnit\Framework\MockObject\MockObject;
use Test\TestCase;

class ConversationTagServiceTest extends TestCase {
	protected ConversationTagMapper&MockObject $mapper;
	protected ConversationTagService $service;

	public function setUp(): void {
		parent::setUp();

		$this->mapper = $this->createMock(ConversationTagMapper::class);
		$this->service = new ConversationTagService(
			$this->mapper,
			$this->createMock(IL10N::class),
		);
	}

	public function testDeletesCustomTagWhenNoConversationKeepsIt(): void {
		$tag = $this->createMock(ConversationTag::class);
		$tag->method('getType')->willReturn(ConversationTag::TYPE_CUSTOM);

		$this->mapper->expects($this->once())
			->method('findById')
			->with('12', 'alice')
			->willReturn($tag);
		$this->mapper->expects($this->once())
			->method('isTagAssignedToUser')
			->with('12', 'alice')
			->willReturn(false);
		$this->mapper->expects($this->once())
			->method('delete')
			->with($tag);

		$this->service->deleteUnusedCustomTags('alice', '["12","7"]', ['7']);
	}

	public function testKeepsCustomTagStillAssignedToAnotherConversation(): void {
		$tag = $this->createMock(ConversationTag::class);
		$tag->method('getType')->willReturn(ConversationTag::TYPE_CUSTOM);

		$this->mapper->method('findById')->willReturn($tag);
		$this->mapper->expects($this->once())
			->method('isTagAssignedToUser')
			->willReturn(true);
		$this->mapper->expects($this->never())
			->method('delete');

		$this->service->deleteUnusedCustomTags('alice', '["12"]', []);
	}

	public function testDoesNotDeleteBuiltInTags(): void {
		$tag = $this->createMock(ConversationTag::class);
		$tag->method('getType')->willReturn(ConversationTag::TYPE_FAVORITES);

		$this->mapper->method('findById')->willReturn($tag);
		$this->mapper->expects($this->never())->method('isTagAssignedToUser');
		$this->mapper->expects($this->never())->method('delete');

		$this->service->deleteUnusedCustomTags('alice', '["1"]', []);
	}

	public function testIgnoresMissingTags(): void {
		$this->mapper->method('findById')->willThrowException(new DoesNotExistException('missing'));
		$this->mapper->expects($this->never())->method('delete');

		$this->service->deleteUnusedCustomTags('alice', '["9"]', []);
	}

	public function testDoesNothingWhenNoTagWasRemoved(): void {
		$this->mapper->expects($this->never())->method('findById');
		$this->mapper->expects($this->never())->method('delete');

		$this->service->deleteUnusedCustomTags('alice', '["7"]', ['7']);
	}

	public function testIgnoresUnreadableStoredTagIds(): void {
		$this->mapper->expects($this->never())->method('findById');
		$this->mapper->expects($this->never())->method('delete');

		$this->service->deleteUnusedCustomTags('alice', 'not-json', []);
	}
}
