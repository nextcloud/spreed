<?php

declare(strict_types=1);
/**
 * SPDX-FileCopyrightText: 2026 Nextcloud GmbH and Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\Talk\Chat\Parser;

use OCP\IL10N;

/**
 * Texts of the system messages that only exist in Matrix rooms
 */
final class MatrixRoomChange {
	/**
	 * @param array<string, mixed> $parameters
	 * @param bool $byYou Whether the current user did it
	 * @param bool $aboutYou Whether it is about the current user
	 * @return ?string Null when it is no such message
	 */
	public static function getText(IL10N $l, string $message, array $parameters, bool $byYou, bool $aboutYou): ?string {
		if ($aboutYou && !$byYou) {
			$text = match ($message) {
				'invitation_withdrawn' => $l->t('{actor} has withdrawn your invitation'),
				'user_banned' => $l->t('{actor} banned you'),
				'user_unbanned' => $l->t('{actor} unbanned you'),
				'join_request_declined' => $l->t('{actor} declined your request to join'),
				default => null,
			};
			if ($text !== null) {
				return $text;
			}
		}

		return match ($message) {
			'invitation_withdrawn' => $byYou ? $l->t('You have withdrawn the invitation for {user}') : $l->t('{actor} has withdrawn the invitation for {user}'),
			'user_banned' => $byYou ? $l->t('You banned {user}') : $l->t('{actor} banned {user}'),
			'user_unbanned' => $byYou ? $l->t('You unbanned {user}') : $l->t('{actor} unbanned {user}'),
			'join_requested' => $byYou ? $l->t('You asked to join the conversation') : $l->t('{actor} asked to join the conversation'),
			'join_request_withdrawn' => $byYou ? $l->t('You have withdrawn your request to join') : $l->t('{actor} has withdrawn the request to join'),
			'join_request_declined' => $byYou ? $l->t('You declined the request of {user} to join') : $l->t('{actor} declined the request of {user} to join'),
			'user_name_set' => $byYou ? $l->t('You set your name to "%s"', [$parameters['newName']]) : $l->t('{actor} set their name to "%s"', [$parameters['newName']]),
			'user_name_changed' => $byYou
				? $l->t('You changed your name from "%1$s" to "%2$s"', [$parameters['oldName'], $parameters['newName']])
				: $l->t('{actor} changed their name from "%1$s" to "%2$s"', [$parameters['oldName'], $parameters['newName']]),
			'user_name_removed' => $byYou ? $l->t('You removed your name "%s"', [$parameters['oldName']]) : $l->t('{actor} removed their name "%s"', [$parameters['oldName']]),
			'user_avatar_set' => $byYou ? $l->t('You changed your picture') : $l->t('{actor} changed their picture'),
			'user_avatar_removed' => $byYou ? $l->t('You removed your picture') : $l->t('{actor} removed their picture'),
			'email_invited' => $byYou ? $l->t('You invited "%s"', [$parameters['name']]) : $l->t('{actor} invited "%s"', [$parameters['name']]),
			'email_invitation_withdrawn' => $byYou
				? $l->t('You have withdrawn the invitation for "%s"', [$parameters['name']])
				: $l->t('{actor} has withdrawn the invitation for "%s"', [$parameters['name']]),
			'conversation_name_set' => $byYou ? $l->t('You named the conversation "%s"', [$parameters['newName']]) : $l->t('{actor} named the conversation "%s"', [$parameters['newName']]),
			'conversation_name_removed' => $byYou
				? $l->t('You removed the conversation name "%s"', [$parameters['oldName']])
				: $l->t('{actor} removed the conversation name "%s"', [$parameters['oldName']]),
			'conversation_upgraded' => $byYou
				? $l->t('You upgraded the conversation. It continues in a new conversation.')
				: $l->t('{actor} upgraded the conversation. It continues in a new conversation.'),
			'encryption_enabled' => $byYou ? $l->t('You turned on encryption') : $l->t('{actor} turned on encryption'),
			'permissions_changed' => $byYou ? $l->t('You changed the permissions') : $l->t('{actor} changed the permissions'),
			// Same texts as for pins in Talk, but for those clients update their list of pinned messages
			'matrix_message_pinned' => $byYou ? $l->t('You pinned a message') : $l->t('{actor} pinned a message'),
			'matrix_message_unpinned' => $byYou ? $l->t('You unpinned a message') : $l->t('{actor} unpinned a message'),
			'join_rule_changed' => match ($parameters['rule']) {
				'public' => $byYou ? $l->t('You allowed everyone to join') : $l->t('{actor} allowed everyone to join'),
				'knock' => $byYou ? $l->t('You allowed everyone to ask to join') : $l->t('{actor} allowed everyone to ask to join'),
				'restricted' => $byYou ? $l->t('You allowed members of other conversations to join') : $l->t('{actor} allowed members of other conversations to join'),
				'knock_restricted' => $byYou
					? $l->t('You allowed members of other conversations to join and everyone else to ask')
					: $l->t('{actor} allowed members of other conversations to join and everyone else to ask'),
				default => $byYou ? $l->t('You limited the conversation to invited people') : $l->t('{actor} limited the conversation to invited people'),
			},
			// Guests are accounts without registration on a homeserver, not guests of Talk
			'guest_access_changed' => match ($parameters['access']) {
				'can_join' => $byYou ? $l->t('You allowed Matrix guest accounts to join') : $l->t('{actor} allowed Matrix guest accounts to join'),
				default => $byYou ? $l->t('You no longer allow Matrix guest accounts to join') : $l->t('{actor} no longer allows Matrix guest accounts to join'),
			},
			'history_visibility_changed' => match ($parameters['visibility']) {
				'world_readable' => $byYou ? $l->t('You made new messages visible to everyone') : $l->t('{actor} made new messages visible to everyone'),
				'invited' => $byYou
					? $l->t('You made new messages visible to participants from when they were invited')
					: $l->t('{actor} made new messages visible to participants from when they were invited'),
				'joined' => $byYou
					? $l->t('You made new messages visible to participants from when they joined')
					: $l->t('{actor} made new messages visible to participants from when they joined'),
				default => $byYou ? $l->t('You made new messages visible to all participants') : $l->t('{actor} made new messages visible to all participants'),
			},
			'address_set' => $byYou
				? $l->t('You set the address of the conversation to "%s"', [$parameters['address']])
				: $l->t('{actor} set the address of the conversation to "%s"', [$parameters['address']]),
			'address_removed' => $byYou
				? $l->t('You removed the address "%s" of the conversation', [$parameters['address']])
				: $l->t('{actor} removed the address "%s" of the conversation', [$parameters['address']]),
			'other_addresses_changed' => $byYou ? $l->t('You changed the other addresses of the conversation') : $l->t('{actor} changed the other addresses of the conversation'),
			'allowed_servers_changed' => $byYou ? $l->t('You changed which servers can take part') : $l->t('{actor} changed which servers can take part'),
			'space_set' => $byYou ? $l->t('You added the conversation to a space') : $l->t('{actor} added the conversation to a space'),
			'space_removed' => $byYou ? $l->t('You removed the conversation from a space') : $l->t('{actor} removed the conversation from a space'),
			'space_conversation_added' => $byYou ? $l->t('You added a conversation to the space') : $l->t('{actor} added a conversation to the space'),
			'space_conversation_removed' => $byYou ? $l->t('You removed a conversation from the space') : $l->t('{actor} removed a conversation from the space'),
			default => null,
		};
	}
}
