<?php

declare(strict_types=1);
/**
 * SPDX-FileCopyrightText: 2026 Nextcloud GmbH and Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\Talk\Tests\php\Matrix\Client;

use GuzzleHttp\Psr7\HttpFactory;
use GuzzleHttp\Psr7\Response;
use OCA\Talk\Matrix\Client\Client;
use OCA\Talk\Matrix\Client\Exception\MatrixException;
use OCA\Talk\Matrix\Client\Exception\RateLimitedException;
use OCA\Talk\Matrix\Client\Model\Event;
use OCA\Talk\Matrix\Client\Transport;
use OCA\Talk\Matrix\Client\Util\Canonical;
use PHPUnit\Framework\Attributes\DataProvider;
use Psr\Http\Client\ClientInterface;
use Psr\Http\Message\RequestInterface;
use Psr\Http\Message\ResponseInterface;
use Test\TestCase;

class ClientTest extends TestCase {
	/** @var list<ResponseInterface> */
	private array $responses = [];
	/** @var list<string> */
	private array $paths = [];
	/** @var list<string> */
	private array $queries = [];
	/** @var list<string> */
	private array $methods = [];
	/** @var list<string> */
	private array $bodies = [];
	/** @var list<string> URL and access token */
	private array $requests = [];
	private Transport $transport;
	private Client $client;

	protected function setUp(): void {
		parent::setUp();
		$http = new class($this) implements ClientInterface {
			public function __construct(
				private readonly ClientTest $test,
			) {
			}

			public function sendRequest(RequestInterface $request): ResponseInterface {
				return $this->test->respond($request);
			}
		};
		$factory = new HttpFactory();
		$this->transport = new Transport('https://matrix.example.org', $http, $factory, $factory);
		$this->client = new Client($this->transport);
	}

	public function respond(RequestInterface $request): ResponseInterface {
		$this->paths[] = $request->getUri()->getPath();
		$this->queries[] = $request->getUri()->getQuery();
		$this->methods[] = $request->getMethod();
		$this->bodies[] = (string)$request->getBody();
		$this->requests[] = trim($request->getUri() . ' ' . $request->getHeaderLine('Authorization'));
		return array_shift($this->responses) ?? new Response(404);
	}

	public function testLoginWithToken(): void {
		$this->responses[] = new Response(200, ['Content-Type' => 'application/json'], '{"user_id":"@bob:hs","access_token":"syt","device_id":"DEV"}');

		$login = $this->client->loginWithToken('login-token', 'Talk', 'DEV');

		self::assertSame(['@bob:hs', 'syt', 'DEV'], [$login->userId, $login->accessToken, $login->deviceId]);
		self::assertSame(['POST'], $this->methods);
		self::assertSame(['/_matrix/client/v3/login'], $this->paths);
		self::assertSame([
			'type' => 'm.login.token',
			'token' => 'login-token',
			'initial_device_display_name' => 'Talk',
			'device_id' => 'DEV',
		], json_decode($this->bodies[0], true));
	}

	public function testSyncAsksForStateAfter(): void {
		$this->responses[] = new Response(200, ['Content-Type' => 'application/json'], '{"next_batch":"s2"}');

		$batch = $this->client->sync('s1', 'filter');

		self::assertSame('s2', $batch->nextBatch);
		self::assertSame(['/_matrix/client/v3/sync'], $this->paths);
		parse_str($this->queries[0], $query);
		self::assertSame(['since' => 's1', 'filter' => 'filter', 'timeout' => '0', 'set_presence' => 'offline', 'use_state_after' => 'true'], $query);
	}

	public function testGetLoginFlows(): void {
		$this->responses[] = new Response(200, ['Content-Type' => 'application/json'], json_encode(['flows' => [
			['type' => 'm.login.sso', 'identity_providers' => [
				['id' => 'oidc-surfconext', 'name' => 'SURFconext', 'brand' => 'surfconext'],
				['id' => 'oidc-noname'],
				['name' => 'No id'],
			]],
			['type' => 'm.login.token'],
			['type' => 'm.login.application_service'],
		]]));
		$this->responses[] = new Response(200, ['Content-Type' => 'application/json'], '{"flows":[{"type":"m.login.password"}]}');

		self::assertSame([
			'password' => false,
			'sso' => true,
			'identityProviders' => [
				['id' => 'oidc-surfconext', 'name' => 'SURFconext'],
				['id' => 'oidc-noname', 'name' => 'oidc-noname'],
			],
		], $this->client->getLoginFlows());
		self::assertSame(['password' => true, 'sso' => false, 'identityProviders' => []], $this->client->getLoginFlows());
		self::assertSame(['GET', 'GET'], $this->methods);
		self::assertSame(['/_matrix/client/v3/login', '/_matrix/client/v3/login'], $this->paths);
	}

	public function testSearchPublicRooms(): void {
		$this->responses[] = new Response(200, ['Content-Type' => 'application/json'], json_encode([
			'chunk' => [
				['room_id' => '!a:hs', 'canonical_alias' => '#a:hs', 'name' => 'A', 'topic' => 'About A', 'num_joined_members' => 3, 'avatar_url' => 'mxc://hs/x', 'join_rule' => 'knock'],
				['room_id' => '!b:hs', 'num_joined_members' => -1],
				['room_id' => '!space:hs', 'name' => 'Space', 'room_type' => 'm.space'],
				['name' => 'Without room id'],
				'invalid',
			],
			'next_batch' => 'p2',
			'total_room_count_estimate' => 134,
		]));

		self::assertSame([
			'rooms' => [
				['roomId' => '!a:hs', 'alias' => '#a:hs', 'name' => 'A', 'topic' => 'About A', 'members' => 3, 'joinRule' => 'knock'],
				['roomId' => '!b:hs', 'alias' => '', 'name' => '', 'topic' => '', 'members' => 0, 'joinRule' => 'public'],
			],
			'nextBatch' => 'p2',
			'total' => 134,
		], $this->client->searchPublicRooms('team', 20, 'p1'));
		self::assertSame(['/_matrix/client/v3/publicRooms'], $this->paths);
		self::assertSame(['POST'], $this->methods);
		self::assertSame(['limit' => 20, 'filter' => ['room_types' => [null], 'generic_search_term' => 'team'], 'since' => 'p1'], json_decode($this->bodies[0], true));
	}

	public function testSearchPublicRoomsWithoutSearchTerm(): void {
		$this->responses[] = new Response(200, ['Content-Type' => 'application/json'], '{"chunk":[],"total_room_count_estimate":-1}');

		self::assertSame(['rooms' => [], 'nextBatch' => null, 'total' => null], $this->client->searchPublicRooms('', 5));
		self::assertSame(['limit' => 5, 'filter' => ['room_types' => [null]]], json_decode($this->bodies[0], true));
	}

	public function testSearchUsers(): void {
		$this->responses[] = new Response(200, ['Content-Type' => 'application/json'], json_encode([
			'results' => [
				['user_id' => '@alice:hs', 'display_name' => 'Alice', 'avatar_url' => 'mxc://hs/a'],
				['user_id' => '@bob:hs'],
				['display_name' => 'Without user id'],
			],
			'limited' => true,
		]));

		self::assertSame([
			'users' => [
				['mxid' => '@alice:hs', 'displayName' => 'Alice'],
				['mxid' => '@bob:hs', 'displayName' => ''],
			],
			'limited' => true,
		], $this->client->searchUsers('ali', 10));
		self::assertSame(['/_matrix/client/v3/user_directory/search'], $this->paths);
		self::assertSame(['search_term' => 'ali', 'limit' => 10], json_decode($this->bodies[0], true));
	}

	public function testDownloadMedia(): void {
		$this->responses[] = new Response(200, ['Content-Type' => 'image/png'], 'png');

		self::assertSame('png', (string)$this->client->downloadMedia('mxc://example.org/abc')->getBody());
		self::assertSame(['/_matrix/client/v1/media/download/example.org/abc'], $this->paths);
	}

	public function testDownloadMediaFromOlderHomeserver(): void {
		$this->responses[] = new Response(404, ['Content-Type' => 'application/json'], '{"errcode":"M_UNRECOGNIZED","error":"Unrecognized request"}');
		$this->responses[] = new Response(200, ['Content-Type' => 'image/png'], 'png');

		self::assertSame('png', (string)$this->client->downloadMedia('mxc://example.org/abc')->getBody());
		self::assertSame(['/_matrix/client/v1/media/download/example.org/abc', '/_matrix/media/v3/download/example.org/abc'], $this->paths);
	}

	public function testUploadAndQueryKeys(): void {
		$this->responses[] = new Response(200, ['Content-Type' => 'application/json'], '{"one_time_key_counts":{"signed_curve25519":50}}');
		$this->responses[] = new Response(200, ['Content-Type' => 'application/json'], json_encode([
			'device_keys' => ['@bob:hs' => ['BOB' => ['device_id' => 'BOB'], 'INVALID' => 'x']],
			'failures' => [],
		]));

		self::assertSame(['signed_curve25519' => 50], $this->client->uploadKeys(['device_id' => 'DEV'], [], []));
		self::assertEquals(['@bob:hs' => ['BOB' => (object)['device_id' => 'BOB']]], $this->client->queryKeys(['@bob:hs']));
		self::assertSame(['/_matrix/client/v3/keys/upload', '/_matrix/client/v3/keys/query'], $this->paths);
	}

	public function testClaimKeys(): void {
		$this->responses[] = new Response(200, ['Content-Type' => 'application/json'], json_encode([
			'one_time_keys' => ['@bob:hs' => ['BOB' => ['signed_curve25519:AAAAAQ' => ['key' => 'k']], 'INVALID' => 'x']],
			'failures' => [],
		]));
		$this->responses[] = new Response(200, ['Content-Type' => 'application/json'], '{"device_keys":{"@carol:hs":{}}}');

		self::assertEquals(['@bob:hs' => ['BOB' => ['signed_curve25519:AAAAAQ' => (object)['key' => 'k']]]], $this->client->claimKeys(['@bob:hs' => ['BOB' => 'signed_curve25519']]));
		self::assertSame(['@carol:hs' => []], $this->client->queryKeys(['@carol:hs', '@unreachable:other']), 'Users without devices are returned, users that could not be queried are not');
		self::assertSame(['/_matrix/client/v3/keys/claim', '/_matrix/client/v3/keys/query'], $this->paths);
	}

	public function testSignedKeysKeepEmptyListsAndNumericKeys(): void {
		$signed = '{"a":[],"b":{},"c":{"0":"x","1":"y"},"device_id":"BOB"}';
		$this->responses[] = new Response(200, ['Content-Type' => 'application/json'], '{"device_keys":{"@bob:hs":{"BOB":' . $signed . '}},"master_keys":{"@bob:hs":' . $signed . '}}');
		$this->responses[] = new Response(200, ['Content-Type' => 'application/json'], '{"one_time_keys":{"@bob:hs":{"BOB":{"signed_curve25519:AAAAAQ":' . $signed . '}}}}');

		$keys = $this->client->getVerificationKeys('@bob:hs', 'BOB');
		self::assertNotNull($keys['device']);
		self::assertSame($signed, Canonical::encode($keys['device']));
		self::assertNotNull($keys['masterKey']);
		self::assertSame($signed, Canonical::encode($keys['masterKey']));
		self::assertNull($keys['selfSigningKey']);
		self::assertSame($signed, Canonical::encode($this->client->claimKeys(['@bob:hs' => ['BOB' => 'signed_curve25519']])['@bob:hs']['BOB']['signed_curve25519:AAAAAQ']));
	}

	public function testSyncKeepsTheVerificationStartAsSent(): void {
		$content = '{"from_device":"PHONE","hashes":["sha256"],"method":"m.sas.v1","x":[],"y":{"0":"a"}}';
		$this->responses[] = new Response(200, ['Content-Type' => 'application/json'], '{"next_batch":"s1","to_device":{"events":[{"type":"m.key.verification.request","sender":"@a:hs","content":{"x":[]}},{"type":"m.key.verification.start","sender":"@a:hs","content":' . $content . '}]}}');

		$batch = $this->client->sync('', '');
		self::assertCount(2, $batch->toDevice);
		self::assertNull($batch->toDevice[0]->canonicalContent);
		self::assertSame($content, $batch->toDevice[1]->canonicalContent);
		self::assertSame('PHONE', $batch->toDevice[1]->content['from_device']);
		self::assertNotSame($content, Canonical::encode($batch->toDevice[1]->content), 'Arrays lose the empty list and the numeric keys');
	}

	public function testKeysOfOthersWithNulPropertyNamesDoNotFailTheResponse(): void {
		$signed = '{"a":[],"device_id":"BOB"}';
		$this->responses[] = new Response(200, ['Content-Type' => 'application/json'], '{"device_keys":{"@bob:hs":{"BOB":' . $signed . '},"@mallory:hs":{"EVIL":{"\\u0000x":1}}}}');
		$this->responses[] = new Response(200, ['Content-Type' => 'application/json'], '{"next_batch":"s1","rooms":{"join":{"!r:hs":{"timeline":{"events":[{"type":"m.room.message","content":{"\\u0000x":1}}]}}}},"to_device":{"events":[{"type":"m.key.verification.start","sender":"@a:hs","content":' . $signed . '}]}}');

		$devices = $this->client->queryKeys(['@bob:hs', '@mallory:hs']);
		self::assertSame($signed, Canonical::encode($devices['@bob:hs']['BOB']));
		self::assertSame('{"\\u0000x":1}', Canonical::encode($devices['@mallory:hs']['EVIL']), 'NUL property names are kept');
		self::assertSame($signed, $this->client->sync('', '')->toDevice[0]->canonicalContent);
	}

	public function testKeyBackup(): void {
		$this->responses[] = new Response(200, ['Content-Type' => 'application/json'], '{"key":"KEY"}');
		$this->responses[] = new Response(200, ['Content-Type' => 'application/json'], '{"rooms":{"!room:hs":{"sessions":{"S1":{"first_message_index":0},"S2":"invalid"}}}}');
		$this->responses[] = new Response(200, ['Content-Type' => 'application/json'], '{"first_message_index":3}');

		self::assertSame(['key' => 'KEY'], $this->client->getAccountData('@alice:hs', 'm.secret_storage.default_key'));
		self::assertSame(['!room:hs' => ['S1' => ['first_message_index' => 0]]], $this->client->getRoomKeys('1'));
		self::assertSame(['!room:hs' => ['S2' => ['first_message_index' => 3]]], $this->client->getRoomKeys('1', '!room:hs', 'S2'));
		self::assertSame([
			'/_matrix/client/v3/user/%40alice%3Ahs/account_data/m.secret_storage.default_key',
			'/_matrix/client/v3/room_keys/keys',
			'/_matrix/client/v3/room_keys/keys/%21room%3Ahs/S2',
		], $this->paths);
		self::assertSame(['', 'version=1', 'version=1'], $this->queries);
	}

	public function testPushRules(): void {
		$this->responses[] = new Response(200, ['Content-Type' => 'application/json'], '{}');
		$this->responses[] = new Response(200, ['Content-Type' => 'application/json'], '{}');

		$this->client->setPushRule('room', '!room:example.org', ['actions' => []]);
		$this->client->deletePushRule('override', '!room:example.org');

		self::assertSame([
			'/_matrix/client/v3/pushrules/global/room/%21room%3Aexample.org',
			'/_matrix/client/v3/pushrules/global/override/%21room%3Aexample.org',
		], $this->paths);
		self::assertSame(['PUT', 'DELETE'], $this->methods);
	}

	public function testGetMessages(): void {
		$this->responses[] = new Response(200, ['Content-Type' => 'application/json'], json_encode([
			'chunk' => [
				['event_id' => '$2', 'type' => 'm.room.message', 'sender' => '@bob:example.org', 'content' => ['body' => 'Two']],
				['event_id' => '$1', 'type' => 'm.room.message', 'sender' => '@bob:example.org', 'content' => ['body' => 'One']],
			],
			'start' => 't2',
			'end' => 't1',
		]));
		$this->responses[] = new Response(200, ['Content-Type' => 'application/json'], '{"chunk":[],"start":"t1"}');

		$page = $this->client->getMessages('!room:example.org', 't2', 50);
		self::assertSame(['$2', '$1'], array_map(static fn (Event $event): string => $event->eventId, $page['events']));
		self::assertSame('t2', $page['start']);
		self::assertSame('t1', $page['end']);
		self::assertSame(['/_matrix/client/v3/rooms/%21room%3Aexample.org/messages'], $this->paths);
		self::assertSame(['from=t2&dir=b&limit=50'], $this->queries);

		self::assertSame(['events' => [], 'start' => 't1', 'end' => null], $this->client->getMessages('!room:example.org', 't1', 50));
	}

	public function testGetMessagesForwardsFromTheFirstVisibleEvent(): void {
		$this->responses[] = new Response(200, ['Content-Type' => 'application/json'], json_encode([
			'chunk' => [
				['event_id' => '$1', 'type' => 'm.room.create', 'sender' => '@bob:example.org', 'state_key' => '', 'content' => []],
				['event_id' => '$2', 'type' => 'm.room.message', 'sender' => '@bob:example.org', 'content' => ['body' => 'One']],
			],
			'start' => 't0',
			'end' => 't2',
		]));

		$page = $this->client->getMessages('!room:example.org', null, 100, true);

		self::assertSame(['$1', '$2'], array_map(static fn (Event $event): string => $event->eventId, $page['events']));
		self::assertSame('t2', $page['end']);
		self::assertSame(['dir=f&limit=100'], $this->queries);
	}

	public function testGetHistoryVisibility(): void {
		$this->responses[] = new Response(200, ['Content-Type' => 'application/json'], '{"history_visibility":"joined"}');
		$this->responses[] = new Response(404, ['Content-Type' => 'application/json'], '{"errcode":"M_NOT_FOUND","error":"Event not found"}');

		self::assertSame('joined', $this->client->getHistoryVisibility('!room:example.org'));
		self::assertSame(['/_matrix/client/v3/rooms/%21room%3Aexample.org/state/m.room.history_visibility/'], $this->paths);
		// Rooms without a setting use the default of the spec
		self::assertSame('shared', $this->client->getHistoryVisibility('!room:example.org'));
	}

	public function testGetTokenAfter(): void {
		$this->responses[] = new Response(200, ['Content-Type' => 'application/json'], json_encode([
			'event' => ['event_id' => '$1', 'type' => 'm.room.message', 'sender' => '@bob:example.org', 'content' => []],
			'start' => 't0',
			'end' => 't1',
		]));
		$this->responses[] = new Response(200, ['Content-Type' => 'application/json'], '{"event":{}}');

		self::assertSame('t1', $this->client->getTokenAfter('!room:example.org', '$1'));
		self::assertSame(['/_matrix/client/v3/rooms/%21room%3Aexample.org/context/%241'], $this->paths);
		self::assertSame(['limit=0'], $this->queries);
		self::assertNull($this->client->getTokenAfter('!room:example.org', '$1'));
	}

	public function testGetMemberEvents(): void {
		$members = json_encode(['chunk' => [
			['event_id' => '$1', 'type' => 'm.room.member', 'sender' => '@bob:example.org', 'state_key' => '@bob:example.org', 'content' => ['membership' => 'join', 'displayname' => 'Bob']],
			['event_id' => '$2', 'type' => 'm.room.member', 'sender' => '@bob:example.org', 'state_key' => '@carol:example.org', 'content' => ['membership' => 'invite']],
			['event_id' => '$3', 'type' => 'm.room.member', 'sender' => '@bob:example.org', 'state_key' => '@dave:example.org', 'content' => ['membership' => 'ban']],
			['event_id' => '$4', 'type' => 'm.room.message', 'sender' => '@bob:example.org', 'content' => ['body' => 'Not a member']],
		]]);
		$this->responses[] = new Response(200, ['Content-Type' => 'application/json'], $members);
		$this->responses[] = new Response(200, ['Content-Type' => 'application/json'], $members);

		$events = $this->client->getMemberEvents('!room:example.org', 's42');
		self::assertSame(['@bob:example.org', '@carol:example.org', '@dave:example.org'], array_map(static fn (Event $event): ?string => $event->stateKey, $events));
		self::assertSame('Bob', $events[0]->content['displayname']);
		self::assertSame(['@bob:example.org', '@carol:example.org'], $this->client->getRoomMembers('!room:example.org'));

		self::assertSame(['/_matrix/client/v3/rooms/%21room%3Aexample.org/members', '/_matrix/client/v3/rooms/%21room%3Aexample.org/members'], $this->paths);
		self::assertSame(['not_membership=leave&at=s42', 'not_membership=leave'], $this->queries);
	}

	public function testDownloadThumbnail(): void {
		$this->responses[] = new Response(404, ['Content-Type' => 'application/json'], '{"errcode":"M_UNRECOGNIZED","error":"Unrecognized request"}');
		$this->responses[] = new Response(200, ['Content-Type' => 'image/png'], 'png');

		self::assertSame('png', (string)$this->client->downloadThumbnail('mxc://example.org/abc', 640, false)->getBody());
		self::assertSame(['/_matrix/client/v1/media/thumbnail/example.org/abc', '/_matrix/media/v3/thumbnail/example.org/abc'], $this->paths);
		self::assertSame(['width=640&height=640&method=scale', 'width=640&height=640&method=scale'], $this->queries);
	}

	public function testDownloadMissingMedia(): void {
		$this->responses[] = new Response(404, ['Content-Type' => 'application/json'], '{"errcode":"M_NOT_FOUND","error":"Not found"}');

		try {
			$this->client->downloadMedia('mxc://example.org/abc');
			self::fail('Expected exception');
		} catch (MatrixException $e) {
			self::assertSame('M_NOT_FOUND', $e->getErrcode());
		}
		self::assertCount(1, $this->paths);
	}

	public function testDownloadFollowsRedirects(): void {
		$this->responses[] = new Response(307, ['Location' => '/media/abc']);
		$this->responses[] = new Response(308, ['Location' => 'https://cdn.example.com/abc?signature=1']);
		$this->responses[] = new Response(200, ['Content-Type' => 'image/png'], 'png');

		self::assertSame('png', (string)$this->client->withAccessToken('syt')->downloadMedia('mxc://example.org/abc')->getBody());
		self::assertSame([
			'https://matrix.example.org/_matrix/client/v1/media/download/example.org/abc Bearer syt',
			'https://matrix.example.org/media/abc Bearer syt',
			'https://cdn.example.com/abc?signature=1',
		], $this->requests);
	}

	public static function dataRefusedRedirect(): array {
		return [
			'other protocol' => ['file:///etc/passwd', 1],
			'invalid' => ['https://', 1],
			'endless' => ['https://matrix.example.org/abc', 6],
		];
	}

	#[DataProvider('dataRefusedRedirect')]
	public function testDownloadRefusesRedirect(string $location, int $requests): void {
		$this->responses = array_fill(0, 10, new Response(307, ['Location' => $location]));

		try {
			$this->client->downloadMedia('mxc://example.org/abc');
			self::fail('Expected exception');
		} catch (MatrixException $e) {
			self::assertSame(307, $e->getHttpStatus());
		}
		self::assertCount($requests, $this->requests);
	}

	public function testOtherRequestsAreNotRedirected(): void {
		$this->responses[] = new Response(307, ['Location' => 'https://matrix.example.org/other'], '{}');

		try {
			$this->transport->get('/_matrix/client/v3/account/whoami');
			self::fail('Expected exception');
		} catch (MatrixException $e) {
			self::assertSame(307, $e->getHttpStatus());
		}
		self::assertCount(1, $this->requests);
	}

	public static function dataInvalidContentUri(): array {
		return [
			['mxc://example.org/../../admin'],
			['mxc://../config'],
			['mxc://./config'],
			['mxc://user@example.org/abc'],
			['mxc://example.org?query/abc'],
			["mxc://example.org/abc\n"],
		];
	}

	#[DataProvider('dataInvalidContentUri')]
	public function testDownloadInvalidContentUri(string $mxc): void {
		$this->expectException(\InvalidArgumentException::class);
		$this->client->downloadMedia($mxc);
	}

	public function testRateLimitedLogin(): void {
		$this->responses[] = new Response(429, ['Content-Type' => 'application/json'], '{"errcode":"M_LIMIT_EXCEEDED","error":"Too Many Requests","retry_after_ms":125000}');

		try {
			$this->client->loginWithPassword('alice', 'secret', 'Talk');
			self::fail('The login should be rate limited');
		} catch (RateLimitedException $e) {
			self::assertSame(429, $e->getHttpStatus());
			self::assertSame(125000, $e->getRetryAfterMs());
		}
	}

	public function testRateLimitedWithoutRetryAfter(): void {
		$this->responses[] = new Response(429, ['Content-Type' => 'application/json'], '{"errcode":"M_LIMIT_EXCEEDED","error":"Too Many Requests"}');

		try {
			$this->client->loginWithPassword('alice', 'secret', 'Talk');
			self::fail('The login should be rate limited');
		} catch (RateLimitedException $e) {
			self::assertNull($e->getRetryAfterMs());
		}
	}

	public function testPutWaitsAsLongAsTheHomeserverAsks(): void {
		$sleeps = [];
		$this->transport->setSleep(static function (int $milliseconds) use (&$sleeps): void {
			$sleeps[] = $milliseconds;
		});
		$this->responses[] = new Response(429, ['Content-Type' => 'application/json'], '{"errcode":"M_LIMIT_EXCEEDED","error":"Too Many Requests","retry_after_ms":1200}');
		$this->responses[] = new Response(503, ['Content-Type' => 'application/json'], '{"errcode":"M_UNKNOWN","error":"Unavailable"}');
		$this->responses[] = new Response(200, ['Content-Type' => 'application/json'], '{}');

		$this->client->sendToDevice('m.dummy', [], 'txn1');

		self::assertSame([1200, 500], $sleeps);
		self::assertSame(['PUT', 'PUT', 'PUT'], $this->methods);
	}
}
