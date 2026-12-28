<?php

declare(strict_types=1);
/**
 * SPDX-FileCopyrightText: 2026 Nextcloud GmbH and Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\Talk\Tests\php\Matrix\Sync;

use OCA\Talk\Matrix\Client\Model\Event;
use OCA\Talk\Matrix\Model\Account;
use OCA\Talk\Matrix\Model\MatrixRoom;
use OCA\Talk\Matrix\Sync\RoomStateMessages;
use PHPUnit\Framework\Attributes\DataProvider;
use Test\TestCase;

class RoomStateMessagesTest extends TestCase {
	private const BOB = '@bob:example.org';
	private const ALICE = '@alice:example.org';
	private const CREATOR = '@carol:example.org';

	/**
	 * @param array<string, mixed> $content
	 * @param ?array<string, mixed> $previous
	 * @return list<array{message: string, parameters: array<string, string>}>
	 */
	private static function messages(string $type, array $content, ?array $previous, string $stateKey = '', bool $redacted = false, string $sender = self::CREATOR): array {
		$raw = ['event_id' => '$1', 'type' => $type, 'sender' => $sender, 'state_key' => $stateKey, 'content' => $content, 'origin_server_ts' => 1];
		if ($previous !== null) {
			$raw['unsigned']['prev_content'] = $previous;
		}
		if ($redacted) {
			$raw['unsigned']['redacted_because'] = ['type' => 'm.room.redaction'];
		}
		// The history import stores the events in between
		$stored = json_encode(Event::fromArray($raw)->toArray(), JSON_THROW_ON_ERROR);
		$event = Event::fromArray(json_decode($stored, true, 512, JSON_THROW_ON_ERROR));
		$matrixRoom = MatrixRoom::fromRow(['id' => '100', 'account_id' => '7', 'creator' => self::CREATOR]);
		return RoomStateMessages::fromEvent($event, $matrixRoom, [
			self::ALICE => Account::fromRow(['id' => '7', 'user_id' => 'alice', 'mxid' => self::ALICE]),
		]);
	}

	public static function dataMember(): array {
		return [
			'joined' => ['join', 'invite', 'user_added'],
			'joined without invitation' => ['join', null, 'user_added'],
			'joined again' => ['join', 'leave', 'user_added'],
			'changed the profile' => ['join', 'join', null],
			'invited' => ['invite', null, 'federated_user_added'],
			'invited again' => ['invite', 'leave', 'federated_user_added'],
			'invited twice' => ['invite', 'invite', null],
			'left or removed' => ['leave', 'join', 'user_removed'],
			'invitation withdrawn' => ['leave', 'invite', 'invitation_withdrawn'],
			'no longer banned' => ['leave', 'ban', 'user_unbanned'],
			'request to join declined' => ['leave', 'knock', 'join_request_declined'],
			'left, previous state unknown' => ['leave', null, 'user_removed'],
			'banned member' => ['ban', 'join', 'user_banned'],
			'banned invited user' => ['ban', 'invite', 'user_banned'],
			'banned former member' => ['ban', 'leave', 'user_banned'],
			'banned, never a member' => ['ban', null, 'user_banned'],
			'banned twice' => ['ban', 'ban', null],
			'asked to join' => ['knock', null, 'join_requested'],
			'unknown' => ['org.example.other', 'join', null],
		];
	}

	#[DataProvider('dataMember')]
	public function testMember(string $membership, ?string $previous, ?string $message): void {
		$previous = $previous !== null ? ['membership' => $previous, 'displayname' => ' Bob '] : null;
		$parameter = str_starts_with((string)$message, 'federated_') ? 'federated_user' : 'user';
		$content = ['membership' => $membership, 'displayname' => 'Bob'];
		self::assertSame(
			$message === null ? [] : [['message' => $message, 'parameters' => [$parameter => self::BOB, 'type' => 'matrix', 'name' => 'Bob']]],
			self::messages('m.room.member', $content, $previous, self::BOB),
		);
		self::assertSame(
			$message === null ? [] : [['message' => $message, 'parameters' => [$parameter => 'alice', 'type' => 'users']]],
			self::messages('m.room.member', $content, $previous, self::ALICE),
		);
		self::assertSame([], self::messages('m.room.member', $content, $previous, self::BOB, true));
	}

	public static function dataMemberThemselves(): array {
		return [
			'invitation declined' => ['invite', 'federated_user_removed'],
			'request to join withdrawn' => ['knock', 'join_request_withdrawn'],
		];
	}

	#[DataProvider('dataMemberThemselves')]
	public function testMemberThemselves(string $previous, string $message): void {
		$messages = self::messages('m.room.member', ['membership' => 'leave'], ['membership' => $previous], self::BOB, sender: self::BOB);
		self::assertSame([$message], array_column($messages, 'message'));
	}

	public function testReason(): void {
		$messages = self::messages('m.room.member', ['membership' => 'leave', 'reason' => " Off\n topic "], ['membership' => 'join'], self::BOB);
		self::assertSame('Off topic', $messages[0]['parameters']['reason']);
		$messages = self::messages('m.room.member', ['membership' => 'leave', 'reason' => ['no text']], ['membership' => 'join'], self::BOB);
		self::assertArrayNotHasKey('reason', $messages[0]['parameters']);
	}

	public static function dataProfile(): array {
		$picture = ['avatar_url' => 'mxc://example.org/1'];
		return [
			'name set' => [['displayname' => 'Bob'], [], [['user_name_set', '', 'Bob']]],
			'name changed' => [['displayname' => 'Robert'], ['displayname' => 'Bob'], [['user_name_changed', 'Bob', 'Robert']]],
			'name removed' => [['displayname' => null], ['displayname' => 'Bob'], [['user_name_removed', 'Bob', '']]],
			'picture set' => [$picture, [], [['user_avatar_set']]],
			'picture removed' => [[], $picture, [['user_avatar_removed']]],
			// Only the last message is hidden when the event is redacted
			'both, the one with text is last' => [$picture + ['displayname' => 'Robert'], ['displayname' => 'Bob'], [['user_avatar_set'], ['user_name_changed', 'Bob', 'Robert']]],
		];
	}

	#[DataProvider('dataProfile')]
	public function testProfile(array $new, array $old, array $expected): void {
		$messages = self::messages('m.room.member', $new + ['membership' => 'join'], $old + ['membership' => 'join'], self::BOB, sender: self::BOB);
		self::assertSame($expected, array_map(static fn (array $message): array => isset($message['parameters']['oldName'])
			? [$message['message'], $message['parameters']['oldName'], $message['parameters']['newName']]
			: [$message['message']], $messages));
	}

	public function testNameOfWhoLeftIsFromBefore(): void {
		$messages = self::messages('m.room.member', ['membership' => 'leave'], ['membership' => 'join', 'displayname' => 'Bob'], self::BOB);
		self::assertSame('Bob', $messages[0]['parameters']['name']);
	}

	public function testCreatorJoinsWithoutMessage(): void {
		self::assertSame([], self::messages('m.room.member', ['membership' => 'join'], null, self::CREATOR));
		self::assertCount(1, self::messages('m.room.member', ['membership' => 'join'], ['membership' => 'leave'], self::CREATOR));
	}

	public static function dataSetting(): array {
		return [
			'renamed' => ['m.room.name', ['name' => 'New'], ['name' => 'Old'], ['message' => 'conversation_renamed', 'parameters' => ['newName' => 'New', 'oldName' => 'Old']]],
			'first name' => ['m.room.name', ['name' => 'New'], null, ['message' => 'conversation_name_set', 'parameters' => ['newName' => 'New']]],
			'name removed' => ['m.room.name', [], ['name' => 'Old'], ['message' => 'conversation_name_removed', 'parameters' => ['oldName' => 'Old']]],
			'same name' => ['m.room.name', ['name' => 'Old '], ['name' => 'Old'], null],
			'invalid name' => ['m.room.name', ['name' => ['New']], null, null],
			'description set' => ['m.room.topic', ['topic' => 'New'], null, ['message' => 'description_set', 'parameters' => []]],
			'description changed' => ['m.room.topic', ['topic' => 'New'], ['topic' => 'Old'], ['message' => 'description_set', 'parameters' => []]],
			'description removed' => ['m.room.topic', ['topic' => ''], ['topic' => 'Old'], ['message' => 'description_removed', 'parameters' => []]],
			'same description' => ['m.room.topic', ['topic' => 'Old'], ['topic' => 'Old'], null],
			'picture set' => ['m.room.avatar', ['url' => 'mxc://example.org/1'], null, ['message' => 'avatar_set', 'parameters' => []]],
			'picture removed' => ['m.room.avatar', [], ['url' => 'mxc://example.org/1'], ['message' => 'avatar_removed', 'parameters' => []]],
			'encrypted' => ['m.room.encryption', ['algorithm' => 'm.megolm.v1.aes-sha2'], null, ['message' => 'encryption_enabled', 'parameters' => []]],
			'encryption settings changed' => ['m.room.encryption', ['algorithm' => 'm.megolm.v1.aes-sha2', 'rotation_period_msgs' => 5], ['algorithm' => 'm.megolm.v1.aes-sha2'], null],
			'upgraded' => ['m.room.tombstone', ['replacement_room' => '!new:example.org'], null, ['message' => 'conversation_upgraded', 'parameters' => []]],
			'everyone can join' => ['m.room.join_rules', ['join_rule' => 'public'], ['join_rule' => 'invite'], ['message' => 'join_rule_changed', 'parameters' => ['rule' => 'public']]],
			'join rule of a new room' => ['m.room.join_rules', ['join_rule' => 'public'], null, null],
			'unknown join rule' => ['m.room.join_rules', ['join_rule' => 'org.example'], ['join_rule' => 'invite'], null],
			'history visible' => ['m.room.history_visibility', ['history_visibility' => 'joined'], ['history_visibility' => 'shared'], ['message' => 'history_visibility_changed', 'parameters' => ['visibility' => 'joined']]],
			'guests allowed' => ['m.room.guest_access', ['guest_access' => 'can_join'], ['guest_access' => 'forbidden'], ['message' => 'guest_access_changed', 'parameters' => ['access' => 'can_join']]],
			'guests disallowed' => ['m.room.guest_access', ['guest_access' => 'forbidden'], ['guest_access' => 'can_join'], ['message' => 'guest_access_changed', 'parameters' => ['access' => 'forbidden']]],
			'address set' => ['m.room.canonical_alias', ['alias' => '#new:example.org'], ['alias' => '#old:example.org'], ['message' => 'address_set', 'parameters' => ['address' => '#new:example.org']]],
			'address removed' => ['m.room.canonical_alias', [], ['alias' => '#old:example.org'], ['message' => 'address_removed', 'parameters' => ['address' => '#old:example.org']]],
			'other addresses' => ['m.room.canonical_alias', ['alt_aliases' => ['#a:example.org']], [], ['message' => 'other_addresses_changed', 'parameters' => []]],
			'servers' => ['m.room.server_acl', ['allow' => ['*'], 'deny' => ['evil.example']], ['allow' => ['*']], ['message' => 'allowed_servers_changed', 'parameters' => []]],
			'same servers' => ['m.room.server_acl', ['allow' => ['*'], 'deny' => []], ['deny' => [], 'allow' => ['*']], null],
			'pinned' => ['m.room.pinned_events', ['pinned' => ['$1', '$2']], ['pinned' => ['$1']], ['message' => 'matrix_message_pinned', 'parameters' => [], 'quote' => '$2']],
			'unpinned' => ['m.room.pinned_events', ['pinned' => []], ['pinned' => ['$1']], ['message' => 'matrix_message_unpinned', 'parameters' => [], 'quote' => '$1']],
			'invalid pins' => ['m.room.pinned_events', ['pinned' => [['$1']]], null, null],
			'other state' => ['org.example.other', ['name' => 'New'], null, null],
		];
	}

	#[DataProvider('dataSetting')]
	public function testSetting(string $type, array $content, ?array $previous, ?array $message): void {
		self::assertSame($message !== null ? [$message] : [], self::messages($type, $content, $previous));
		self::assertSame([], self::messages($type, $content, $previous, 'other'), 'Only the empty state key is the setting of the room');
		self::assertSame([], self::messages($type, $content, $previous, '', true));
	}

	public static function dataKeyedState(): array {
		$via = ['via' => ['example.org']];
		return [
			'invited by email' => ['m.room.third_party_invite', ['display_name' => 'b...@e...'], null, 'email_invited'],
			'invitation by email withdrawn' => ['m.room.third_party_invite', [], ['display_name' => 'b...@e...'], 'email_invitation_withdrawn'],
			'added to a space' => ['m.space.parent', $via, null, 'space_set'],
			'removed from a space' => ['m.space.parent', [], $via, 'space_removed'],
			'added to this space' => ['m.space.child', $via, null, 'space_conversation_added'],
			'order in the space' => ['m.space.child', $via + ['order' => 'a'], $via, null],
			'removed from this space' => ['m.space.child', [], $via, 'space_conversation_removed'],
		];
	}

	#[DataProvider('dataKeyedState')]
	public function testKeyedState(string $type, array $content, ?array $previous, ?string $message): void {
		self::assertSame($message !== null ? [$message] : [], array_column(self::messages($type, $content, $previous, 'key'), 'message'));
		self::assertSame([], self::messages($type, $content, $previous));
	}

	public static function dataPowerLevels(): array {
		return [
			'promoted to moderator' => [[], [self::BOB => 50], ['moderator_promoted']],
			'promoted to owner' => [[self::BOB => 50], [self::BOB => 100], ['owner_promoted']],
			'from owner to moderator' => [[self::BOB => 100], [self::BOB => 50], ['owner_demoted']],
			'demoted' => [[self::BOB => 50], [], ['moderator_demoted']],
			'same role' => [[self::BOB => 50], [self::BOB => 60], ['permissions_changed']],
			'nothing changed' => [[self::BOB => 50], [self::BOB => 50], []],
			'several' => [[self::BOB => 50, '@dave:example.org' => 50], ['@dave:example.org' => 100], ['moderator_demoted', 'owner_promoted']],
		];
	}

	#[DataProvider('dataPowerLevels')]
	public function testPowerLevels(array $old, array $new, array $expected): void {
		$messages = self::messages('m.room.power_levels', ['users' => $new], ['users' => $old]);
		self::assertSame($expected, array_column($messages, 'message'));
		self::assertSame([], self::messages('m.room.power_levels', ['users' => $new], null), 'Creating the room promotes nobody');
	}

	public function testPermissionsAndRoleChanged(): void {
		$messages = self::messages('m.room.power_levels', ['users' => [self::BOB => 50], 'invite' => 50], ['users' => [], 'invite' => 0]);
		self::assertSame(['moderator_promoted', 'permissions_changed'], array_column($messages, 'message'));
	}

	public function testPromotedAccount(): void {
		self::assertSame(
			[['message' => 'moderator_promoted', 'parameters' => ['user' => 'alice', 'type' => 'users']]],
			self::messages('m.room.power_levels', ['users' => [self::ALICE => 50]], ['users' => []]),
		);
	}
}
