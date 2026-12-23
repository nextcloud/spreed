<?php

declare(strict_types=1);
/**
 * SPDX-FileCopyrightText: 2026 Nextcloud GmbH and Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\Talk\Matrix\Client;

use OCA\Talk\Matrix\Client\Exception\MatrixException;
use OCA\Talk\Matrix\Client\Exception\TransportException;
use OCA\Talk\Matrix\Client\Model\Event;
use OCA\Talk\Matrix\Client\Model\LoginResult;
use OCA\Talk\Matrix\Client\Model\Member;
use OCA\Talk\Matrix\Client\Model\SyncBatch;
use OCA\Talk\Matrix\Client\Util\Canonical;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\StreamInterface;

/**
 * Matrix Client-Server API façade. One instance per (homeserver, access token).
 */
class Client {
	public const PREFIX = '/_matrix/client/v3';

	public function __construct(
		private readonly Transport $transport,
	) {
	}

	public function withAccessToken(#[\SensitiveParameter] ?string $token): self {
		return new self($this->transport->withAccessToken($token));
	}

	/**
	 * m.login.password
	 *
	 * @param string $deviceId Reuse an existing device instead of creating a new one
	 * @throws MatrixException
	 */
	public function loginWithPassword(string $user, #[\SensitiveParameter] string $password, string $initialDeviceDisplayName, string $deviceId = ''): LoginResult {
		$body = [
			'type' => 'm.login.password',
			'identifier' => ['type' => 'm.id.user', 'user' => $user],
			'password' => $password,
			'initial_device_display_name' => $initialDeviceDisplayName,
		];
		if ($deviceId !== '') {
			$body['device_id'] = $deviceId;
		}
		return LoginResult::fromArray($this->transport->withAccessToken(null)->post(self::PREFIX . '/login', $body));
	}

	/**
	 * m.login.token, with the login token the homeserver handed out after a single sign-on
	 *
	 * @param string $deviceId Reuse an existing device instead of creating a new one
	 * @throws MatrixException
	 */
	public function loginWithToken(#[\SensitiveParameter] string $loginToken, string $initialDeviceDisplayName, string $deviceId = ''): LoginResult {
		$body = [
			'type' => 'm.login.token',
			'token' => $loginToken,
			'initial_device_display_name' => $initialDeviceDisplayName,
		];
		if ($deviceId !== '') {
			$body['device_id'] = $deviceId;
		}
		return LoginResult::fromArray($this->transport->withAccessToken(null)->post(self::PREFIX . '/login', $body));
	}

	/**
	 * Login types the homeserver offers
	 *
	 * @return array{password: bool, sso: bool, identityProviders: list<array{id: string, name: string}>}
	 * @throws MatrixException
	 */
	public function getLoginFlows(): array {
		$flows = $this->transport->withAccessToken(null)->get(self::PREFIX . '/login')['flows'] ?? [];
		$result = ['password' => false, 'sso' => false, 'identityProviders' => []];
		if (!is_array($flows)) {
			return $result;
		}
		foreach ($flows as $flow) {
			if (!is_array($flow)) {
				continue;
			}
			$type = $flow['type'] ?? null;
			if ($type === 'm.login.password') {
				$result['password'] = true;
			} elseif ($type === 'm.login.sso') {
				$result['sso'] = true;
				foreach (is_array($flow['identity_providers'] ?? null) ? $flow['identity_providers'] : [] as $provider) {
					if (!is_array($provider) || !is_string($provider['id'] ?? null) || $provider['id'] === '') {
						continue;
					}
					$result['identityProviders'][] = [
						'id' => $provider['id'],
						'name' => is_string($provider['name'] ?? null) && $provider['name'] !== '' ? $provider['name'] : $provider['id'],
					];
				}
			}
		}
		return $result;
	}

	/**
	 * Owner of the access token
	 *
	 * @return string Matrix user id
	 * @throws MatrixException UnknownTokenException when the token is no longer valid
	 */
	public function whoami(): string {
		return (string)($this->transport->get(self::PREFIX . '/account/whoami')['user_id'] ?? '');
	}

	/**
	 * Invalidates the access token and removes the device
	 *
	 * @throws MatrixException
	 */
	public function logout(): void {
		$this->transport->post(self::PREFIX . '/logout');
	}

	/**
	 * Upload a filter definition for /sync
	 *
	 * @param array<string, mixed> $filter
	 * @return string Filter id
	 * @throws MatrixException
	 */
	public function createFilter(string $userId, array $filter): string {
		return (string)($this->transport->post(self::PREFIX . '/user/' . rawurlencode($userId) . '/filter', $filter)['filter_id'] ?? '');
	}

	/**
	 * @param string $since Position of the previous sync, empty for an initial sync
	 * @param int $timeoutMs How long the homeserver may wait for new events
	 * @throws MatrixException
	 */
	public function sync(string $since, string $filterId, int $timeoutMs = 0): SyncBatch {
		$body = $this->transport->getBody(self::PREFIX . '/sync', [
			'since' => $since !== '' ? $since : null,
			'filter' => $filterId !== '' ? $filterId : null,
			'timeout' => $timeoutMs,
			'set_presence' => 'offline',
			'use_state_after' => 'true',
		]);
		$raw = Transport::decodeBody($body);
		$raw = is_array($raw) ? $raw : [];
		return SyncBatch::fromArray($raw, self::canonicalVerificationStarts($raw, $body));
	}

	/**
	 * The SAS commitment hashes the content of the verification start as
	 * sent, so it is decoded again as object, only when there is one
	 *
	 * @param array<string, mixed> $raw
	 * @return array<array-key, string> Canonical JSON of the contents, indexed by the position of the to-device event
	 * @throws TransportException
	 */
	private static function canonicalVerificationStarts(array $raw, string $body): array {
		$positions = [];
		$events = is_array($raw['to_device']['events'] ?? null) ? $raw['to_device']['events'] : [];
		foreach ($events as $position => $event) {
			if (is_array($event) && ($event['type'] ?? null) === 'm.key.verification.start') {
				$positions[] = $position;
			}
		}
		if ($positions === []) {
			return [];
		}
		$decoded = Transport::decodeBody($body, false);
		$toDevice = $decoded instanceof \stdClass && ($decoded->to_device ?? null) instanceof \stdClass ? $decoded->to_device : null;
		$events = $toDevice !== null && is_array($toDevice->events ?? null) ? $toDevice->events : [];
		$canonical = [];
		foreach ($positions as $position) {
			$content = $events[$position]->content ?? null;
			if ($content instanceof \stdClass) {
				$canonical[$position] = Canonical::encode($content);
			}
		}
		return $canonical;
	}

	/**
	 * Send an event to devices, without a room
	 *
	 * @param array<string, array<string, array<string, mixed>>> $messages Content indexed by user id and device id, `*` for all devices of the user
	 * @param string $transactionId Unique per access token, a retry with the same id is not sent twice
	 * @throws MatrixException
	 */
	public function sendToDevice(string $type, array $messages, string $transactionId): void {
		$this->transport->put(self::PREFIX . '/sendToDevice/' . rawurlencode($type) . '/' . rawurlencode($transactionId), ['messages' => $messages]);
	}

	/**
	 * Publish the keys of the device
	 *
	 * @param array<string, mixed> $deviceKeys Signed device keys
	 * @param array<string, mixed> $oneTimeKeys Signed one-time keys indexed by algorithm and key id
	 * @param array<string, mixed> $fallbackKeys Signed fallback keys indexed by algorithm and key id
	 * @return array<string, int> Number of one-time keys on the homeserver indexed by algorithm
	 * @throws MatrixException
	 */
	public function uploadKeys(array $deviceKeys, array $oneTimeKeys, array $fallbackKeys): array {
		$body = ['device_keys' => $deviceKeys];
		if ($oneTimeKeys !== []) {
			$body['one_time_keys'] = $oneTimeKeys;
		}
		if ($fallbackKeys !== []) {
			$body['fallback_keys'] = $fallbackKeys;
		}
		$counts = $this->transport->post(self::PREFIX . '/keys/upload', $body)['one_time_key_counts'] ?? [];
		return is_array($counts) ? array_map('intval', $counts) : [];
	}

	/**
	 * Take one-time keys of devices to start Olm sessions with them
	 *
	 * @param array<string, array<string, string>> $devices Key algorithm indexed by user id and device id
	 * @return array<string, array<string, array<string, \stdClass>>> Signed keys as objects (see {@see Util\Canonical}) indexed by user id, device id and key id
	 * @throws MatrixException
	 */
	public function claimKeys(array $devices): array {
		$response = $this->transport->postForObject(self::PREFIX . '/keys/claim', ['one_time_keys' => $devices]);
		$claimed = [];
		$oneTimeKeys = Canonical::objects($response->one_time_keys ?? null);
		foreach ($oneTimeKeys as $userId => $userDevices) {
			$userDeviceKeys = Canonical::objects($userDevices);
			foreach ($userDeviceKeys as $deviceId => $keys) {
				$claimed[$userId][$deviceId] = Canonical::objects($keys);
			}
		}
		return $claimed;
	}

	/**
	 * Device keys of users
	 *
	 * @param list<string> $userIds
	 * @return array<string, array<string, \stdClass>> Signed device keys as objects (see {@see Util\Canonical}) indexed by user id and device id
	 * @throws MatrixException
	 */
	public function queryKeys(array $userIds): array {
		$response = $this->transport->postForObject(self::PREFIX . '/keys/query', ['device_keys' => array_fill_keys($userIds, [])]);
		$devices = [];
		$deviceKeys = Canonical::objects($response->device_keys ?? null);
		foreach ($deviceKeys as $userId => $userDevices) {
			// Users without devices are included, users the homeserver could not query are not
			$devices[$userId] = Canonical::objects($userDevices);
		}
		return $devices;
	}

	/**
	 * A device and the master and self-signing keys of its user, to check whether the device is cross-signed
	 *
	 * @return array{device: ?\stdClass, masterKey: ?\stdClass, selfSigningKey: ?\stdClass} Signed keys as objects, see {@see Util\Canonical}
	 * @throws MatrixException
	 */
	public function getVerificationKeys(string $userId, string $deviceId): array {
		$response = $this->transport->postForObject(self::PREFIX . '/keys/query', ['device_keys' => [$userId => []]]);
		return [
			'device' => Canonical::objects(Canonical::objects($response->device_keys ?? null)[$userId] ?? null)[$deviceId] ?? null,
			'masterKey' => Canonical::objects($response->master_keys ?? null)[$userId] ?? null,
			'selfSigningKey' => Canonical::objects($response->self_signing_keys ?? null)[$userId] ?? null,
		];
	}

	/**
	 * Global account data of the user
	 *
	 * @return array<string, mixed>
	 * @throws MatrixException M_NOT_FOUND when the user has none of the type
	 */
	public function getAccountData(string $userId, string $type): array {
		return $this->transport->get(self::PREFIX . '/user/' . rawurlencode($userId) . '/account_data/' . rawurlencode($type));
	}

	/**
	 * The current key backup
	 *
	 * @return array<string, mixed> Version, algorithm and auth_data
	 * @throws MatrixException M_NOT_FOUND when there is no backup
	 */
	public function getRoomKeysVersion(): array {
		return $this->transport->get(self::PREFIX . '/room_keys/version');
	}

	/**
	 * Backed up sessions, all of them or the one of a room
	 *
	 * @return array<string, array<string, array<string, mixed>>> Session data indexed by room id and session id
	 * @throws MatrixException
	 */
	public function getRoomKeys(string $version, ?string $roomId = null, ?string $sessionId = null): array {
		if ($roomId !== null && $sessionId !== null) {
			$session = $this->transport->get(self::PREFIX . '/room_keys/keys/' . rawurlencode($roomId) . '/' . rawurlencode($sessionId), ['version' => $version]);
			return [$roomId => [$sessionId => $session]];
		}
		$response = $this->transport->get(self::PREFIX . '/room_keys/keys', ['version' => $version]);
		$sessions = [];
		$rooms = is_array($response['rooms'] ?? null) ? $response['rooms'] : [];
		foreach ($rooms as $room => $data) {
			$roomSessions = is_array($data['sessions'] ?? null) ? $data['sessions'] : [];
			foreach ($roomSessions as $session => $sessionData) {
				if (is_array($sessionData)) {
					$sessions[(string)$room][(string)$session] = $sessionData;
				}
			}
		}
		return $sessions;
	}

	/**
	 * Create or replace a push rule of the user
	 *
	 * @param 'override'|'room' $kind
	 * @param array<string, mixed> $rule Actions and, for override rules, conditions
	 * @throws MatrixException
	 */
	public function setPushRule(string $kind, string $ruleId, array $rule): void {
		$this->transport->put(self::PREFIX . '/pushrules/global/' . $kind . '/' . rawurlencode($ruleId), $rule);
	}

	/**
	 * @param 'override'|'room' $kind
	 * @throws MatrixException M_NOT_FOUND when the rule does not exist
	 */
	public function deletePushRule(string $kind, string $ruleId): void {
		$this->transport->delete(self::PREFIX . '/pushrules/global/' . $kind . '/' . rawurlencode($ruleId));
	}

	/**
	 * Joined and invited members of a room, also those a lazy-loading sync did not mention yet
	 *
	 * @return list<string> Matrix user ids
	 * @throws MatrixException
	 */
	public function getRoomMembers(string $roomId): array {
		$members = [];
		$events = $this->getMemberEvents($roomId);
		foreach ($events as $event) {
			$membership = $event->content['membership'] ?? null;
			if ($membership === Member::JOIN || $membership === Member::INVITE) {
				$members[] = (string)$event->stateKey;
			}
		}
		return $members;
	}

	/**
	 * Membership events of all members of a room that did not leave
	 * See: https://spec.matrix.org/v1.17/client-server-api/#get_matrixclientv3roomsroomidmembers
	 *
	 * @param ?string $at Sync position the members are returned for, so later changes come with the sync
	 * @return list<Event>
	 * @throws MatrixException
	 */
	public function getMemberEvents(string $roomId, ?string $at = null): array {
		$query = ['not_membership' => Member::LEAVE];
		if ($at !== null) {
			$query['at'] = $at;
		}
		$response = $this->transport->get(self::PREFIX . '/rooms/' . rawurlencode($roomId) . '/members', $query);
		$events = [];
		foreach (is_array($response['chunk'] ?? null) ? $response['chunk'] : [] as $event) {
			if (is_array($event) && ($event['type'] ?? null) === 'm.room.member' && is_string($event['state_key'] ?? null)) {
				$events[] = Event::fromArray($event);
			}
		}
		return $events;
	}

	/**
	 * Events of a room, newest first, or oldest first when paging forwards
	 *
	 * @param ?string $from Pagination token, e.g. the prev_batch of a sync timeline or a
	 *                      sync position. Without it the homeserver starts at the newest
	 *                      event, or at the first event visible to the user when paging forwards.
	 * @param bool $forwards Whether newer events are loaded instead of older ones
	 * @return array{events: list<Event>, end: ?string, names: array<string, string>} end is null when the start of the room,
	 *                                                                                or the newest event when paging forwards, was reached.
	 *                                                                                names has the display names of the senders, also of those who left
	 * @throws MatrixException
	 * @throws \JsonException
	 */
	public function getMessages(string $roomId, ?string $from, int $limit, bool $forwards = false): array {
		$response = $this->transport->get(self::PREFIX . '/rooms/' . rawurlencode($roomId) . '/messages', [
			'from' => $from,
			'dir' => $forwards ? 'f' : 'b', // forwards, backwards
			'limit' => $limit,
			// Also returns the memberships of the senders at the first event of the page
			'filter' => json_encode(['lazy_load_members' => true], JSON_THROW_ON_ERROR),
		]);
		$chunk = array_values(array_filter(is_array($response['chunk'] ?? null) ? $response['chunk'] : [], is_array(...)));
		$state = array_filter(is_array($response['state'] ?? null) ? $response['state'] : [], is_array(...));
		return [
			'events' => array_map(Event::fromArray(...), $chunk),
			'end' => is_string($response['end'] ?? null) ? $response['end'] : null,
			'names' => self::getSenderNames([...$state, ...($forwards ? $chunk : array_reverse($chunk))]),
		];
	}

	/**
	 * Latest display names of the users who sent anything else than memberships
	 *
	 * @param list<array<array-key, mixed>> $events Raw events, oldest first
	 * @return array<string, string> Indexed by Matrix user id
	 */
	private static function getSenderNames(array $events): array {
		$names = $senders = [];
		foreach ($events as $event) {
			if (($event['type'] ?? null) !== 'm.room.member') {
				$senders[(string)($event['sender'] ?? '')] = true;
				continue;
			}
			// Mostly only the previous membership has the name when somebody left or was removed
			$name = $event['content']['displayname'] ?? $event['unsigned']['prev_content']['displayname'] ?? null;
			if (is_string($name) && trim($name) !== '') {
				$names[(string)($event['state_key'] ?? '')] = $name;
			}
		}
		return array_intersect_key($names, $senders);
	}

	/**
	 * Pagination token to load the events after an event with getMessages()
	 *
	 * @return ?string null when the homeserver has no token
	 * @throws MatrixException
	 */
	public function getTokenAfter(string $roomId, string $eventId): ?string {
		$response = $this->transport->get(self::PREFIX . '/rooms/' . rawurlencode($roomId) . '/context/' . rawurlencode($eventId), [
			'limit' => 0,
		]);
		return is_string($response['end'] ?? null) && $response['end'] !== '' ? $response['end'] : null;
	}

	/**
	 * From which point on the members can see the events of the room, the
	 * spec's default `shared` when the room has no setting
	 *
	 * @throws MatrixException
	 */
	public function getHistoryVisibility(string $roomId): string {
		try {
			$content = $this->transport->get(self::PREFIX . '/rooms/' . rawurlencode($roomId) . '/state/m.room.history_visibility/');
		} catch (MatrixException $e) {
			if ($e->getErrcode() === 'M_NOT_FOUND') {
				return 'shared';
			}
			throw $e;
		}
		return is_string($content['history_visibility'] ?? null) ? $content['history_visibility'] : 'shared';
	}

	/**
	 * @param array<string, mixed> $content
	 * @param string $transactionId Unique per access token, a retry with the same id is not sent twice
	 * @return string Event id
	 * @throws MatrixException
	 */
	public function sendEvent(string $roomId, string $type, array $content, string $transactionId): string {
		$path = self::PREFIX . '/rooms/' . rawurlencode($roomId) . '/send/' . rawurlencode($type) . '/' . rawurlencode($transactionId);
		return (string)($this->transport->put($path, $content)['event_id'] ?? '');
	}

	/**
	 * @return string Event id of the redaction
	 * @throws MatrixException
	 */
	public function redact(string $roomId, string $eventId, string $transactionId): string {
		$path = self::PREFIX . '/rooms/' . rawurlencode($roomId) . '/redact/' . rawurlencode($eventId) . '/' . rawurlencode($transactionId);
		return (string)($this->transport->put($path)['event_id'] ?? '');
	}

	/**
	 * Mark the event as read and as the fully read marker
	 *
	 * @throws MatrixException
	 */
	public function setReadMarker(string $roomId, string $eventId): void {
		$this->transport->post(self::PREFIX . '/rooms/' . rawurlencode($roomId) . '/read_markers', [
			'm.read' => $eventId,
			'm.fully_read' => $eventId,
		]);
	}

	/**
	 * @param list<string> $serverNames Servers to join through when the homeserver is not in the room yet
	 * @return string Room id
	 * @throws MatrixException
	 */
	public function join(string $roomIdOrAlias, array $serverNames = []): string {
		$path = self::PREFIX . '/join/' . rawurlencode($roomIdOrAlias);
		foreach ($serverNames as $i => $serverName) {
			$path .= ($i === 0 ? '?' : '&') . 'server_name=' . rawurlencode($serverName);
		}
		return (string)($this->transport->post($path)['room_id'] ?? '');
	}

	/**
	 * Leave a joined room or decline an invite
	 *
	 * @throws MatrixException
	 */
	public function leave(string $roomId): void {
		$this->transport->post(self::PREFIX . '/rooms/' . rawurlencode($roomId) . '/leave');
	}

	/**
	 * @throws MatrixException
	 */
	public function invite(string $roomId, string $userId): void {
		$this->transport->post(self::PREFIX . '/rooms/' . rawurlencode($roomId) . '/invite', ['user_id' => $userId]);
	}

	/**
	 * @throws MatrixException
	 */
	public function kick(string $roomId, string $userId): void {
		$this->transport->post(self::PREFIX . '/rooms/' . rawurlencode($roomId) . '/kick', ['user_id' => $userId]);
	}

	/**
	 * @param array<string, mixed> $content
	 * @return string Event id
	 * @throws MatrixException
	 */
	public function sendStateEvent(string $roomId, string $type, array $content, string $stateKey = ''): string {
		$path = self::PREFIX . '/rooms/' . rawurlencode($roomId) . '/state/' . rawurlencode($type) . '/' . rawurlencode($stateKey);
		return (string)($this->transport->put($path, $content)['event_id'] ?? '');
	}

	/**
	 * @param array<string, mixed> $options Body of the createRoom request
	 * @return string Room id
	 * @throws MatrixException
	 */
	public function createRoom(array $options): string {
		return (string)($this->transport->post(self::PREFIX . '/createRoom', $options)['room_id'] ?? '');
	}

	/**
	 * Rooms the homeserver lists in its public room directory, without spaces
	 *
	 * @param string $searchTerm Matches name, topic and alias, empty for all rooms
	 * @param string $since Pagination token of the previous page
	 * @return array{rooms: list<array{roomId: string, alias: string, name: string, topic: string, members: non-negative-int, joinRule: string}>, nextBatch: ?string, total: ?non-negative-int}
	 * @throws MatrixException
	 */
	public function searchPublicRooms(string $searchTerm, int $limit, string $since = ''): array {
		// Only rooms without a room type: spaces are not mirrored as conversations
		$filter = ['room_types' => [null]];
		if ($searchTerm !== '') {
			$filter['generic_search_term'] = $searchTerm;
		}
		$body = ['limit' => $limit, 'filter' => $filter];
		if ($since !== '') {
			$body['since'] = $since;
		}
		$response = $this->transport->post(self::PREFIX . '/publicRooms', $body);

		$rooms = [];
		foreach (is_array($response['chunk'] ?? null) ? $response['chunk'] : [] as $room) {
			if (!is_array($room) || !is_string($room['room_id'] ?? null) || $room['room_id'] === '') {
				continue;
			}
			if (($room['room_type'] ?? null) !== null) {
				// Homeservers without the room_types filter still list spaces
				continue;
			}
			$members = $room['num_joined_members'] ?? 0;
			$rooms[] = [
				'roomId' => $room['room_id'],
				'alias' => is_string($room['canonical_alias'] ?? null) ? $room['canonical_alias'] : '',
				'name' => is_string($room['name'] ?? null) ? $room['name'] : '',
				'topic' => is_string($room['topic'] ?? null) ? $room['topic'] : '',
				'members' => is_int($members) && $members > 0 ? $members : 0,
				// The spec defaults to public when the homeserver leaves it out
				'joinRule' => is_string($room['join_rule'] ?? null) && $room['join_rule'] !== '' ? $room['join_rule'] : 'public',
			];
		}
		$nextBatch = $response['next_batch'] ?? null;
		// For the whole directory: Synapse does not take the search term into account
		$total = $response['total_room_count_estimate'] ?? null;
		return [
			'rooms' => $rooms,
			'nextBatch' => is_string($nextBatch) && $nextBatch !== '' ? $nextBatch : null,
			'total' => is_int($total) && $total >= 0 ? $total : null,
		];
	}

	/**
	 * Users the homeserver finds in its user directory, which users it includes depends on its configuration
	 *
	 * @return array{users: list<array{mxid: string, displayName: string}>, limited: bool}
	 * @throws MatrixException
	 */
	public function searchUsers(string $searchTerm, int $limit): array {
		$response = $this->transport->post(self::PREFIX . '/user_directory/search', [
			'search_term' => $searchTerm,
			'limit' => $limit,
		]);

		$users = [];
		foreach (is_array($response['results'] ?? null) ? $response['results'] : [] as $user) {
			if (!is_array($user) || !is_string($user['user_id'] ?? null) || $user['user_id'] === '') {
				continue;
			}
			$users[] = [
				'mxid' => $user['user_id'],
				'displayName' => is_string($user['display_name'] ?? null) ? $user['display_name'] : '',
			];
		}
		return [
			'users' => $users,
			'limited' => ($response['limited'] ?? false) === true,
		];
	}

	/**
	 * Download an attachment, through the authenticated media API (spec 1.11)
	 * with a fallback to the legacy one of older homeservers
	 *
	 * @param string $mxc Content URI like mxc://example.org/abc
	 * @throws \InvalidArgumentException when the content URI is invalid
	 * @throws MatrixException
	 */
	public function downloadMedia(string $mxc): ResponseInterface {
		$media = $this->getMediaPath($mxc);

		try {
			return $this->transport->download('/_matrix/client/v1/media/download/' . $media);
		} catch (MatrixException $e) {
			if ($e->getHttpStatus() !== 404 || $e->getErrcode() === 'M_NOT_FOUND') {
				throw $e;
			}
		}
		return $this->transport->download('/_matrix/media/v3/download/' . $media);
	}

	/**
	 * @param string $fileName Empty to not tell the homeserver
	 * @return string Content URI
	 * @throws MatrixException
	 */
	public function uploadMedia(StreamInterface $content, string $contentType, string $fileName): string {
		return $this->transport->upload($content, $contentType, $fileName);
	}

	/**
	 * Scaled down image, with the same fallback as downloadMedia()
	 *
	 * @param string $mxc Content URI like mxc://example.org/abc
	 * @param bool $crop Crop to a square instead of keeping the aspect ratio
	 * @throws \InvalidArgumentException when the content URI is invalid
	 * @throws MatrixException
	 */
	public function downloadThumbnail(string $mxc, int $size, bool $crop = true): ResponseInterface {
		$query = '?width=' . $size . '&height=' . $size . '&method=' . ($crop ? 'crop' : 'scale');
		$media = $this->getMediaPath($mxc);

		try {
			return $this->transport->download('/_matrix/client/v1/media/thumbnail/' . $media . $query);
		} catch (MatrixException $e) {
			if ($e->getHttpStatus() !== 404 || $e->getErrcode() === 'M_NOT_FOUND') {
				throw $e;
			}
		}
		return $this->transport->download('/_matrix/media/v3/thumbnail/' . $media . $query);
	}

	/**
	 * @throws \InvalidArgumentException when the content URI is invalid
	 */
	protected function getMediaPath(string $mxc): string {
		if (!preg_match('~^mxc://([A-Za-z0-9.\-:\[\]]+)/([A-Za-z0-9_\-]+)$~', $mxc, $matches)) {
			throw new \InvalidArgumentException('Invalid content URI');
		}
		return rawurlencode($matches[1]) . '/' . rawurlencode($matches[2]);
	}
}
