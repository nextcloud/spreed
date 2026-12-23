<?php

declare(strict_types=1);
/**
 * SPDX-FileCopyrightText: 2026 Nextcloud GmbH and Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\Talk\Matrix\Client\Model;

/**
 * Current state of a room, built by applying state events in order
 */
final class RoomState {
	public ?string $name = null;
	public ?string $topic = null;
	public ?string $canonicalAlias = null;
	public ?string $avatarUrl = null;
	public ?string $roomType = null;
	public string $creator = '';
	/** Time of m.room.create in milliseconds, 0 when it is unknown */
	public int $createdAt = 0;
	/** @var list<string> Creators with the creator level, since room version 12 */
	public array $creators = [];
	public bool $encrypted = false;
	/** Algorithm of m.room.encryption, empty when it is missing */
	public string $encryptionAlgorithm = '';
	/** Room key rotation of m.room.encryption, null for the default */
	public ?int $rotationPeriodMs = null;
	public ?int $rotationPeriodMsgs = null;
	/** @var array<string, mixed> */
	public array $powerLevels = [];
	/** @var array<string, Member> */
	private array $members = [];

	public function __construct(
		public readonly string $roomId,
	) {
	}

	/** @param iterable<Event> $events */
	public function applyAll(iterable $events): void {
		foreach ($events as $event) {
			$this->apply($event);
		}
	}

	public function apply(Event $event): void {
		if (!$event->isState()) {
			return;
		}

		$content = $event->content;
		switch ($event->type) {
			case 'm.room.create':
				$this->roomType = is_string($content['type'] ?? null) ? $content['type'] : null;
				$this->creator = is_string($content['creator'] ?? null) ? $content['creator'] : $event->sender;
				$this->createdAt = max(0, $event->originServerTs);
				$this->creators = [];
				$version = is_string($content['room_version'] ?? null) ? $content['room_version'] : '1';
				if (!in_array($version, ['1', '2', '3', '4', '5', '6', '7', '8', '9', '10', '11'], true)) {
					$additional = is_array($content['additional_creators'] ?? null) ? $content['additional_creators'] : [];
					$this->creators = array_values(array_unique([$event->sender, ...array_filter($additional, static fn (mixed $creator): bool => is_string($creator))]));
				}
				break;
			case 'm.room.encryption':
				// Encryption can not be turned off again, an unknown algorithm only stops sending
				$this->encrypted = true;
				$this->encryptionAlgorithm = is_string($content['algorithm'] ?? null) ? mb_substr($content['algorithm'], 0, 255) : '';
				$this->rotationPeriodMs = is_int($content['rotation_period_ms'] ?? null) && $content['rotation_period_ms'] > 0 ? $content['rotation_period_ms'] : null;
				$this->rotationPeriodMsgs = is_int($content['rotation_period_msgs'] ?? null) && $content['rotation_period_msgs'] > 0 ? $content['rotation_period_msgs'] : null;
				break;
			case 'm.room.power_levels':
				$this->powerLevels = $content;
				break;
			case 'm.room.name':
				$name = is_string($content['name'] ?? null) ? trim($content['name']) : '';
				$this->name = $name !== '' ? $name : null;
				break;
			case 'm.room.topic':
				$topic = is_string($content['topic'] ?? null) ? trim($content['topic']) : '';
				$this->topic = $topic !== '' ? $topic : null;
				break;
			case 'm.room.avatar':
				$this->avatarUrl = is_string($content['url'] ?? null) && $content['url'] !== '' ? $content['url'] : null;
				break;
			case 'm.room.canonical_alias':
				$this->canonicalAlias = is_string($content['alias'] ?? null) && $content['alias'] !== '' ? $content['alias'] : null;
				break;
			case 'm.room.member':
				$member = Member::fromEvent($event);
				$known = $this->members[$member->userId] ?? null;
				if ($member->membership === Member::LEAVE && $known === null) {
					break;
				}
				if (!$member->isJoined() && $member->displayName === null) {
					// Mostly left out when somebody leaves or is removed, their messages still need it
					$member = new Member($member->userId, $member->membership, $known?->displayName, $member->avatarUrl);
				}
				$this->members[$member->userId] = $member;
				break;
		}
	}

	public function getPowerLevels(): PowerLevels {
		return new PowerLevels($this->powerLevels, $this->creator, $this->creators);
	}

	/**
	 * Rooms without a type are conversations, typed rooms such as spaces
	 * serve other purposes and are not mirrored
	 */
	public function isConversation(): bool {
		return $this->roomType === null;
	}

	/** @return array<string, Member> */
	public function getMembers(): array {
		return $this->members;
	}
}
