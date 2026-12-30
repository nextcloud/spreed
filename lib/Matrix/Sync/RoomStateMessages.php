<?php

declare(strict_types=1);
/**
 * SPDX-FileCopyrightText: 2026 Nextcloud GmbH and Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\Talk\Matrix\Sync;

use OCA\Talk\Matrix\Client\Model\Event;
use OCA\Talk\Matrix\Client\Model\Member;
use OCA\Talk\Matrix\Client\Model\PowerLevels;
use OCA\Talk\Matrix\Client\Util\Canonical;
use OCA\Talk\Matrix\Model\Account;
use OCA\Talk\Matrix\Model\MatrixRoom;
use OCA\Talk\Model\Attendee;
use OCA\Talk\Participant;

/**
 * System messages about changes of a Matrix room, like the ones Talk posts for
 * its own conversations. What changed is only known from the previous content
 * the homeserver adds to the event.
 *
 * `quote` is the Matrix event the message is about.
 *
 * @psalm-type SystemMessage = array{message: string, parameters: array<string, string>, quote?: string}
 */
final class RoomStateMessages {
	/** The creation is missing here, the mirroring posts its message before the history is loaded */
	public const EVENT_TYPES = [
		...self::EVENT_TYPES_WITH_TEXT,
		'm.room.encryption',
		'm.room.guest_access',
		'm.room.history_visibility',
		'm.room.join_rules',
		'm.room.pinned_events',
		'm.room.power_levels',
		'm.room.server_acl',
		'm.room.tombstone',
		'm.space.child',
		'm.space.parent',
	];
	/** Their message is hidden when the event is redacted, only the last one of an event can contain text of a user */
	public const EVENT_TYPES_WITH_TEXT = [
		'm.room.avatar',
		'm.room.canonical_alias',
		'm.room.member',
		'm.room.name',
		'm.room.third_party_invite',
		'm.room.topic',
	];

	private const MAX_NAME_LENGTH = 255;

	/**
	 * @param array<string, Account> $accounts Linked accounts of the members, indexed by Matrix user id
	 * @return list<SystemMessage> Empty when there is nothing to tell
	 */
	public static function fromEvent(Event $event, MatrixRoom $matrixRoom, array $accounts): array {
		if ($event->redacted) {
			return [];
		}
		if ($event->type === 'm.room.member') {
			return self::fromMember($event, $matrixRoom, $accounts);
		}
		if ($event->stateKey === '') {
			return self::fromRoomState($event, $matrixRoom, $accounts);
		}

		// One for each invited person or connected room
		return match ($event->type) {
			'm.room.third_party_invite' => self::fromEmailInvitation($event),
			'm.space.child' => self::fromSpace($event, 'space_conversation_added', 'space_conversation_removed'),
			'm.space.parent' => self::fromSpace($event, 'space_set', 'space_removed'),
			default => [],
		};
	}

	/**
	 * Homeservers always set the rules for joining and guests, the visibility of the
	 * history and the permissions when creating a room, only later changes are told.
	 *
	 * @param array<string, Account> $accounts
	 * @return list<SystemMessage>
	 */
	private static function fromRoomState(Event $event, MatrixRoom $matrixRoom, array $accounts): array {
		return match ($event->type) {
			'm.room.name' => self::fromName($event),
			'm.room.topic' => self::fromSetting($event, 'topic', 'description_set', 'description_removed'),
			'm.room.avatar' => self::fromSetting($event, 'url', 'avatar_set', 'avatar_removed'),
			'm.room.power_levels' => self::fromPowerLevels($event, $matrixRoom, $accounts),
			'm.room.canonical_alias' => self::fromAddresses($event),
			'm.room.encryption' => self::getText($event->prevContent, 'algorithm') === '' ? [self::message('encryption_enabled')] : [],
			'm.room.guest_access' => self::fromRule($event, 'guest_access', ['can_join', 'forbidden'], 'guest_access_changed', 'access'),
			'm.room.history_visibility' => self::fromRule($event, 'history_visibility', ['world_readable', 'shared', 'invited', 'joined'], 'history_visibility_changed', 'visibility'),
			'm.room.join_rules' => self::fromRule($event, 'join_rule', ['public', 'invite', 'knock', 'restricted', 'knock_restricted', 'private'], 'join_rule_changed', 'rule'),
			'm.room.pinned_events' => self::fromPinnedEvents($event),
			'm.room.server_acl' => !self::isSame($event->content, $event->prevContent) ? [self::message('allowed_servers_changed')] : [],
			'm.room.tombstone' => $event->prevContent === null ? [self::message('conversation_upgraded')] : [],
			default => [],
		};
	}

	/**
	 * @param array<string, string> $parameters
	 * @return SystemMessage
	 */
	private static function message(string $message, array $parameters = []): array {
		return ['message' => $message, 'parameters' => $parameters];
	}

	/**
	 * @param list<string> $known
	 * @return list<SystemMessage>
	 */
	private static function fromRule(Event $event, string $key, array $known, string $message, string $parameter): array {
		$value = self::getChangedValue($event, $key, $known);
		return $value !== null ? [self::message($message, [$parameter => $value])] : [];
	}

	/**
	 * @param list<string> $known
	 * @return ?string Null when it was not changed or is unknown
	 */
	private static function getChangedValue(Event $event, string $key, array $known): ?string {
		$value = self::getText($event->content, $key);
		return $event->prevContent !== null && $value !== self::getText($event->prevContent, $key) && in_array($value, $known, true) ? $value : null;
	}

	/** @return list<SystemMessage> */
	private static function fromAddresses(Event $event): array {
		$old = self::getName($event->prevContent, 'alias');
		$new = self::getName($event->content, 'alias');
		if ($old !== $new) {
			return [$new !== '' ? self::message('address_set', ['address' => $new]) : self::message('address_removed', ['address' => $old])];
		}
		return self::isSame($event->content['alt_aliases'] ?? [], $event->prevContent['alt_aliases'] ?? []) ? [] : [self::message('other_addresses_changed')];
	}

	/** @return list<SystemMessage> */
	private static function fromEmailInvitation(Event $event): array {
		$old = self::getName($event->prevContent, 'display_name');
		$new = self::getName($event->content, 'display_name');
		return match (true) {
			$old === $new => [],
			$new !== '' => [self::message('email_invited', ['name' => $new])],
			default => [self::message('email_invitation_withdrawn', ['name' => $old])],
		};
	}

	/** @return list<SystemMessage> */
	private static function fromPinnedEvents(Event $event): array {
		$old = self::getPinnedEvents($event->prevContent);
		$new = self::getPinnedEvents($event->content);
		$messages = [];
		// Clients change one at a time
		$pinEvents = ['matrix_message_pinned' => array_diff($new, $old), 'matrix_message_unpinned' => array_diff($old, $new)];
		foreach ($pinEvents as $message => $eventIds) {
			if ($eventIds !== []) {
				$messages[] = [...self::message($message), 'quote' => end($eventIds)];
			}
		}
		return $messages;
	}

	/**
	 * @param ?array<string, mixed> $content
	 * @return list<string>
	 */
	private static function getPinnedEvents(?array $content): array {
		$pinned = $content['pinned'] ?? null;
		return is_array($pinned) ? array_values(array_filter($pinned, is_string(...))) : [];
	}

	/**
	 * Rooms are connected as long as there are servers to reach the other one
	 *
	 * @return list<SystemMessage>
	 */
	private static function fromSpace(Event $event, string $added, string $removed): array {
		$old = ($event->prevContent['via'] ?? []) !== [];
		$new = ($event->content['via'] ?? []) !== [];
		return $old !== $new ? [self::message($new ? $added : $removed)] : [];
	}

	/**
	 * @param array<string, Account> $accounts
	 * @return list<SystemMessage>
	 */
	private static function fromMember(Event $event, MatrixRoom $matrixRoom, array $accounts): array {
		$userId = (string)$event->stateKey;
		if ($userId === '') {
			return [];
		}
		$member = Member::fromEvent($event);
		$previous = $event->prevContent !== null ? Member::fromEvent(new Event('', $event->type, '', $event->prevContent, $userId)) : null;

		$before = $previous?->membership;
		$isSelf = $event->sender === $userId;
		if ($member->membership === Member::JOIN && $before === Member::JOIN) {
			return self::fromProfile($event, $userId, $accounts);
		}
		if ($member->membership === $before) {
			return [];
		}

		$message = match ($member->membership) {
			// The creator joins right after creating the room
			Member::JOIN => $before === null && $userId === $matrixRoom->getCreator() ? null : 'user_added',
			Member::INVITE => 'federated_user_added',
			Member::LEAVE => match ($before) {
				Member::JOIN, null => 'user_removed',
				Member::INVITE => $isSelf ? 'federated_user_removed' : 'invitation_withdrawn',
				Member::KNOCK => $isSelf ? 'join_request_withdrawn' : 'join_request_declined',
				Member::BAN => 'user_unbanned',
				default => null,
			},
			Member::BAN => 'user_banned',
			Member::KNOCK => 'join_requested',
			default => null,
		};
		if ($message === null) {
			return [];
		}

		$parameter = str_starts_with($message, 'federated_') ? 'federated_user' : 'user';
		$result = self::aboutUser($message, $parameter, $userId, $accounts, $member->displayName ?? $previous?->displayName);
		$reason = mb_substr((string)preg_replace('/\s+/u', ' ', self::getText($event->content, 'reason')), 0, self::MAX_NAME_LENGTH);
		if ($reason !== '') {
			$result['parameters']['reason'] = $reason;
		}
		return [$result];
	}

	/**
	 * @param array<string, Account> $accounts
	 * @return list<SystemMessage>
	 */
	private static function fromProfile(Event $event, string $userId, array $accounts): array {
		$messages = [];
		$oldName = self::getName($event->prevContent, 'displayname');
		$newName = self::getName($event->content, 'displayname');
		$oldAvatar = self::getText($event->prevContent, 'avatar_url');
		$newAvatar = self::getText($event->content, 'avatar_url');
		if ($oldAvatar !== $newAvatar) {
			$messages[] = self::aboutUser($newAvatar !== '' ? 'user_avatar_set' : 'user_avatar_removed', 'user', $userId, $accounts, $newName);
		}
		if ($oldName !== $newName) {
			$message = self::aboutUser(match (true) {
				$oldName === '' => 'user_name_set',
				$newName === '' => 'user_name_removed',
				default => 'user_name_changed',
			}, 'user', $userId, $accounts, $newName);
			$message['parameters'] += ['oldName' => $oldName, 'newName' => $newName];
			$messages[] = $message;
		}
		return $messages;
	}

	/** @return list<SystemMessage> */
	private static function fromName(Event $event): array {
		$oldName = self::getName($event->prevContent, 'name');
		$newName = self::getName($event->content, 'name');
		return match (true) {
			$oldName === $newName => [],
			$oldName === '' => [self::message('conversation_name_set', ['newName' => $newName])],
			$newName === '' => [self::message('conversation_name_removed', ['oldName' => $oldName])],
			default => [self::message('conversation_renamed', ['newName' => $newName, 'oldName' => $oldName])],
		};
	}

	/** @return list<SystemMessage> */
	private static function fromSetting(Event $event, string $key, string $set, string $removed): array {
		$old = self::getText($event->prevContent, $key);
		$new = self::getText($event->content, $key);
		if ($old === $new) {
			return [];
		}
		return [self::message($new !== '' ? $set : $removed)];
	}

	/**
	 * @param array<string, Account> $accounts
	 * @return list<SystemMessage>
	 */
	private static function fromPowerLevels(Event $event, MatrixRoom $matrixRoom, array $accounts): array {
		if ($event->prevContent === null) {
			// Part of creating the room
			return [];
		}
		$creator = (string)$matrixRoom->getCreator();
		$old = new PowerLevels($event->prevContent, $creator, $matrixRoom->getCreatorsArray());
		$new = new PowerLevels($event->content, $creator, $matrixRoom->getCreatorsArray());

		$messages = [];
		$users = array_unique(array_merge(array_keys(self::getUserLevels($event->prevContent)), array_keys(self::getUserLevels($event->content))));
		foreach ($users as $userId) {
			$userId = (string)$userId;
			$oldType = RoomSyncService::getParticipantType($old->getUserLevel($userId));
			$newType = RoomSyncService::getParticipantType($new->getUserLevel($userId));
			if ($oldType === $newType) {
				continue;
			}
			$message = match (true) {
				$newType === Participant::OWNER => 'owner_promoted',
				$oldType === Participant::OWNER => 'owner_demoted',
				$newType === Participant::MODERATOR => 'moderator_promoted',
				default => 'moderator_demoted',
			};
			$messages[] = self::aboutUser($message, 'user', $userId, $accounts);
		}

		$rest = static fn (array $content): array => array_diff_key($content, ['users' => true]);
		if (!self::isSame($rest($event->content), $rest($event->prevContent)) || ($messages === [] && !self::isSame($event->content, $event->prevContent))) {
			$messages[] = self::message('permissions_changed');
		}
		return $messages;
	}

	/**
	 * @param array<string, Account> $accounts
	 * @param ?string $displayName Name for members who are no participant anymore
	 * @return SystemMessage
	 */
	private static function aboutUser(string $message, string $parameter, string $userId, array $accounts, ?string $displayName = null): array {
		if (isset($accounts[$userId])) {
			return ['message' => $message, 'parameters' => [
				$parameter => $accounts[$userId]->getUserId(),
				'type' => Attendee::ACTOR_USERS,
			]];
		}
		return ['message' => $message, 'parameters' => [
			$parameter => $userId,
			'type' => Attendee::ACTOR_MATRIX,
			'name' => mb_substr(mb_trim((string)$displayName), 0, self::MAX_NAME_LENGTH),
		]];
	}

	/** The order of the keys has no meaning */
	private static function isSame(mixed $a, mixed $b): bool {
		return Canonical::encode($a) === Canonical::encode($b);
	}

	/** @param ?array<string, mixed> $content */
	private static function getName(?array $content, string $key): string {
		return mb_substr(self::getText($content, $key), 0, self::MAX_NAME_LENGTH);
	}

	/** @param ?array<string, mixed> $content */
	private static function getText(?array $content, string $key): string {
		return is_string($content[$key] ?? null) ? mb_trim($content[$key]) : '';
	}

	/**
	 * @param array<string, mixed> $content
	 * @return array<array-key, mixed>
	 */
	private static function getUserLevels(array $content): array {
		return is_array($content['users'] ?? null) ? $content['users'] : [];
	}
}
