<?php

declare(strict_types=1);
/**
 * SPDX-FileCopyrightText: 2026 Nextcloud GmbH and Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\Talk\Tests\php\Matrix\Service;

use OC\Memcache\ArrayCache;
use OCA\Talk\Matrix\Client\Client;
use OCA\Talk\Matrix\Client\Crypto\Backup;
use OCA\Talk\Matrix\Client\Crypto\Base64;
use OCA\Talk\Matrix\Client\Crypto\CryptoException;
use OCA\Talk\Matrix\Client\Crypto\DeviceKeys;
use OCA\Talk\Matrix\Client\Crypto\Kdf;
use OCA\Talk\Matrix\Client\Crypto\Keys;
use OCA\Talk\Matrix\Client\Crypto\Megolm\InboundSession;
use OCA\Talk\Matrix\Client\Crypto\Megolm\OutboundSession;
use OCA\Talk\Matrix\Client\Crypto\MegolmEnvelope;
use OCA\Talk\Matrix\Client\Crypto\Olm\Account as OlmAccount;
use OCA\Talk\Matrix\Client\Crypto\Olm\Message;
use OCA\Talk\Matrix\Client\Crypto\Olm\Session;
use OCA\Talk\Matrix\Client\Crypto\OlmEnvelope;
use OCA\Talk\Matrix\Client\Crypto\Verification\SasVerification;
use OCA\Talk\Matrix\Client\Exception\MatrixException;
use OCA\Talk\Matrix\Client\Model\Event;
use OCA\Talk\Matrix\Client\Model\SyncBatch;
use OCA\Talk\Matrix\Model\Account;
use OCA\Talk\Matrix\Model\AccountMapper;
use OCA\Talk\Matrix\Model\InboundGroupSession;
use OCA\Talk\Matrix\Model\InboundGroupSessionMapper;
use OCA\Talk\Matrix\Model\MatrixDevice;
use OCA\Talk\Matrix\Model\MatrixDeviceMapper;
use OCA\Talk\Matrix\Model\OlmSession;
use OCA\Talk\Matrix\Model\OlmSessionMapper;
use OCA\Talk\Matrix\Model\OutboundGroupSession;
use OCA\Talk\Matrix\Model\OutboundGroupSessionMapper;
use OCA\Talk\Matrix\Service\CryptoService;
use OCA\Talk\Matrix\Service\ExclusiveLock;
use OCA\Talk\Matrix\Service\VerificationService;
use OCP\AppFramework\Utility\ITimeFactory;
use OCP\ICacheFactory;
use OCP\Lock\ILockingProvider;
use OCP\Security\ICrypto;
use OCP\Security\ISecureRandom;
use PHPUnit\Framework\MockObject\MockObject;
use Psr\Log\LoggerInterface;
use Test\TestCase;

class CryptoServiceTest extends TestCase {
	/** See BackupTest for the known answers */
	private const string RECOVERY_KEY = 'EsSz ykH7 LCZx 7Cae cmKD wcmY JRXi Ybtu 8iQ3 t8Ez nRwK pUY1';
	private const string BACKUP_PUBLIC_KEY = 'E75P6uryBMf9M1j8nAByGIHRdCeBKCJ+xnTzf3/pe20';
	private Client&MockObject $client;
	private MatrixDeviceMapper&MockObject $deviceMapper;
	private VerificationService&MockObject $verificationService;
	private AccountMapper&MockObject $accountMapper;
	private Account $account;
	/** @var array<string, array<string, array<string, mixed>>> Published device keys indexed by user and device */
	private array $published = [];
	/** @var list<array{0: array, 1: array, 2: array}> */
	private array $uploads = [];
	/** Whether the next upload reaches the server but fails for the client */
	private bool $failUpload = false;
	/** @var array<string, MatrixDevice> */
	private array $devices = [];
	/** @var list<OlmSession> */
	private array $olmSessions = [];
	private int $now = 0;
	/** @var array<string, InboundGroupSession> */
	private array $groupSessions = [];
	/** @var array<string, OutboundGroupSession> */
	private array $outboundSessions = [];
	/** @var array<string, array<string, array<string, mixed>>> Claimable one-time keys indexed by user and device */
	private array $oneTimeKeys = [];
	/** @var list<array{0: string, 1: array}> */
	private array $toDevice = [];
	/** @var array<string, array<string, mixed>> Account data of the user indexed by type */
	private array $accountData = [];
	private string $backupPublicKey = self::BACKUP_PUBLIC_KEY;
	/** @var array{device: ?array<string, mixed>, masterKey: ?array<string, mixed>, selfSigningKey: ?array<string, mixed>} Cross-signing keys the homeserver publishes */
	private array $verificationKeys = ['device' => null, 'masterKey' => null, 'selfSigningKey' => null];
	/** @var array<string, array<string, array<string, mixed>>> Sessions of the key backup indexed by room and session */
	private array $backupSessions = [];
	private CryptoService $service;

	protected function setUp(): void {
		parent::setUp();
		if (!function_exists('sodium_crypto_sign_verify_detached')) {
			$this->markTestSkipped('The sodium extension is not available');
		}

		$this->account = Account::fromRow(['id' => '7', 'mxid' => '@alice:hs', 'device_id' => 'ALICE']);
		$this->client = $this->createMock(Client::class);
		$this->client->method('uploadKeys')->willReturnCallback(function (array $deviceKeys, array $oneTimeKeys, array $fallbackKeys): array {
			$this->uploads[] = [$deviceKeys, $oneTimeKeys, $fallbackKeys];
			if ($this->failUpload) {
				$this->failUpload = false;
				throw new MatrixException('Timeout', 0);
			}
			return [];
		});
		$this->client->method('getAccountData')->willReturnCallback(fn (string $userId, string $type): array => $this->accountData[$type] ?? throw new MatrixException('Not found', 404, 'M_NOT_FOUND'));
		$this->client->method('getRoomKeysVersion')->willReturnCallback(fn (): array => ['algorithm' => Backup::ALGORITHM, 'version' => '1', 'auth_data' => ['public_key' => $this->backupPublicKey]]);
		$this->client->method('getRoomKeys')->willReturnCallback(function (string $version, ?string $roomId = null, ?string $sessionId = null): array {
			if ($roomId === null) {
				return $this->backupSessions;
			}
			return isset($this->backupSessions[$roomId][$sessionId]) ? [$roomId => [$sessionId => $this->backupSessions[$roomId][$sessionId]]] : throw new MatrixException('Not found', 404, 'M_NOT_FOUND');
		});
		$this->client->method('getVerificationKeys')->willReturnCallback(fn (): array => $this->verificationKeys);
		$this->client->method('queryKeys')->willReturnCallback(fn (array $userIds): array => array_intersect_key($this->published, array_flip($userIds)));

		$this->deviceMapper = $this->createMock(MatrixDeviceMapper::class);
		$this->deviceMapper->method('findForUser')->willReturnCallback(function (string $accountId, string $mxid): array {
			$devices = [];
			foreach ($this->devices as $device) {
				if ($device->getMxid() === $mxid) {
					$devices[$device->getDeviceId()] = $device;
				}
			}
			return $devices;
		});
		$this->deviceMapper->method('insert')->willReturnCallback(function (MatrixDevice $device): MatrixDevice {
			$this->devices[$device->getMxid() . '/' . $device->getDeviceId()] = $device;
			return $device;
		});
		$this->deviceMapper->method('update')->willReturnArgument(0);
		$this->deviceMapper->method('delete')->willReturnCallback(function (MatrixDevice $device): MatrixDevice {
			unset($this->devices[$device->getMxid() . '/' . $device->getDeviceId()]);
			return $device;
		});
		$this->deviceMapper->method('markOutdated')->willReturnCallback(function (string $accountId, string $mxid): void {
			foreach ($this->devices as $device) {
				if ($device->getMxid() === $mxid) {
					$device->setOutdated(true);
				}
			}
		});

		$olmSessionMapper = $this->createMock(OlmSessionMapper::class);
		$olmSessionMapper->method('findForDevice')->willReturnCallback(fn (string $accountId, string $mxid, string $senderKey): array => array_values(array_filter($this->olmSessions, static fn (OlmSession $session): bool => $session->getMxid() === $mxid && $session->getSenderKey() === $senderKey)));
		$olmSessionMapper->method('insert')->willReturnCallback(function (OlmSession $session): OlmSession {
			$this->olmSessions[] = $session;
			return $session;
		});

		$groupSessionMapper = $this->createMock(InboundGroupSessionMapper::class);
		$groupSessionMapper->method('find')->willReturnCallback(fn (string $accountId, string $roomId, string $senderKey, string $sessionId, string $claimedEd25519): ?InboundGroupSession => $this->groupSessions[$roomId . '/' . $senderKey . '/' . $sessionId . '/' . $claimedEd25519] ?? null);
		$groupSessionMapper->method('findBySessionId')->willReturnCallback(function (string $accountId, string $roomId, string $sessionId): array {
			$sessions = array_values(array_filter($this->groupSessions, static fn (InboundGroupSession $session): bool => $session->getRoomId() === $roomId && $session->getSessionId() === $sessionId));
			usort($sessions, static fn (InboundGroupSession $a, InboundGroupSession $b): int => $b->getAuthenticated() <=> $a->getAuthenticated());
			return $sessions;
		});
		$groupSessionMapper->method('insert')->willReturnCallback(function (InboundGroupSession $session): InboundGroupSession {
			$this->groupSessions[$session->getRoomId() . '/' . $session->getSenderKey() . '/' . $session->getSessionId() . '/' . $session->getClaimedEd25519()] = $session;
			return $session;
		});

		$outboundMapper = $this->createMock(OutboundGroupSessionMapper::class);
		$outboundMapper->method('find')->willReturnCallback(fn (string $accountId, string $roomId): ?OutboundGroupSession => $this->outboundSessions[$roomId] ?? null);
		$outboundMapper->method('insert')->willReturnCallback(fn (OutboundGroupSession $session): OutboundGroupSession => $this->outboundSessions[$session->getRoomId()] = OutboundGroupSession::fromRow([
			'id' => (string)(count($this->outboundSessions) + 1),
			'account_id' => $session->getAccountId(),
			'room_id' => $session->getRoomId(),
			'pickle' => $session->getPickle(),
			'shared_with' => $session->getSharedWith(),
		]));
		$olmSessionMapper->method('update')->willReturnArgument(0);
		$this->client->method('claimKeys')->willReturnCallback(fn (array $devices): array => array_intersect_key($this->oneTimeKeys, $devices));
		$this->client->method('sendToDevice')->willReturnCallback(function (string $type, array $messages): void {
			$this->toDevice[] = [$type, $messages];
		});
		$secureRandom = $this->createMock(ISecureRandom::class);
		$secureRandom->method('generate')->willReturn('txn');
		$this->verificationService = $this->createMock(VerificationService::class);
		$crypto = $this->createMock(ICrypto::class);
		$crypto->method('encrypt')->willReturnCallback(static fn (string $plain): string => 'encrypted:' . $plain);
		$crypto->method('decrypt')->willReturnCallback(static fn (string $cipher): string => substr($cipher, strlen('encrypted:')));
		$crypto->method('calculateHMAC')->willReturnCallback(static fn (string $message): string => hash_hmac('sha512', $message, 'secret', true));

		$cacheFactory = $this->createMock(ICacheFactory::class);
		$cacheFactory->method('createDistributed')->willReturnCallback(static fn (string $prefix): ArrayCache => new ArrayCache($prefix));

		$timeFactory = $this->createMock(ITimeFactory::class);
		$timeFactory->method('getTime')->willReturnCallback(fn (): int => $this->now);
		$this->accountMapper = $this->createMock(AccountMapper::class);
		$this->service = new CryptoService(
			$this->accountMapper,
			$this->deviceMapper,
			$olmSessionMapper,
			$groupSessionMapper,
			$outboundMapper,
			$this->verificationService,
			new ExclusiveLock($this->createMock(ILockingProvider::class)),
			$secureRandom,
			$crypto,
			$timeFactory,
			$this->createMock(LoggerInterface::class),
			$cacheFactory,
		);
	}

	/**
	 * Stored session with the id, the authenticated one first
	 */
	private function groupSession(string $sessionId): ?InboundGroupSession {
		foreach ($this->groupSessions as $session) {
			if ($session->getSessionId() === $sessionId && $session->getAuthenticated()) {
				return $session;
			}
		}
		foreach ($this->groupSessions as $session) {
			if ($session->getSessionId() === $sessionId) {
				return $session;
			}
		}
		return null;
	}

	private static function batch(array $raw = []): SyncBatch {
		return SyncBatch::fromArray($raw + ['next_batch' => 'next']);
	}

	/**
	 * First sync of the account, returns its published device keys and one of its one-time keys
	 *
	 * @return array{0: DeviceKeys, 1: string}
	 */
	private function bootstrap(): array {
		$this->service->processSync($this->account, $this->client, self::batch());
		[$deviceKeys, $oneTimeKeys] = $this->uploads[0];
		return [DeviceKeys::fromArray('@alice:hs', 'ALICE', $deviceKeys), (string)reset($oneTimeKeys)['key']];
	}

	/**
	 * A device of another user that publishes its keys
	 */
	private function device(string $mxid, string $deviceId): OlmAccount {
		$olm = OlmAccount::create();
		$this->published[$mxid][$deviceId] = $olm->deviceKeys($mxid, $deviceId);
		return $olm;
	}

	/**
	 * To-device event with the room key of the outbound session, Olm encrypted for our device
	 */
	private static function roomKeyEvent(OlmAccount $from, string $sender, string $deviceId, array $ourDevice, OutboundSession $outbound): array {
		return self::toDeviceEvent($from, $sender, $deviceId, $ourDevice, 'm.room_key', MegolmEnvelope::roomKeyContent($outbound, '!room:hs'));
	}

	/**
	 * Olm encrypted to-device event for our device
	 */
	private static function toDeviceEvent(OlmAccount $from, string $sender, string $deviceId, array $ourDevice, string $type, array $content): array {
		[$ourKeys, $ourOneTimeKey] = $ourDevice;
		$session = Session::createOutbound($from, Base64::decode($ourKeys->curve25519), Base64::decode($ourOneTimeKey));
		return [
			'type' => 'm.room.encrypted',
			'sender' => $sender,
			'content' => OlmEnvelope::encrypt($from, $sender, $deviceId, $session, $ourKeys, $type, $content),
		];
	}

	private static function roomEvent(OlmAccount $from, OutboundSession $outbound, string $sender, string $body): Event {
		return new Event('$event', 'm.room.encrypted', $sender, MegolmEnvelope::encrypt($outbound, $from, 'DEV', '!room:hs', 'm.room.message', ['msgtype' => 'm.text', 'body' => $body]));
	}

	public function testFirstSyncPublishesKeys(): void {
		[$deviceKeys] = $this->bootstrap();

		self::assertCount(1, $this->uploads);
		[, $oneTimeKeys, $fallbackKeys] = $this->uploads[0];
		self::assertCount(CryptoService::ONE_TIME_KEYS, $oneTimeKeys);
		self::assertCount(1, $fallbackKeys);
		self::assertTrue($deviceKeys->supportsMegolm());
		self::assertStringStartsWith('encrypted:', (string)$this->account->getOlmAccount());

		$this->service->processSync($this->account, $this->client, self::batch(['device_one_time_keys_count' => ['signed_curve25519' => 40], 'device_unused_fallback_key_types' => ['signed_curve25519']]));
		self::assertCount(1, $this->uploads, 'Nothing is uploaded while enough keys are there');
	}

	public function testUsedKeysAreReplaced(): void {
		$this->bootstrap();

		$this->service->processSync($this->account, $this->client, self::batch(['device_one_time_keys_count' => ['signed_curve25519' => 10], 'device_unused_fallback_key_types' => []]));

		self::assertCount(2, $this->uploads);
		[, $oneTimeKeys, $fallbackKeys] = $this->uploads[1];
		self::assertCount(CryptoService::ONE_TIME_KEYS - 10, $oneTimeKeys);
		self::assertCount(1, $fallbackKeys);
	}

	public function testKeysOfFailedUploadAreUploadedAgain(): void {
		$this->bootstrap();
		$this->failUpload = true;
		$batch = self::batch(['device_one_time_keys_count' => ['signed_curve25519' => 10], 'device_unused_fallback_key_types' => []]);

		// The failed upload does not fail the batch, the keys are uploaded with the next one
		$this->service->processSync($this->account, $this->client, $batch);
		$this->service->processSync($this->account, $this->client, self::batch());

		self::assertCount(3, $this->uploads);
		self::assertSame(array_slice($this->uploads[1], 1), array_slice($this->uploads[2], 1), 'The same keys with the same ids');
	}

	public function testRoomKeyDecryptsMessagesOfTheSender(): void {
		$ourDevice = $this->bootstrap();
		$bob = $this->device('@bob:hs', 'BOB');
		$outbound = OutboundSession::create(0);

		$roomKeys = $this->service->processSync($this->account, $this->client, self::batch(['to_device' => ['events' => [self::roomKeyEvent($bob, '@bob:hs', 'BOB', $ourDevice, $outbound)]]]));

		self::assertSame([['!room:hs', $outbound->getId()]], $roomKeys);
		self::assertSame('@bob:hs', $this->groupSession($outbound->getId())->getSender());
		self::assertCount(1, $this->olmSessions);

		$decrypted = $this->service->decryptRoomEvent($this->account, $this->client, '!room:hs', self::roomEvent($bob, $outbound, '@bob:hs', 'Hello'));
		self::assertSame('m.room.message', $decrypted?->type);
		self::assertSame('Hello', $decrypted->getBody());
		self::assertSame($outbound->getId(), $decrypted->megolmSession);
		self::assertSame(0, $decrypted->megolmIndex);

		self::assertNull($this->service->decryptRoomEvent($this->account, $this->client, '!room:hs', self::roomEvent($bob, $outbound, '@carol:hs', 'Not from Bob')), 'Only messages of the user that shared the key are decrypted');
		self::assertNull($this->service->decryptRoomEvent($this->account, $this->client, '!other:hs', self::roomEvent($bob, OutboundSession::create(0), '@bob:hs', 'Unknown key')));
	}

	public function testRoomKeyFromDeviceOfAnotherUserIsIgnored(): void {
		$ourDevice = $this->bootstrap();
		$this->device('@bob:hs', 'BOB');
		$mallory = OlmAccount::create();

		$roomKeys = $this->service->processSync($this->account, $this->client, self::batch(['to_device' => ['events' => [self::roomKeyEvent($mallory, '@bob:hs', 'MALLORY', $ourDevice, OutboundSession::create(0))]]]));

		self::assertSame([], $roomKeys);
		self::assertSame([], $this->groupSessions);
	}

	public function testReplayedRoomKeyStartsNoNewSession(): void {
		$ourDevice = $this->bootstrap();
		$bob = $this->device('@bob:hs', 'BOB');
		$event = self::roomKeyEvent($bob, '@bob:hs', 'BOB', $ourDevice, OutboundSession::create(0));
		self::assertCount(1, $this->service->processSync($this->account, $this->client, self::batch(['to_device' => ['events' => [$event]]])));

		// The batch is delivered again
		self::assertSame([], $this->service->processSync($this->account, $this->client, self::batch(['to_device' => ['events' => [$event]]])));

		self::assertSame([], $this->toDevice, 'No new Olm session is started with the device');
		self::assertCount(1, $this->olmSessions);
	}

	public function testRelabelledMessageStartsNoSession(): void {
		$ourDevice = $this->bootstrap();
		$bob = $this->device('@bob:hs', 'BOB');
		$event = self::roomKeyEvent($bob, '@bob:hs', 'BOB', $ourDevice, OutboundSession::create(0));
		// The homeserver claims the message of Bob comes from Mallory
		$event['sender'] = '@mallory:hs';

		self::assertSame([], $this->service->processSync($this->account, $this->client, self::batch(['to_device' => ['events' => [$event]]])));
		self::assertSame([], $this->olmSessions, 'The session is not stored for Mallory');
		self::assertSame([], $this->groupSessions);

		// The one-time key is kept, so the message still starts the session when it comes from Bob
		$event['sender'] = '@bob:hs';
		self::assertCount(1, $this->service->processSync($this->account, $this->client, self::batch(['to_device' => ['events' => [$event]]])));
		self::assertCount(1, $this->olmSessions);
		self::assertSame('@bob:hs', $this->olmSessions[0]->getMxid());
	}

	public function testOneTimeKeyOfRelabelledMessageIsRemovedLater(): void {
		$ourDevice = $this->bootstrap();
		$bob = $this->device('@bob:hs', 'BOB');
		$event = self::roomKeyEvent($bob, '@bob:hs', 'BOB', $ourDevice, OutboundSession::create(0));
		$event['sender'] = '@mallory:hs';
		$this->service->processSync($this->account, $this->client, self::batch(['to_device' => ['events' => [$event]]]));

		$this->now += CryptoService::ONE_TIME_KEY_HOLD + 1;
		$this->service->processSync($this->account, $this->client, self::batch());

		$event['sender'] = '@bob:hs';
		self::assertSame([], $this->service->processSync($this->account, $this->client, self::batch(['to_device' => ['events' => [$event]]])));
		self::assertSame([], $this->olmSessions, 'The one-time key is gone');
	}

	public function testChangedDeviceKeysAreNotTrusted(): void {
		$ourDevice = $this->bootstrap();
		$this->device('@bob:hs', 'BOB');
		$this->service->processSync($this->account, $this->client, self::batch(['to_device' => ['events' => [self::roomKeyEvent(OlmAccount::create(), '@bob:hs', 'BOB', $ourDevice, OutboundSession::create(0))]]]));
		self::assertArrayHasKey('@bob:hs/BOB', $this->devices, 'The devices of Bob were queried');

		// The device is published again with other keys
		$impostor = $this->device('@bob:hs', 'BOB');
		[, $oneTimeKeys] = $this->uploads[0];
		$roomKeys = $this->service->processSync($this->account, $this->client, self::batch([
			'device_lists' => ['changed' => ['@bob:hs']],
			'to_device' => ['events' => [self::roomKeyEvent($impostor, '@bob:hs', 'BOB', [$ourDevice[0], (string)array_values($oneTimeKeys)[1]['key']], OutboundSession::create(0))]],
		]));

		self::assertSame([], $roomKeys);
		self::assertFalse($this->devices['@bob:hs/BOB']->getOutdated());
		self::assertNotSame($impostor->getIdentityKeyBase64(), $this->devices['@bob:hs/BOB']->getCurve25519());
	}

	public function testWipe(): void {
		$this->bootstrap();
		$this->deviceMapper->expects(self::once())->method('deleteForAccount')->with('7');

		$this->service->wipe($this->account);

		self::assertNull($this->account->getOlmAccount());
	}

	public function testVerificationEventsOfOwnDevices(): void {
		$this->bootstrap();
		$phone = $this->device('@alice:hs', 'PHONE');
		$this->verificationService->expects(self::once())
			->method('handle')
			->with($this->account, $this->client, 'm.key.verification.ready', ['transaction_id' => 'txn'], self::callback(static fn (\Closure $deviceEd25519): bool => $deviceEd25519('PHONE') === $phone->getSigningKeyBase64() && $deviceEd25519('OTHER') === null));

		$this->service->processSync($this->account, $this->client, self::batch(['to_device' => ['events' => [
			['type' => 'm.key.verification.ready', 'sender' => '@alice:hs', 'content' => ['transaction_id' => 'txn']],
			['type' => 'm.key.verification.ready', 'sender' => '@mallory:hs', 'content' => ['transaction_id' => 'txn']],
		]]]));
	}

	public function testFailingVerificationEventDoesNotBlockTheSync(): void {
		$ourDevice = $this->bootstrap();
		$bob = $this->device('@bob:hs', 'BOB');
		$outbound = OutboundSession::create(0);
		$this->verificationService->method('handle')->willThrowException(new \TypeError('Malformed'));

		$roomKeys = $this->service->processSync($this->account, $this->client, self::batch(['to_device' => ['events' => [
			['type' => 'm.key.verification.ready', 'sender' => '@alice:hs', 'content' => ['transaction_id' => 'txn']],
			self::roomKeyEvent($bob, '@bob:hs', 'BOB', $ourDevice, $outbound),
		]]]));

		self::assertSame([['!room:hs', $outbound->getId()]], $roomKeys);
	}

	public function testSigningKey(): void {
		self::assertNull($this->service->getSigningKey($this->account));
		[$deviceKeys] = $this->bootstrap();
		self::assertSame($deviceKeys->ed25519, $this->service->getSigningKey($this->account));
	}

	/**
	 * A device of another user that publishes its keys and a one-time key
	 */
	private function deviceWithOneTimeKey(string $mxid, string $deviceId): OlmAccount {
		$olm = $this->device($mxid, $deviceId);
		$olm->generateOneTimeKeys(1);
		$this->oneTimeKeys[$mxid][$deviceId] = $olm->keysForUpload($mxid, $deviceId)['one_time_keys'];
		return $olm;
	}

	/**
	 * The room key the device got with the last to-device message
	 */
	private function receivedRoomKey(OlmAccount $olm, string $mxid, string $deviceId): InboundSession {
		[$type, $messages] = end($this->toDevice);
		self::assertSame('m.room.encrypted', $type);
		$content = $messages[$mxid][$deviceId];
		$ciphertext = OlmEnvelope::ourCiphertext($content, $olm);
		['plaintext' => $plaintext] = Session::fromPreKeyMessage($olm, $ciphertext['body'], Base64::decode($content['sender_key']));
		$payload = OlmEnvelope::validatePayload($plaintext, '@alice:hs', $olm, $mxid);
		self::assertSame('m.room_key', $payload['type']);
		return InboundSession::fromSessionKey($payload['content']['session_key']);
	}

	public function testUndecryptableMessageStartsNewSession(): void {
		[$ourKeys] = $this->bootstrap();
		$bob = $this->deviceWithOneTimeKey('@bob:hs', 'BOB');
		// Encrypted with a one-time key the device does not have (anymore)
		$event = self::roomKeyEvent($bob, '@bob:hs', 'BOB', [$ourKeys, Base64::encode(Keys::curve25519KeyPair()['public'])], OutboundSession::create(0));

		self::assertSame([], $this->service->processSync($this->account, $this->client, self::batch(['to_device' => ['events' => [$event]]])));

		self::assertCount(1, $this->toDevice);
		[$type, $messages] = $this->toDevice[0];
		self::assertSame('m.room.encrypted', $type);
		$content = $messages['@bob:hs']['BOB'];
		['plaintext' => $plaintext] = Session::fromPreKeyMessage($bob, OlmEnvelope::ourCiphertext($content, $bob)['body'], Base64::decode($content['sender_key']));
		self::assertSame('m.dummy', OlmEnvelope::validatePayload($plaintext, '@alice:hs', $bob, '@bob:hs')['type']);

		$this->service->processSync($this->account, $this->client, self::batch(['to_device' => ['events' => [$event]]]));
		self::assertCount(1, $this->toDevice, 'A new session is started at most once per interval');
	}

	public function testSessionWithTheIdentityKeyOfAnotherUserIsNotUsedForThem(): void {
		[$ourKeys] = $this->bootstrap();
		$bob = $this->deviceWithOneTimeKey('@bob:hs', 'BOB');
		// Mallory publishes the identity key of Bob with her own signing key and one-time key
		$mallory = OlmAccount::create();
		$this->published['@mallory:hs']['MALLORY'] = $mallory->signJson([
			'user_id' => '@mallory:hs',
			'device_id' => 'MALLORY',
			'algorithms' => ['m.olm.v1.curve25519-aes-sha2', 'm.megolm.v1.aes-sha2'],
			'keys' => [
				'curve25519:MALLORY' => $bob->getIdentityKeyBase64(),
				'ed25519:MALLORY' => $mallory->getSigningKeyBase64(),
			],
		], '@mallory:hs', 'MALLORY');
		$mallory->generateOneTimeKeys(1);
		$this->oneTimeKeys['@mallory:hs']['MALLORY'] = $mallory->keysForUpload('@mallory:hs', 'MALLORY')['one_time_keys'];

		// A message that cannot be decrypted starts a session with the device of Mallory, which Bob cannot read
		$this->service->processSync($this->account, $this->client, self::batch(['to_device' => ['events' => [[
			'type' => 'm.room.encrypted',
			'sender' => '@mallory:hs',
			'content' => [
				'algorithm' => OlmEnvelope::ALGORITHM,
				'sender_key' => $bob->getIdentityKeyBase64(),
				'ciphertext' => [$ourKeys->curve25519 => ['type' => Message::TYPE_NORMAL, 'body' => 'AAAA']],
			],
		]]]]));
		self::assertCount(1, $this->toDevice);
		self::assertArrayHasKey('@mallory:hs', $this->toDevice[0][1]);

		$encrypted = $this->service->encryptRoomEvent($this->account, $this->client, '!room:hs', ['@alice:hs', '@bob:hs'], 'm.room.message', ['body' => 'Hello']);
		self::assertSame('Hello', MegolmEnvelope::decrypt($this->receivedRoomKey($bob, '@bob:hs', 'BOB'), $encrypted, '!room:hs')['content']['body'], 'Bob gets the room key with his own session');
	}

	public function testEncryptRoomEvent(): void {
		[$ourKeys] = $this->bootstrap();
		$bob = $this->deviceWithOneTimeKey('@bob:hs', 'BOB');

		$encrypted = $this->service->encryptRoomEvent($this->account, $this->client, '!room:hs', ['@alice:hs', '@bob:hs'], 'm.room.message', ['body' => 'Hello', 'm.relates_to' => ['m.in_reply_to' => ['event_id' => '$parent']]]);

		self::assertSame(['m.in_reply_to' => ['event_id' => '$parent']], $encrypted['m.relates_to'], 'Relations stay readable for the homeserver');
		self::assertSame($ourKeys->curve25519, $encrypted['sender_key']);
		$roomKey = $this->receivedRoomKey($bob, '@bob:hs', 'BOB');
		self::assertSame('Hello', MegolmEnvelope::decrypt($roomKey, $encrypted, '!room:hs')['content']['body']);
		self::assertSame('@alice:hs', $this->groupSession($encrypted['session_id'])->getSender(), 'Our own messages can be decrypted');
		self::assertSame(['@bob:hs|BOB'], json_decode($this->outboundSessions['!room:hs']->getSharedWith(), true));

		$second = $this->service->encryptRoomEvent($this->account, $this->client, '!room:hs', ['@alice:hs', '@bob:hs'], 'm.room.message', ['body' => 'Again']);
		self::assertCount(1, $this->toDevice, 'The room key is only shared once');
		self::assertSame($encrypted['session_id'], $second['session_id']);
		self::assertSame(['type' => 'm.room.message', 'content' => ['body' => 'Again'], 'index' => 1], MegolmEnvelope::decrypt($roomKey, $second, '!room:hs'));
	}

	public function testNewRoomKeyWhenMemberLeft(): void {
		$this->bootstrap();
		$this->deviceWithOneTimeKey('@bob:hs', 'BOB');
		$first = $this->service->encryptRoomEvent($this->account, $this->client, '!room:hs', ['@alice:hs', '@bob:hs'], 'm.room.message', ['body' => 'Hello']);

		$second = $this->service->encryptRoomEvent($this->account, $this->client, '!room:hs', ['@alice:hs'], 'm.room.message', ['body' => 'Bob left']);

		self::assertNotSame($first['session_id'], $second['session_id']);
		self::assertSame([], json_decode($this->outboundSessions['!room:hs']->getSharedWith(), true));
	}

	public function testRotationOfTheRoom(): void {
		$this->bootstrap();
		$encrypt = fn (?int $rotationPeriodMs, ?int $rotationPeriodMsgs): string => $this->service->encryptRoomEvent($this->account, $this->client, '!room:hs', ['@alice:hs'], 'm.room.message', ['body' => 'Hello'], $rotationPeriodMs, $rotationPeriodMsgs)['session_id'];

		$first = $encrypt(null, 2);
		self::assertSame($first, $encrypt(null, 2));
		self::assertNotSame($first, $encrypt(null, 2), 'New room key after two messages');

		$fourth = $encrypt(null, 1000);
		self::assertSame($fourth, $encrypt(null, 1000));
		$this->outboundSessions['!room:hs']->setPickle('encrypted:' . self::outboundAtIndex(CryptoService::ROTATION_MESSAGES));
		self::assertNotSame($fourth, $encrypt(null, 1000), 'Longer periods than the default are not used');

		$session = $encrypt(500, null);
		self::assertNotSame($session, $encrypt(500, null), 'New room key after the time ran out');
	}

	/**
	 * Pickle of an outbound session that sent $index messages
	 */
	private static function outboundAtIndex(int $index): string {
		$session = OutboundSession::create(0);
		for ($i = 0; $i < $index; $i++) {
			$session->encrypt('');
		}
		return $session->pickle();
	}

	public function testDeviceWithForgedOneTimeKeyDoesNotGetTheRoomKey(): void {
		$this->bootstrap();
		$this->device('@bob:hs', 'BOB');
		$mallory = OlmAccount::create();
		$mallory->generateOneTimeKeys(1);
		// Signed by another device than the one of Bob
		$this->oneTimeKeys['@bob:hs']['BOB'] = $mallory->keysForUpload('@bob:hs', 'BOB')['one_time_keys'];

		$this->service->encryptRoomEvent($this->account, $this->client, '!room:hs', ['@bob:hs'], 'm.room.message', ['body' => 'Hello']);

		self::assertCount(1, $this->toDevice);
		self::assertSame('m.room_key.withheld', $this->toDevice[0][0], 'Only told that there is no Olm session');
		self::assertSame([], json_decode($this->outboundSessions['!room:hs']->getSharedWith(), true));
	}

	public function testDeviceWithoutOneTimeKeyIsToldOnce(): void {
		[$ourKeys] = $this->bootstrap();
		$this->device('@bob:hs', 'BOB');

		$this->service->encryptRoomEvent($this->account, $this->client, '!room:hs', ['@bob:hs'], 'm.room.message', ['body' => 'Hello']);
		$this->service->encryptRoomEvent($this->account, $this->client, '!room:hs', ['@bob:hs'], 'm.room.message', ['body' => 'Again']);

		self::assertCount(1, $this->toDevice, 'The device is told only once');
		[$type, $messages] = $this->toDevice[0];
		self::assertSame('m.room_key.withheld', $type);
		self::assertSame([
			'algorithm' => MegolmEnvelope::ALGORITHM,
			'code' => 'm.no_olm',
			'reason' => 'Unable to establish a secure channel',
			'sender_key' => $ourKeys->curve25519,
		], $messages['@bob:hs']['BOB']);
	}

	public function testDeviceIsToldAgainAfterAnOlmSessionWorked(): void {
		$this->bootstrap();
		$bob = $this->device('@bob:hs', 'BOB');
		$this->service->encryptRoomEvent($this->account, $this->client, '!room:hs', ['@bob:hs'], 'm.room.message', ['body' => 'Hello']);

		$bob->generateOneTimeKeys(1);
		$this->oneTimeKeys['@bob:hs']['BOB'] = $bob->keysForUpload('@bob:hs', 'BOB')['one_time_keys'];
		$this->service->processSync($this->account, $this->client, self::batch(['to_device' => ['events' => [[
			'type' => 'm.room_key.withheld',
			'sender' => '@bob:hs',
			'content' => ['algorithm' => MegolmEnvelope::ALGORITHM, 'code' => 'm.no_olm', 'sender_key' => $bob->getIdentityKeyBase64()],
		]]]]));
		self::assertCount(2, $this->toDevice);
		self::assertSame('m.room.encrypted', $this->toDevice[1][0], 'm.no_olm of Bob starts a new Olm session with m.dummy');

		// Bob lost the session again
		$this->olmSessions = [];
		$this->oneTimeKeys = [];
		$this->service->encryptRoomEvent($this->account, $this->client, '!other:hs', ['@bob:hs'], 'm.room.message', ['body' => 'Hello']);
		self::assertSame('m.room_key.withheld', end($this->toDevice)[0], 'Told again after the session worked');
	}

	public function testOtherWithheldCodesStartNoSession(): void {
		$this->bootstrap();
		$bob = $this->deviceWithOneTimeKey('@bob:hs', 'BOB');

		$this->service->processSync($this->account, $this->client, self::batch(['to_device' => ['events' => [[
			'type' => 'm.room_key.withheld',
			'sender' => '@bob:hs',
			'content' => ['algorithm' => MegolmEnvelope::ALGORITHM, 'code' => 'm.unverified', 'room_id' => '!room:hs', 'session_id' => 'abc', 'sender_key' => $bob->getIdentityKeyBase64()],
		]]]]));

		self::assertSame([], $this->toDevice);
	}

	public function testWithheldCodeCountsForTheSenderOnly(): void {
		$this->bootstrap();

		$this->service->processSync($this->account, $this->client, self::batch(['to_device' => ['events' => [[
			'type' => 'm.room_key.withheld',
			'sender' => '@bob:hs',
			'content' => ['algorithm' => MegolmEnvelope::ALGORITHM, 'code' => 'm.unverified', 'room_id' => '!room:hs', 'session_id' => 'abc', 'sender_key' => 'bobkey'],
		]]]]));

		self::assertSame('m.unverified', $this->service->getWithheldCode('7', '!room:hs', 'abc', '@bob:hs'));
		self::assertNull($this->service->getWithheldCode('7', '!room:hs', 'abc', '@mallory:hs'), 'Anyone can send it');
		self::assertNull($this->service->getWithheldCode('7', '!other:hs', 'abc', '@bob:hs'));
		self::assertSame([['roomId' => '!room:hs', 'sessionId' => 'abc', 'sender' => '@bob:hs', 'code' => 'm.unverified']], $this->service->takeReceivedWithheld($this->account));
		self::assertSame([], $this->service->takeReceivedWithheld($this->account));
	}

	public function testUnavailableKeyIsNoWithheldCode(): void {
		$this->bootstrap();

		$this->service->processSync($this->account, $this->client, self::batch(['to_device' => ['events' => [[
			'type' => 'm.room_key.withheld',
			'sender' => '@alice:hs',
			'content' => ['algorithm' => MegolmEnvelope::ALGORITHM, 'code' => 'm.unavailable', 'room_id' => '!room:hs', 'session_id' => 'abc', 'sender_key' => 'phonekey'],
		]]]]));

		self::assertNull($this->service->getWithheldCode('7', '!room:hs', 'abc', '@alice:hs'), 'Only answers a key request of a device that has no key either');
		self::assertSame([], $this->service->takeReceivedWithheld($this->account));
	}

	public function testInitDevicePublishesKeys(): void {
		$this->accountMapper->method('getById')->with('7')->willReturn(Account::fromRow(['id' => '7']));

		$this->service->initDevice($this->account, $this->client);

		self::assertCount(1, $this->uploads);
		self::assertNotSame([], $this->uploads[0][1], 'One-time keys are published');
		self::assertNotNull($this->account->getOlmAccount());
	}

	public function testInitDeviceKeepsKeysCreatedBySync(): void {
		$this->accountMapper->method('getById')->willReturn(Account::fromRow(['id' => '7', 'olm_account' => 'encrypted:pickle']));

		$this->service->initDevice($this->account, $this->client);

		self::assertSame([], $this->uploads);
	}

	public function testFailedInitIsRepeatedBySync(): void {
		$this->accountMapper->method('getById')->willReturn(Account::fromRow(['id' => '7']));
		$this->failUpload = true;

		$this->service->initDevice($this->account, $this->client);
		$this->service->processSync($this->account, $this->client, self::batch());

		self::assertCount(2, $this->uploads);
		self::assertSame($this->uploads[0][1], $this->uploads[1][1], 'The same one-time keys are uploaded again');
	}

	public function testEncryptWithoutKeys(): void {
		$this->expectException(CryptoException::class);
		$this->service->encryptRoomEvent($this->account, $this->client, '!room:hs', [], 'm.room.message', ['body' => 'Hello']);
	}

	/**
	 * A verification with the device that finished
	 */
	/**
	 * @param list<string> $verifiedKeys Keys besides the device key whose MAC matched
	 */
	private static function finishedVerification(string $theirDeviceId, string $theirEd25519, array $verifiedKeys = []): SasVerification {
		$pickle = json_decode(SasVerification::request('txn', '@alice:hs', 'ALICE', 'key', 1000)->pickle(), true);
		return SasVerification::unpickle(json_encode(['state' => SasVerification::STATE_DONE, 'their' => $theirDeviceId, 'theirEd' => $theirEd25519, 'verifiedKeys' => $verifiedKeys] + $pickle));
	}

	/**
	 * Cross-signing keys of the user that sign our device, as the homeserver publishes them
	 *
	 * @param array<string, mixed> $deviceKeys
	 * @return string The public master key
	 */
	private function crossSign(array $deviceKeys, bool $selfSigningKeySignedByMaster = true): string {
		$master = Keys::ed25519KeyPair();
		$selfSigning = Keys::ed25519KeyPair();
		$masterPublic = Base64::encode($master['public']);
		$selfSigningPublic = Base64::encode($selfSigning['public']);
		$selfSigningKey = ['user_id' => '@alice:hs', 'usage' => ['self_signing'], 'keys' => ['ed25519:' . $selfSigningPublic => $selfSigningPublic]];
		$signer = $selfSigningKeySignedByMaster ? $master['secret'] : Keys::ed25519KeyPair()['secret'];
		$this->verificationKeys = [
			'device' => Keys::signJson($deviceKeys, '@alice:hs', 'ed25519:' . $selfSigningPublic, $selfSigning['secret']),
			'masterKey' => ['user_id' => '@alice:hs', 'usage' => ['master'], 'keys' => ['ed25519:' . $masterPublic => $masterPublic]],
			'selfSigningKey' => Keys::signJson($selfSigningKey, '@alice:hs', 'ed25519:' . $masterPublic, $signer),
		];
		return $masterPublic;
	}

	public function testCrossSignedDeviceIsVerifiedWithPinnedMasterKey(): void {
		$this->bootstrap();
		$masterKey = $this->crossSign($this->uploads[0][0]);
		self::assertFalse($this->service->isVerified($this->account, $this->client, true), 'The homeserver could have published the master key');

		$this->account->setMasterKey($masterKey);
		self::assertTrue($this->service->isVerified($this->account, $this->client, true));
	}

	public function testAccountWithoutCrossSigningKeysIsNotHeldBack(): void {
		$this->bootstrap();

		self::assertFalse($this->service->holdsBackEncryptedRooms($this->account, $this->client), 'The device can not be verified');
		self::assertFalse($this->service->isVerified($this->account, $this->client));
	}

	public function testUnverifiedDeviceHoldsBackEncryptedRooms(): void {
		$this->bootstrap();
		$this->crossSign($this->uploads[0][0]);

		self::assertTrue($this->service->holdsBackEncryptedRooms($this->account, $this->client), 'No master key was verified with SAS');
	}

	public function testVerifiedDeviceDoesNotHoldBackEncryptedRooms(): void {
		$this->bootstrap();
		$this->account->setMasterKey($this->crossSign($this->uploads[0][0]));

		self::assertFalse($this->service->holdsBackEncryptedRooms($this->account, $this->client));
	}

	public function testOtherMasterKeyIsNotTrusted(): void {
		$this->bootstrap();
		$this->crossSign($this->uploads[0][0]);
		$this->account->setMasterKey(Base64::encode(Keys::ed25519KeyPair()['public']));

		self::assertFalse($this->service->isVerified($this->account, $this->client, true));
	}

	public function testSelfSigningKeyNotSignedByMasterKeyIsNotTrusted(): void {
		$this->bootstrap();
		$this->account->setMasterKey($this->crossSign($this->uploads[0][0], false));

		self::assertFalse($this->service->isVerified($this->account, $this->client, true));
	}

	public function testCrossSignedEarlierKeyOfTheDeviceIsNotTrusted(): void {
		$this->bootstrap();
		$deviceKeys = $this->uploads[0][0];
		$earlierKey = Base64::encode(Keys::ed25519KeyPair()['public']);
		$deviceKeys['keys']['ed25519:' . $this->account->getDeviceId()] = $earlierKey;
		$this->account->setMasterKey($this->crossSign($deviceKeys));

		self::assertFalse($this->service->isVerified($this->account, $this->client, true));
	}

	public function testVerificationPinsTheMasterKey(): void {
		$this->bootstrap();
		$phone = $this->device('@alice:hs', 'PHONE');
		$masterKey = $this->crossSign($this->uploads[0][0]);
		$this->verificationService->method('handle')->willReturn(self::finishedVerification('PHONE', $phone->getSigningKeyBase64(), [$masterKey]));

		$this->service->processSync($this->account, $this->client, self::batch(['to_device' => ['events' => [['type' => 'm.key.verification.mac', 'sender' => '@alice:hs', 'content' => []]]]]));

		self::assertSame($masterKey, $this->account->getMasterKey());
		self::assertTrue($this->service->isVerified($this->account, $this->client));
		self::assertTrue($this->service->takeKeysToRequestAgain($this->account), 'Devices that refused the unverified device answer now');
		self::assertFalse($this->service->takeKeysToRequestAgain($this->account));
	}

	public function testNewDeviceOfTheUserRequestsRoomKeysAgain(): void {
		$this->bootstrap();
		self::invokePrivate($this->service, 'getDevices', [$this->account, $this->client, ['@alice:hs']]);
		$this->service->takeKeysToRequestAgain($this->account);

		$this->device('@bob:hs', 'BOB');
		self::invokePrivate($this->service, 'getDevices', [$this->account, $this->client, ['@bob:hs']]);
		self::assertFalse($this->service->takeKeysToRequestAgain($this->account), 'Devices of other users do not have our keys');

		$this->device('@alice:hs', 'PHONE');
		self::invokePrivate($this->service, 'getDevices', [$this->account, $this->client, ['@alice:hs'], true]);
		self::assertTrue($this->service->takeKeysToRequestAgain($this->account));
	}

	public function testMasterKeyNotVerifiedByTheOtherDeviceIsNotPinned(): void {
		$this->bootstrap();
		$phone = $this->device('@alice:hs', 'PHONE');
		$this->crossSign($this->uploads[0][0]);
		$this->verificationService->method('handle')->willReturn(self::finishedVerification('PHONE', $phone->getSigningKeyBase64(), [Base64::encode(Keys::ed25519KeyPair()['public'])]));

		$this->service->processSync($this->account, $this->client, self::batch(['to_device' => ['events' => [['type' => 'm.key.verification.mac', 'sender' => '@alice:hs', 'content' => []]]]]));

		self::assertNull($this->account->getMasterKey());
		self::assertTrue($this->devices['@alice:hs/PHONE']->getVerified(), 'The device itself was verified');
	}

	public function testVerifiedDeviceIsMarked(): void {
		$this->bootstrap();
		$phone = $this->device('@alice:hs', 'PHONE');
		$this->verificationService->method('handle')->willReturn(self::finishedVerification('PHONE', $phone->getSigningKeyBase64()));

		$this->service->processSync($this->account, $this->client, self::batch(['to_device' => ['events' => [['type' => 'm.key.verification.mac', 'sender' => '@alice:hs', 'content' => []]]]]));

		self::assertTrue($this->devices['@alice:hs/PHONE']->getVerified());
	}

	public function testDeviceWithOtherKeyIsNotMarkedVerified(): void {
		$this->bootstrap();
		$this->device('@alice:hs', 'PHONE');
		$this->verificationService->method('handle')->willReturn(self::finishedVerification('PHONE', OlmAccount::create()->getSigningKeyBase64()));

		$this->service->processSync($this->account, $this->client, self::batch(['to_device' => ['events' => [['type' => 'm.key.verification.mac', 'sender' => '@alice:hs', 'content' => []]]]]));

		self::assertFalse($this->devices['@alice:hs/PHONE']->getVerified());
	}

	/**
	 * A room key of Bob, as another device of the user forwards it
	 *
	 * @return array{0: OlmAccount, 1: OutboundSession, 2: array<string, mixed>} The account of Bob, his session and the content
	 */
	private function forwardedRoomKeyOfBob(): array {
		$bob = $this->device('@bob:hs', 'BOB');
		$outbound = OutboundSession::create(0);
		return [$bob, $outbound, [
			'algorithm' => MegolmEnvelope::ALGORITHM,
			'room_id' => '!room:hs',
			'sender_key' => $bob->getIdentityKeyBase64(),
			'sender_claimed_ed25519_key' => $bob->getSigningKeyBase64(),
			'session_id' => $outbound->getId(),
			'session_key' => InboundSession::fromSessionKey($outbound->sessionKey())->export(),
			'forwarding_curve25519_key_chain' => [],
		]];
	}

	public function testForwardedRoomKeyFromVerifiedDevice(): void {
		$ourDevice = $this->bootstrap();
		$phone = $this->device('@alice:hs', 'PHONE');
		[$bob, $outbound, $content] = $this->forwardedRoomKeyOfBob();
		$this->verificationService->method('handle')->willReturn(self::finishedVerification('PHONE', $phone->getSigningKeyBase64()));
		$this->service->processSync($this->account, $this->client, self::batch(['to_device' => ['events' => [['type' => 'm.key.verification.mac', 'sender' => '@alice:hs', 'content' => []]]]]));

		$roomKeys = $this->service->processSync($this->account, $this->client, self::batch(['to_device' => ['events' => [self::toDeviceEvent($phone, '@alice:hs', 'PHONE', $ourDevice, 'm.forwarded_room_key', $content)]]]));

		self::assertSame([['!room:hs', $outbound->getId()]], $roomKeys);
		self::assertSame('', $this->groupSession($outbound->getId())->getSender());
		self::assertNull($this->service->decryptRoomEvent($this->account, $this->client, '!room:hs', self::roomEvent($bob, $outbound, '@carol:hs', 'Not from Bob')), 'Carol has no device with the key of the session');
		self::assertSame('Hello', $this->service->decryptRoomEvent($this->account, $this->client, '!room:hs', self::roomEvent($bob, $outbound, '@bob:hs', 'Hello'))?->getBody());
		self::assertSame('@bob:hs', $this->groupSession($outbound->getId())->getSender());
	}

	public function testForwardedRoomKeyFromDeviceThatIsNotVerified(): void {
		$ourDevice = $this->bootstrap();
		$phone = $this->device('@alice:hs', 'PHONE');
		[, , $content] = $this->forwardedRoomKeyOfBob();

		$roomKeys = $this->service->processSync($this->account, $this->client, self::batch(['to_device' => ['events' => [self::toDeviceEvent($phone, '@alice:hs', 'PHONE', $ourDevice, 'm.forwarded_room_key', $content)]]]));

		self::assertSame([], $roomKeys);
		self::assertSame([], $this->groupSessions);
	}

	public function testForwardedRoomKeyFromCrossSignedDevice(): void {
		$ourDevice = $this->bootstrap();
		$phone = $this->device('@alice:hs', 'PHONE');
		[$bob, $outbound, $content] = $this->forwardedRoomKeyOfBob();
		$this->account->setMasterKey($this->crossSign($this->published['@alice:hs']['PHONE']));

		$roomKeys = $this->service->processSync($this->account, $this->client, self::batch(['to_device' => ['events' => [self::toDeviceEvent($phone, '@alice:hs', 'PHONE', $ourDevice, 'm.forwarded_room_key', $content)]]]));

		self::assertSame([['!room:hs', $outbound->getId()]], $roomKeys);
		self::assertFalse($this->devices['@alice:hs/PHONE']->getVerified(), 'Cross-signing is checked again for every key');
		self::assertSame('Hello', $this->service->decryptRoomEvent($this->account, $this->client, '!room:hs', self::roomEvent($bob, $outbound, '@bob:hs', 'Hello'))?->getBody());
	}

	public function testForwardedRoomKeyFromDeviceCrossSignedWithoutPinnedMasterKey(): void {
		$ourDevice = $this->bootstrap();
		$phone = $this->device('@alice:hs', 'PHONE');
		[, , $content] = $this->forwardedRoomKeyOfBob();
		// The homeserver could have published these cross-signing keys
		$this->crossSign($this->published['@alice:hs']['PHONE']);

		$roomKeys = $this->service->processSync($this->account, $this->client, self::batch(['to_device' => ['events' => [self::toDeviceEvent($phone, '@alice:hs', 'PHONE', $ourDevice, 'm.forwarded_room_key', $content)]]]));

		self::assertSame([], $roomKeys);
		self::assertSame([], $this->groupSessions);
	}

	public function testForwardedRoomKeyFromDeviceWhoseOtherKeyIsCrossSigned(): void {
		$ourDevice = $this->bootstrap();
		$phone = $this->device('@alice:hs', 'PHONE');
		[, , $content] = $this->forwardedRoomKeyOfBob();
		// A device with the same id but other keys is cross-signed
		$this->account->setMasterKey($this->crossSign(OlmAccount::create()->deviceKeys('@alice:hs', 'PHONE')));

		$roomKeys = $this->service->processSync($this->account, $this->client, self::batch(['to_device' => ['events' => [self::toDeviceEvent($phone, '@alice:hs', 'PHONE', $ourDevice, 'm.forwarded_room_key', $content)]]]));

		self::assertSame([], $roomKeys);
	}

	public function testForwardedRoomKeyFromOtherUser(): void {
		$ourDevice = $this->bootstrap();
		[$bob, , $content] = $this->forwardedRoomKeyOfBob();
		$this->devices['@bob:hs/BOB'] = $this->getDevicesOfBob()['BOB'];
		$this->devices['@bob:hs/BOB']->setVerified(true);

		$roomKeys = $this->service->processSync($this->account, $this->client, self::batch(['to_device' => ['events' => [self::toDeviceEvent($bob, '@bob:hs', 'BOB', $ourDevice, 'm.forwarded_room_key', $content)]]]));

		self::assertSame([], $roomKeys);
	}

	/**
	 * @return array<string, MatrixDevice>
	 */
	private function getDevicesOfBob(): array {
		$keys = $this->published['@bob:hs']['BOB'];
		$device = new MatrixDevice();
		$device->setMxid('@bob:hs');
		$device->setDeviceId('BOB');
		$device->setCurve25519($keys['keys']['curve25519:BOB']);
		$device->setEd25519($keys['keys']['ed25519:BOB']);
		return ['BOB' => $device];
	}

	public function testRequestRoomKeys(): void {
		$ourDevice = $this->bootstrap();
		$bob = $this->device('@bob:hs', 'BOB');
		$known = OutboundSession::create(0);
		$this->service->processSync($this->account, $this->client, self::batch(['to_device' => ['events' => [self::roomKeyEvent($bob, '@bob:hs', 'BOB', $ourDevice, $known)]]]));

		$this->service->requestRoomKeys($this->account, $this->client, '!room:hs', [
			new Event('$1', 'm.room.encrypted', '@bob:hs', ['session_id' => 'missing', 'sender_key' => 'bobkey']),
			new Event('$2', 'm.room.encrypted', '@bob:hs', ['session_id' => 'missing', 'sender_key' => 'bobkey']),
			new Event('$3', 'm.room.encrypted', '@bob:hs', ['session_id' => $known->getId(), 'sender_key' => $bob->getIdentityKeyBase64()]),
			new Event('$4', 'm.room.encrypted', '@bob:hs', ['session_id' => $known->getId()]),
		]);

		self::assertCount(1, $this->toDevice, 'One request per missing session');
		[$type, $messages] = $this->toDevice[0];
		self::assertSame('m.room_key_request', $type);
		self::assertSame([
			'action' => 'request',
			'body' => ['algorithm' => MegolmEnvelope::ALGORITHM, 'room_id' => '!room:hs', 'session_id' => 'missing', 'sender_key' => 'bobkey'],
			'request_id' => 'txn',
			'requesting_device_id' => 'ALICE',
		], $messages['@alice:hs']['*']);
	}

	public function testRoomKeyIsRequestedOnce(): void {
		$this->bootstrap();
		$event = new Event('$1', 'm.room.encrypted', '@bob:hs', ['session_id' => 'missing', 'sender_key' => 'bobkey']);

		$this->service->requestRoomKeys($this->account, $this->client, '!room:hs', [$event]);
		$this->service->requestRoomKeys($this->account, $this->client, '!room:hs', [$event]);
		self::assertCount(1, $this->toDevice, 'The request is pending');

		$this->service->requestRoomKeys($this->account, $this->client, '!other:hs', [$event]);
		self::assertCount(2, $this->toDevice, 'The session of another room is requested');
	}

	public function testRoomKeyIsRequestedAgain(): void {
		$this->bootstrap();
		$event = new Event('$1', 'm.room.encrypted', '@bob:hs', ['session_id' => 'missing', 'sender_key' => 'bobkey']);

		$this->service->requestRoomKeys($this->account, $this->client, '!room:hs', [$event]);
		$this->service->requestRoomKeys($this->account, $this->client, '!room:hs', [$event], true);

		self::assertCount(2, $this->toDevice, 'Devices that joined later get the request too');
	}

	public function testRoomKeyRequestIsCancelledWhenTheKeyArrives(): void {
		$ourDevice = $this->bootstrap();
		$bob = $this->device('@bob:hs', 'BOB');
		$outbound = OutboundSession::create(0);
		$keyEvent = self::roomKeyEvent($bob, '@bob:hs', 'BOB', $ourDevice, $outbound);
		$this->service->requestRoomKeys($this->account, $this->client, '!room:hs', [self::roomEvent($bob, $outbound, '@bob:hs', 'Hello')]);
		self::assertCount(1, $this->toDevice);

		$this->service->processSync($this->account, $this->client, self::batch(['to_device' => ['events' => [$keyEvent]]]));

		self::assertCount(2, $this->toDevice);
		[$type, $messages] = $this->toDevice[1];
		self::assertSame('m.room_key_request', $type);
		self::assertSame([
			'action' => 'request_cancellation',
			'request_id' => 'txn',
			'requesting_device_id' => 'ALICE',
		], $messages['@alice:hs']['*']);

		$this->service->requestRoomKeys($this->account, $this->client, '!room:hs', [self::roomEvent($bob, OutboundSession::create(0), '@bob:hs', 'Hello')]);
		self::assertCount(3, $this->toDevice, 'Another session is requested again');
	}

	public function testRoomKeyWithoutRequestSendsNoCancellation(): void {
		$ourDevice = $this->bootstrap();
		$bob = $this->device('@bob:hs', 'BOB');

		$this->service->processSync($this->account, $this->client, self::batch(['to_device' => ['events' => [self::roomKeyEvent($bob, '@bob:hs', 'BOB', $ourDevice, OutboundSession::create(0))]]]));

		self::assertSame([], $this->toDevice);
	}

	public function testRequestForEarlierStateIsNotCancelledByLaterKey(): void {
		$ourDevice = $this->bootstrap();
		$bob = $this->device('@bob:hs', 'BOB');
		$outbound = OutboundSession::create(0);
		$early = self::roomEvent($bob, $outbound, '@bob:hs', 'Before the device was added');
		$this->service->requestRoomKeys($this->account, $this->client, '!room:hs', [$early]);

		// Bob shares the session from the next message on
		$this->service->processSync($this->account, $this->client, self::batch(['to_device' => ['events' => [self::roomKeyEvent($bob, '@bob:hs', 'BOB', $ourDevice, $outbound)]]]));

		self::assertCount(1, $this->toDevice, 'The request stays, the key does not decrypt the message');
	}

	/**
	 * The secret storage with the backup key, as Matrix clients set it up
	 */
	private function setUpSecretStorage(): void {
		$this->accountData = [
			'm.secret_storage.default_key' => ['key' => 'KEY'],
			'm.secret_storage.key.KEY' => ['algorithm' => 'm.secret_storage.v1.aes-hmac-sha2', 'iv' => 'AQEBAQEBAQEBAQEBAQEBAQ', 'mac' => 'DQxMLgRRGfFSF1v8MOMW5FrveBi7tbHSXrY+0DXIbww'],
			Backup::SECRET_NAME => ['encrypted' => ['KEY' => ['iv' => 'AgICAgICAgICAgICAgICAg', 'ciphertext' => '1ZfN3I7AOgiA3CtATI0ZymC5eOHbZfhM0Px5k6YpM6+utzs1x5Fsj5f32w', 'mac' => 'IpsrK8i8oMxE7r5gCcKf9gRFad05TUbYb0M3JaRMKtI']]],
		];
	}

	/**
	 * Back up the room key of a session of Bob, encrypted to the backup key like Matrix clients do
	 */
	private function backUp(OlmAccount $bob, OutboundSession $outbound, ?string $sessionKey = null): void {
		$this->backUpClaiming($bob->getIdentityKeyBase64(), $bob->getSigningKeyBase64(), $outbound, $sessionKey);
	}

	/**
	 * Back up a room key that claims to come from the device with the keys
	 */
	private function backUpClaiming(string $curve25519, string $ed25519, OutboundSession $outbound, ?string $sessionKey = null): void {
		$ephemeral = Keys::curve25519KeyPair();
		$derived = Kdf::hkdf(Keys::ecdh($ephemeral['secret'], Base64::decode(self::BACKUP_PUBLIC_KEY)), 80, '');
		$session = json_encode([
			'algorithm' => MegolmEnvelope::ALGORITHM,
			'sender_key' => $curve25519,
			'session_key' => $sessionKey ?? InboundSession::fromSessionKey($outbound->sessionKey())->export(),
			'sender_claimed_keys' => ['ed25519' => $ed25519],
			'forwarding_curve25519_key_chain' => [],
		]);
		$this->backupSessions['!room:hs'][$outbound->getId()] = ['session_data' => [
			'ephemeral' => Base64::encode($ephemeral['public']),
			'ciphertext' => Base64::encode(Kdf::aesCbcEncrypt(substr($derived, 0, 32), substr($derived, 64, 16), $session)),
			'mac' => Base64::encode(substr(Kdf::hmac(substr($derived, 32, 32), ''), 0, 8)),
		]];
	}

	public function testRestoreBackup(): void {
		$this->bootstrap();
		$this->setUpSecretStorage();
		$bob = $this->device('@bob:hs', 'BOB');
		$outbound = OutboundSession::create(0);
		$this->backUp($bob, $outbound);
		$this->backupSessions['!room:hs']['broken'] = ['session_data' => ['ephemeral' => 'x']];

		$roomKeys = $this->service->restoreBackup($this->account, $this->client, self::RECOVERY_KEY);

		self::assertSame([['!room:hs', $outbound->getId()]], $roomKeys);
		self::assertSame('', $this->groupSession($outbound->getId())->getSender(), 'The sender is only known once a message is decrypted');
		self::assertSame('Hello', $this->service->decryptRoomEvent($this->account, $this->client, '!room:hs', self::roomEvent($bob, $outbound, '@bob:hs', 'Hello'))?->getBody());
		self::assertSame(['key' => Base64::encode(str_repeat("\x07", 32)), 'version' => '1'], json_decode(substr((string)$this->account->getBackupKey(), strlen('encrypted:')), true));
	}

	public function testRoomKeyIsOnlyReplacedByAnEarlierStateOfTheSession(): void {
		$ourDevice = $this->bootstrap();
		$this->setUpSecretStorage();
		$bob = $this->device('@bob:hs', 'BOB');
		$outbound = OutboundSession::create(0);
		$atStart = InboundSession::fromSessionKey($outbound->sessionKey())->export();
		$outbound->encrypt('');
		$outbound->encrypt('');
		$this->service->processSync($this->account, $this->client, self::batch(['to_device' => ['events' => [self::roomKeyEvent($bob, '@bob:hs', 'BOB', $ourDevice, $outbound)]]]));
		$stored = $this->groupSession($outbound->getId());
		self::assertSame(2, $stored->getFirstKnownIndex());

		// Same session id, but a ratchet that does not lead to the stored one
		$this->backUp($bob, $outbound, Base64::encode("\x01" . pack('N', 0) . random_bytes(128) . Base64::decode($outbound->getId())));
		self::assertSame([], $this->service->restoreBackup($this->account, $this->client, self::RECOVERY_KEY));
		self::assertSame(2, $stored->getFirstKnownIndex());
		self::assertSame('Hello', $this->service->decryptRoomEvent($this->account, $this->client, '!room:hs', self::roomEvent($bob, $outbound, '@bob:hs', 'Hello'))?->getBody());

		$this->backUp($bob, $outbound, $atStart);
		self::assertSame([['!room:hs', $outbound->getId()]], $this->service->restoreBackup($this->account, $this->client, self::RECOVERY_KEY));
		self::assertSame(0, $stored->getFirstKnownIndex());
		self::assertSame('Again', $this->service->decryptRoomEvent($this->account, $this->client, '!room:hs', self::roomEvent($bob, $outbound, '@bob:hs', 'Again'))?->getBody());
	}

	public function testRestoreBackupWithWrongRecoveryKey(): void {
		$this->bootstrap();
		$this->setUpSecretStorage();
		// A valid recovery key of another key
		$this->accountData['m.secret_storage.key.KEY']['mac'] = 'AAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAA';

		$this->expectExceptionObject(new \InvalidArgumentException('recovery-key'));
		$this->service->restoreBackup($this->account, $this->client, self::RECOVERY_KEY);
	}

	public function testBackupOfAnotherKeyIsNotRestored(): void {
		$this->bootstrap();
		$this->setUpSecretStorage();
		$this->backupPublicKey = Base64::encode(Keys::curve25519KeyPair()['public']);

		$this->expectExceptionObject(new \InvalidArgumentException('backup'));
		$this->service->restoreBackup($this->account, $this->client, self::RECOVERY_KEY);
	}

	public function testRestoreWithoutSecretStorage(): void {
		$this->bootstrap();

		$this->expectExceptionObject(new \InvalidArgumentException('backup'));
		$this->service->restoreBackup($this->account, $this->client, self::RECOVERY_KEY);
	}

	public function testMissingRoomKeyIsTakenFromBackup(): void {
		$this->bootstrap();
		$this->setUpSecretStorage();
		$this->service->restoreBackup($this->account, $this->client, self::RECOVERY_KEY);
		$bob = $this->device('@bob:hs', 'BOB');
		$outbound = OutboundSession::create(0);
		$this->backUp($bob, $outbound);

		$roomKeys = $this->service->requestRoomKeys($this->account, $this->client, '!room:hs', [
			self::roomEvent($bob, $outbound, '@bob:hs', 'Hello'),
			new Event('$2', 'm.room.encrypted', '@bob:hs', ['session_id' => 'not backed up']),
		]);

		self::assertSame([['!room:hs', $outbound->getId()]], $roomKeys);
		self::assertCount(1, $this->toDevice, 'Only the key that is not in the backup is requested');
		self::assertSame('not backed up', $this->toDevice[0][1]['@alice:hs']['*']['body']['session_id']);
	}

	public function testRoomKeySentByTheDeviceIsAuthenticated(): void {
		$ourDevice = $this->bootstrap();
		$bob = $this->device('@bob:hs', 'BOB');
		$outbound = OutboundSession::create(0);
		$this->service->processSync($this->account, $this->client, self::batch(['to_device' => ['events' => [self::roomKeyEvent($bob, '@bob:hs', 'BOB', $ourDevice, $outbound)]]]));

		self::assertTrue($this->groupSession($outbound->getId())->getAuthenticated());
		$decrypted = $this->service->decryptRoomEvent($this->account, $this->client, '!room:hs', self::roomEvent($bob, $outbound, '@bob:hs', 'Hello'));
		self::assertTrue($decrypted?->authenticated);
		self::assertSame($bob->getIdentityKeyBase64(), $decrypted->megolmSenderKey);
		self::assertSame([$bob->getIdentityKeyBase64() => '@bob:hs'], $this->service->getAuthenticatedSenders($this->account, '!room:hs', $outbound->getId()));
	}

	public function testBackedUpRoomKeyIsNotAuthenticated(): void {
		$this->bootstrap();
		$this->setUpSecretStorage();
		// Anyone who can write to the backup can claim the keys of Bob for a session they made up
		$bob = $this->device('@bob:hs', 'BOB');
		$forged = OutboundSession::create(0);
		$this->backUp($bob, $forged);
		$this->service->restoreBackup($this->account, $this->client, self::RECOVERY_KEY);

		$decrypted = $this->service->decryptRoomEvent($this->account, $this->client, '!room:hs', self::roomEvent($bob, $forged, '@bob:hs', 'Not really from Bob'));

		self::assertSame('Not really from Bob', $decrypted?->getBody());
		self::assertFalse($decrypted->authenticated);
		self::assertSame([], $this->service->getAuthenticatedSenders($this->account, '!room:hs', $forged->getId()));
	}

	public function testForwardedRoomKeyIsNotAuthenticated(): void {
		$ourDevice = $this->bootstrap();
		$phone = $this->device('@alice:hs', 'PHONE');
		[$bob, $outbound, $content] = $this->forwardedRoomKeyOfBob();
		$this->verificationService->method('handle')->willReturn(self::finishedVerification('PHONE', $phone->getSigningKeyBase64()));
		$this->service->processSync($this->account, $this->client, self::batch(['to_device' => ['events' => [['type' => 'm.key.verification.mac', 'sender' => '@alice:hs', 'content' => []]]]]));
		$this->service->processSync($this->account, $this->client, self::batch(['to_device' => ['events' => [self::toDeviceEvent($phone, '@alice:hs', 'PHONE', $ourDevice, 'm.forwarded_room_key', $content)]]]));

		self::assertFalse($this->service->decryptRoomEvent($this->account, $this->client, '!room:hs', self::roomEvent($bob, $outbound, '@bob:hs', 'Hello'))?->authenticated);
	}

	public function testBackedUpRoomKeyClaimingAnotherSigningKeyIsNotBound(): void {
		$this->bootstrap();
		$this->setUpSecretStorage();
		$bob = $this->device('@bob:hs', 'BOB');
		$outbound = OutboundSession::create(0);
		// Same identity key as Bob, but the signing key of another device
		$this->backUpClaiming($bob->getIdentityKeyBase64(), OlmAccount::create()->getSigningKeyBase64(), $outbound);
		$this->service->restoreBackup($this->account, $this->client, self::RECOVERY_KEY);

		self::assertNull($this->service->decryptRoomEvent($this->account, $this->client, '!room:hs', self::roomEvent($bob, $outbound, '@bob:hs', 'Hello')));
		self::assertSame('', $this->groupSession($outbound->getId())->getSender());
	}

	public function testCopyBoundToAnotherUserDoesNotHideTheRealOne(): void {
		$ourDevice = $this->bootstrap();
		$this->setUpSecretStorage();
		$bob = $this->device('@bob:hs', 'BOB');
		$phone = $this->device('@alice:hs', 'PHONE');
		// Mallory publishes the identity key of Bob with her own signing key and plants a copy claiming it
		$mallory = OlmAccount::create();
		$this->published['@mallory:hs']['MALLORY'] = $mallory->signJson([
			'user_id' => '@mallory:hs',
			'device_id' => 'MALLORY',
			'algorithms' => ['m.olm.v1.curve25519-aes-sha2', 'm.megolm.v1.aes-sha2'],
			'keys' => [
				'curve25519:MALLORY' => $bob->getIdentityKeyBase64(),
				'ed25519:MALLORY' => $mallory->getSigningKeyBase64(),
			],
		], '@mallory:hs', 'MALLORY');
		$outbound = OutboundSession::create(0);
		$sessionKey = InboundSession::fromSessionKey($outbound->sessionKey())->export();
		$this->backUpClaiming($bob->getIdentityKeyBase64(), $mallory->getSigningKeyBase64(), $outbound);
		$this->service->restoreBackup($this->account, $this->client, self::RECOVERY_KEY);
		self::assertSame('Reposted', $this->service->decryptRoomEvent($this->account, $this->client, '!room:hs', self::roomEvent($bob, $outbound, '@mallory:hs', 'Reposted'))?->getBody());

		$event = self::roomEvent($bob, $outbound, '@bob:hs', 'Hello');
		self::assertNull($this->service->decryptRoomEvent($this->account, $this->client, '!room:hs', $event));
		$this->service->requestRoomKeys($this->account, $this->client, '!room:hs', [$event]);
		self::assertCount(1, $this->toDevice, 'The copy of Mallory does not count for Bob');
		self::assertSame('m.room_key_request', $this->toDevice[0][0]);

		// The phone of the user answers with the copy that claims the signing key of Bob
		$this->verificationService->method('handle')->willReturn(self::finishedVerification('PHONE', $phone->getSigningKeyBase64()));
		$this->service->processSync($this->account, $this->client, self::batch(['to_device' => ['events' => [['type' => 'm.key.verification.mac', 'sender' => '@alice:hs', 'content' => []]]]]));
		$this->service->processSync($this->account, $this->client, self::batch(['to_device' => ['events' => [self::toDeviceEvent($phone, '@alice:hs', 'PHONE', $ourDevice, 'm.forwarded_room_key', [
			'algorithm' => MegolmEnvelope::ALGORITHM,
			'room_id' => '!room:hs',
			'sender_key' => $bob->getIdentityKeyBase64(),
			'sender_claimed_ed25519_key' => $bob->getSigningKeyBase64(),
			'session_id' => $outbound->getId(),
			'session_key' => $sessionKey,
			'forwarding_curve25519_key_chain' => [],
		])]]]));

		self::assertCount(2, $this->groupSessions, 'The copies claiming different signing keys are kept apart');
		self::assertSame('Hello', $this->service->decryptRoomEvent($this->account, $this->client, '!room:hs', $event)?->getBody());
	}

	public function testUndecryptableEventDoesNotBindBackedUpRoomKey(): void {
		$this->bootstrap();
		$this->setUpSecretStorage();
		$bob = $this->device('@bob:hs', 'BOB');
		$outbound = OutboundSession::create(0);
		$this->backUp($bob, $outbound);
		$this->service->restoreBackup($this->account, $this->client, self::RECOVERY_KEY);

		$garbage = new Event('$garbage', 'm.room.encrypted', '@bob:hs', [
			'algorithm' => MegolmEnvelope::ALGORITHM,
			'sender_key' => $bob->getIdentityKeyBase64(),
			'session_id' => $outbound->getId(),
			'ciphertext' => 'AAAA',
		]);
		self::assertNull($this->service->decryptRoomEvent($this->account, $this->client, '!room:hs', $garbage));
		self::assertSame('', $this->groupSession($outbound->getId())->getSender(), 'Only bound once a message was decrypted');
	}

	public function testRoomKeyOfAnotherDeviceIsRequestedAgain(): void {
		$ourDevice = $this->bootstrap();
		$mallory = $this->device('@mallory:hs', 'MALLORY');
		$outbound = OutboundSession::create(0);
		$this->service->processSync($this->account, $this->client, self::batch(['to_device' => ['events' => [self::roomKeyEvent($mallory, '@mallory:hs', 'MALLORY', $ourDevice, $outbound)]]]));

		$this->service->requestRoomKeys($this->account, $this->client, '!room:hs', [
			new Event('$1', 'm.room.encrypted', '@bob:hs', ['session_id' => $outbound->getId(), 'sender_key' => 'bobkey']),
		]);

		self::assertCount(1, $this->toDevice, 'Only Mallory has a copy of the session');
		self::assertSame('bobkey', $this->toDevice[0][1]['@alice:hs']['*']['body']['sender_key']);
	}

	public function testRoomKeyOfAnotherUserIsRequestedAgainWithoutSenderKey(): void {
		$ourDevice = $this->bootstrap();
		$mallory = $this->device('@mallory:hs', 'MALLORY');
		$outbound = OutboundSession::create(0);
		$this->service->processSync($this->account, $this->client, self::batch(['to_device' => ['events' => [self::roomKeyEvent($mallory, '@mallory:hs', 'MALLORY', $ourDevice, $outbound)]]]));

		$this->service->requestRoomKeys($this->account, $this->client, '!room:hs', [
			new Event('$1', 'm.room.encrypted', '@mallory:hs', ['session_id' => $outbound->getId()]),
			new Event('$2', 'm.room.encrypted', '@bob:hs', ['session_id' => $outbound->getId()]),
		]);

		self::assertCount(1, $this->toDevice, 'Only the copy of Mallory is known, it does not count for Bob');
		self::assertArrayNotHasKey('sender_key', $this->toDevice[0][1]['@alice:hs']['*']['body']);
	}

	public function testRoomKeyStartingAfterTheMessageIsRequestedAgain(): void {
		$ourDevice = $this->bootstrap();
		$bob = $this->device('@bob:hs', 'BOB');
		$outbound = OutboundSession::create(0);
		$early = self::roomEvent($bob, $outbound, '@bob:hs', 'Before the device was added');
		// Bob shares the session from the next message on
		$this->service->processSync($this->account, $this->client, self::batch(['to_device' => ['events' => [self::roomKeyEvent($bob, '@bob:hs', 'BOB', $ourDevice, $outbound)]]]));
		$late = self::roomEvent($bob, $outbound, '@bob:hs', 'After the device was added');

		$this->service->requestRoomKeys($this->account, $this->client, '!room:hs', [$late]);
		self::assertCount(0, $this->toDevice, 'The session decrypts the message');

		$this->service->requestRoomKeys($this->account, $this->client, '!room:hs', [$early]);
		self::assertCount(1, $this->toDevice, 'An earlier state of the session is requested');
		self::assertSame($outbound->getId(), $this->toDevice[0][1]['@alice:hs']['*']['body']['session_id']);
	}

	public function testRoomKeyOfAnotherDeviceDoesNotHideTheRealOne(): void {
		$ourDevice = $this->bootstrap();
		$bob = $this->device('@bob:hs', 'BOB');
		$mallory = $this->device('@mallory:hs', 'MALLORY');
		$outbound = OutboundSession::create(0);

		// Mallory got the session of Bob and sends it first, as her own
		$this->service->processSync($this->account, $this->client, self::batch(['to_device' => ['events' => [self::roomKeyEvent($mallory, '@mallory:hs', 'MALLORY', $ourDevice, $outbound)]]]));
		[$deviceKeys, $oneTimeKeys] = $this->uploads[0];
		$secondOneTimeKey = (string)array_values($oneTimeKeys)[1]['key'];
		$roomKeys = $this->service->processSync($this->account, $this->client, self::batch(['to_device' => ['events' => [self::roomKeyEvent($bob, '@bob:hs', 'BOB', [DeviceKeys::fromArray('@alice:hs', 'ALICE', $deviceKeys), $secondOneTimeKey], $outbound)]]]));

		self::assertSame([['!room:hs', $outbound->getId()]], $roomKeys);
		self::assertSame('Hello', $this->service->decryptRoomEvent($this->account, $this->client, '!room:hs', self::roomEvent($bob, $outbound, '@bob:hs', 'Hello'))?->getBody());
		self::assertNull($this->service->decryptRoomEvent($this->account, $this->client, '!room:hs', self::roomEvent($bob, $outbound, '@mallory:hs', 'Reposted by Mallory')), 'The ciphertext names the device of Bob');
	}

	public function testRoomKeyOfTheDeviceAuthenticatesTheBackedUpCopy(): void {
		$ourDevice = $this->bootstrap();
		$this->setUpSecretStorage();
		$bob = $this->device('@bob:hs', 'BOB');
		$outbound = OutboundSession::create(0);
		$this->backUp($bob, $outbound);
		$this->service->restoreBackup($this->account, $this->client, self::RECOVERY_KEY);
		$outbound->encrypt('');
		$outbound->encrypt('');

		$roomKeys = $this->service->processSync($this->account, $this->client, self::batch(['to_device' => ['events' => [self::roomKeyEvent($bob, '@bob:hs', 'BOB', $ourDevice, $outbound)]]]));

		self::assertSame([['!room:hs', $outbound->getId()]], $roomKeys);
		self::assertCount(1, $this->groupSessions);
		$stored = $this->groupSession($outbound->getId());
		self::assertTrue($stored->getAuthenticated());
		self::assertSame('@bob:hs', $stored->getSender());
		self::assertSame(0, $stored->getFirstKnownIndex(), 'The earlier state of the copy is kept');
		self::assertSame([$bob->getIdentityKeyBase64() => '@bob:hs'], $this->service->getAuthenticatedSenders($this->account, '!room:hs', $outbound->getId()));
	}

	public function testRoomKeyOfTheDeviceReplacesAForgedCopy(): void {
		$ourDevice = $this->bootstrap();
		$this->setUpSecretStorage();
		$bob = $this->device('@bob:hs', 'BOB');
		$outbound = OutboundSession::create(0);
		// Same session id, but a ratchet that does not lead to the real one
		$this->backUp($bob, $outbound, Base64::encode("\x01" . pack('N', 0) . random_bytes(128) . Base64::decode($outbound->getId())));
		$this->service->restoreBackup($this->account, $this->client, self::RECOVERY_KEY);

		$this->service->processSync($this->account, $this->client, self::batch(['to_device' => ['events' => [self::roomKeyEvent($bob, '@bob:hs', 'BOB', $ourDevice, $outbound)]]]));

		$decrypted = $this->service->decryptRoomEvent($this->account, $this->client, '!room:hs', self::roomEvent($bob, $outbound, '@bob:hs', 'Hello'));
		self::assertSame('Hello', $decrypted?->getBody());
		self::assertTrue($decrypted->authenticated);
	}

	public function testDeviceWithTheIdentityKeyOfAnotherUserDoesNotBlockTheRealOne(): void {
		$ourDevice = $this->bootstrap();
		$bob = $this->device('@bob:hs', 'BOB');
		$mallory = OlmAccount::create();
		$this->published['@mallory:hs']['MALLORY'] = $mallory->signJson([
			'user_id' => '@mallory:hs',
			'device_id' => 'MALLORY',
			'algorithms' => ['m.olm.v1.curve25519-aes-sha2', 'm.megolm.v1.aes-sha2'],
			'keys' => [
				'curve25519:MALLORY' => $bob->getIdentityKeyBase64(),
				'ed25519:MALLORY' => $mallory->getSigningKeyBase64(),
			],
		], '@mallory:hs', 'MALLORY');

		// The device of Mallory is known before the one of Bob
		$this->service->encryptRoomEvent($this->account, $this->client, '!room:hs', ['@mallory:hs'], 'm.room.message', ['msgtype' => 'm.text', 'body' => 'Hello']);
		self::assertArrayHasKey('@mallory:hs/MALLORY', $this->devices);

		$outbound = OutboundSession::create(0);
		$this->service->processSync($this->account, $this->client, self::batch(['to_device' => ['events' => [self::roomKeyEvent($bob, '@bob:hs', 'BOB', $ourDevice, $outbound)]]]));

		$decrypted = $this->service->decryptRoomEvent($this->account, $this->client, '!room:hs', self::roomEvent($bob, $outbound, '@bob:hs', 'Hello'));
		self::assertSame('Hello', $decrypted?->getBody());
		self::assertTrue($decrypted->authenticated);
		self::assertNull($this->service->decryptRoomEvent($this->account, $this->client, '!room:hs', self::roomEvent($bob, $outbound, '@mallory:hs', 'Reposted by Mallory')), 'The device of Mallory cannot claim the session');
	}
}
