<?php

declare(strict_types=1);
/**
 * SPDX-FileCopyrightText: 2026 Nextcloud GmbH and Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\Talk\Matrix\Client\Model;

final readonly class Member {
	public const string JOIN = 'join';
	public const string LEAVE = 'leave';
	public const string INVITE = 'invite';
	public const string BAN = 'ban';
	public const string KNOCK = 'knock';

	public function __construct(
		public string $userId,
		public string $membership,
		public ?string $displayName = null,
		public ?string $avatarUrl = null,
	) {
	}

	public static function fromEvent(Event $event): self {
		return new self(
			(string)$event->stateKey,
			is_string($event->content['membership'] ?? null) ? $event->content['membership'] : self::LEAVE,
			is_string($event->content['displayname'] ?? null) ? $event->content['displayname'] : null,
			is_string($event->content['avatar_url'] ?? null) && $event->content['avatar_url'] !== '' ? $event->content['avatar_url'] : null,
		);
	}

	public function isJoined(): bool {
		return $this->membership === self::JOIN;
	}

	public function isInvited(): bool {
		return $this->membership === self::INVITE;
	}

	/** Display name with the user id as fallback, never empty */
	public function getName(): string {
		$name = trim((string)$this->displayName);
		return $name !== '' ? $name : $this->userId;
	}
}
