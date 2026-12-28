<?php

declare(strict_types=1);
/**
 * SPDX-FileCopyrightText: 2026 Nextcloud GmbH and Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\Talk\Tests\php\Matrix\BackgroundJob;

use OCA\Talk\Exceptions\RoomNotFoundException;
use OCA\Talk\Manager;
use OCA\Talk\Matrix\BackgroundJob\MatrixAttachmentDownload;
use OCA\Talk\Matrix\Service\AttachmentLoader;
use OCA\Talk\Room;
use OCP\AppFramework\Utility\ITimeFactory;
use PHPUnit\Framework\MockObject\MockObject;
use Test\TestCase;

class MatrixAttachmentDownloadTest extends TestCase {
	private Manager&MockObject $manager;
	private AttachmentLoader&MockObject $attachmentLoader;
	private MatrixAttachmentDownload $job;

	public function setUp(): void {
		parent::setUp();
		$this->manager = $this->createMock(Manager::class);
		$this->attachmentLoader = $this->createMock(AttachmentLoader::class);
		$this->job = new MatrixAttachmentDownload($this->createMock(ITimeFactory::class), $this->manager, $this->attachmentLoader);
	}

	public function testLoadsTheAttachments(): void {
		$room = $this->createMock(Room::class);
		$this->manager->method('getRoomById')->with(23)->willReturn($room);
		$this->attachmentLoader->expects(self::once())->method('loadInBackground')->with($room, [12, 11]);

		self::invokePrivate($this->job, 'run', [MatrixAttachmentDownload::argument(23, [12, 11])]);
	}

	public function testDeletedConversation(): void {
		$this->manager->method('getRoomById')->willThrowException(new RoomNotFoundException());
		$this->attachmentLoader->expects(self::never())->method('loadInBackground');

		self::invokePrivate($this->job, 'run', [MatrixAttachmentDownload::argument(23, [11])]);
	}
}
