<?php

declare(strict_types=1);
/**
 * SPDX-FileCopyrightText: 2026 Nextcloud GmbH and Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\Talk\Matrix\Service;

use OCA\Talk\CachePrefix;
use OCA\Talk\Matrix\Client\Client;
use OCA\Talk\Matrix\Client\Crypto\Backup;
use OCA\Talk\Matrix\Client\Crypto\Base64;
use OCA\Talk\Matrix\Client\Crypto\CryptoException;
use OCA\Talk\Matrix\Client\Crypto\DeviceKeys;
use OCA\Talk\Matrix\Client\Crypto\Keys;
use OCA\Talk\Matrix\Client\Crypto\Megolm\InboundSession;
use OCA\Talk\Matrix\Client\Crypto\Megolm\MegolmMessage;
use OCA\Talk\Matrix\Client\Crypto\Megolm\OutboundSession;
use OCA\Talk\Matrix\Client\Crypto\MegolmEnvelope;
use OCA\Talk\Matrix\Client\Crypto\Olm\Account as OlmAccount;
use OCA\Talk\Matrix\Client\Crypto\Olm\Message;
use OCA\Talk\Matrix\Client\Crypto\Olm\Session;
use OCA\Talk\Matrix\Client\Crypto\OlmEnvelope;
use OCA\Talk\Matrix\Client\Crypto\ReplayedMessageException;
use OCA\Talk\Matrix\Client\Crypto\Verification\SasVerification;
use OCA\Talk\Matrix\Client\Exception\MatrixException;
use OCA\Talk\Matrix\Client\Exception\UnknownTokenException;
use OCA\Talk\Matrix\Client\Model\Event;
use OCA\Talk\Matrix\Client\Model\SyncBatch;
use OCA\Talk\Matrix\Client\Util\Canonical;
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
use OCP\AppFramework\Utility\ITimeFactory;
use OCP\ICache;
use OCP\ICacheFactory;
use OCP\Security\ICrypto;
use OCP\Security\ISecureRandom;
use Psr\Log\LoggerInterface;
use SensitiveParameter;

/**
 * Decrypts end-to-end encrypted Matrix rooms: the server is a device of
 * each linked account, publishes its keys and receives the room keys of the
 * other devices. Keys and sessions are stored encrypted with the instance
 * secret. Sessions are changed by the sync and when sending, so both run
 * under a lock of the account.
 */
class CryptoService {
	/** One-time keys kept on the homeserver, topped up when half of them were used */
	public const ONE_TIME_KEYS = 50;
	/** Messages and seconds after which a new room key is used, the defaults of the specification */
	public const ROTATION_MESSAGES = 100;
	public const ROTATION_SECONDS = 7 * 24 * 3600;
	/** Seconds the result of a verification check is reused */
	public const VERIFIED_CHECK_TTL = 300;
	/** Room keys requested at most per room and sync */
	public const KEY_REQUESTS = 10;
	/** Seconds before a new Olm session is started again with a device whose messages can not be decrypted */
	public const UNWEDGE_INTERVAL = 3600;
	/** Seconds a one-time key of a rejected message is kept for the next message of the device */
	public const ONE_TIME_KEY_HOLD = 3600;
	/** Seconds a room key request is pending, no other request is sent for the session meanwhile */
	public const KEY_REQUEST_TTL = 24 * 3600;
	/** Seconds a device is remembered as told that no Olm session could be started, it is not told again meanwhile */
	public const NO_OLM_TTL = 30 * 24 * 3600;
	/** Seconds the reason why the sender withheld a room key is kept for the placeholder of its messages */
	public const WITHHELD_TTL = 30 * 24 * 3600;
	/**
	 * Reasons for withheld room keys that are shown, m.unavailable only answers a
	 * key request of a device that does not have the key either
	 */
	public const WITHHELD_CODES = ['m.unauthorised', 'm.unverified', 'm.blacklisted'];

	/** The device of the server is cross-signed by the verified master key of the user */
	public const VERIFICATION_VERIFIED = 'verified';
	/** The user has cross-signing keys, but the device of the server is not signed by them */
	public const VERIFICATION_UNVERIFIED = 'unverified';
	/** The user has no cross-signing keys, so the device can not be verified */
	public const VERIFICATION_NO_CROSS_SIGNING = 'no-cross-signing';

	private readonly ICache $verifiedCache;
	private readonly ICache $unwedgeCache;
	private readonly ICache $keyRequestCache;
	private readonly ICache $noOlmCache;
	private readonly ICache $keyRerequestCache;
	private readonly ICache $withheldCache;
	/** @var array<string, list<array{roomId: string, sessionId: string, sender: string, code: string}>> Withheld room keys of the current sync, indexed by account id */
	private array $receivedWithheld = [];

	public function __construct(
		private readonly AccountMapper $accountMapper,
		private readonly MatrixDeviceMapper $deviceMapper,
		private readonly OlmSessionMapper $olmSessionMapper,
		private readonly InboundGroupSessionMapper $inboundGroupSessionMapper,
		private readonly OutboundGroupSessionMapper $outboundGroupSessionMapper,
		private readonly VerificationService $verificationService,
		private readonly ExclusiveLock $lock,
		private readonly ISecureRandom $secureRandom,
		private readonly ICrypto $crypto,
		private readonly ITimeFactory $timeFactory,
		private readonly LoggerInterface $logger,
		ICacheFactory $cacheFactory,
	) {
		$this->verifiedCache = $cacheFactory->createDistributed(CachePrefix::MATRIX_VERIFIED);
		$this->unwedgeCache = $cacheFactory->createDistributed(CachePrefix::MATRIX_UNWEDGE);
		$this->keyRequestCache = $cacheFactory->createDistributed(CachePrefix::MATRIX_KEY_REQUEST);
		$this->noOlmCache = $cacheFactory->createDistributed(CachePrefix::MATRIX_NO_OLM);
		$this->keyRerequestCache = $cacheFactory->createDistributed(CachePrefix::MATRIX_KEY_REREQUEST);
		$this->withheldCache = $cacheFactory->createDistributed(CachePrefix::MATRIX_WITHHELD);
	}

	/**
	 * Curve25519 and Ed25519 need the sodium extension
	 */
	public function isAvailable(): bool {
		return function_exists('sodium_crypto_sign_verify_detached');
	}

	/**
	 * Handle the encryption part of a sync batch, before its rooms are
	 * applied: changed devices, room keys and the keys of the device
	 *
	 * @return list<array{0: string, 1: string}> Matrix room id and session id of new room keys
	 * @throws UnknownTokenException
	 */
	public function processSync(Account $account, Client $client, SyncBatch $batch): array {
		if (!$this->isAvailable()) {
			return [];
		}
		return $this->lock->run('crypto/' . $account->getId(), fn (): array => $this->processSyncLocked($account, $client, $batch));
	}

	/**
	 * Create the keys of a new device and publish them right away, so other
	 * users share the keys of their messages with it before the first sync.
	 * A failed upload is repeated by the next sync, linking does not fail.
	 */
	public function initDevice(Account $account, Client $client): void {
		if (!$this->isAvailable()) {
			return;
		}
		try {
			$this->lock->run('crypto/' . $account->getId(), function () use ($account, $client): void {
				// A sync may have created the keys in the meantime
				if ($this->accountMapper->getById((string)$account->getId())->getOlmAccount() !== null) {
					return;
				}
				$olm = OlmAccount::create();
				$this->publishKeys($account, $client, $olm, new SyncBatch(''), true);
				$this->saveOlmAccount($account, $olm);
			});
		} catch (\Throwable $e) {
			$this->logger->warning('Keys of the new device could not be published for ' . $account->getMxid() . ', the next sync tries again', ['exception' => $e]);
		}
	}

	/**
	 * @return list<array{0: string, 1: string}>
	 * @throws UnknownTokenException
	 */
	protected function processSyncLocked(Account $account, Client $client, SyncBatch $batch): array {
		$isNew = $account->getOlmAccount() === null;
		$olm = $isNew ? OlmAccount::create() : OlmAccount::unpickle($this->crypto->decrypt((string)$account->getOlmAccount()));

		foreach ($batch->changedDevices as $mxid) {
			$this->deviceMapper->markOutdated((string)$account->getId(), $mxid);
		}

		try {
			$this->verificationService->sendTimeout($account, $client);
		} catch (MatrixException $e) {
			$this->logger->info('The timeout of the verification could not be sent for ' . $account->getMxid(), ['exception' => $e]);
		}

		$roomKeys = [];
		foreach ($batch->toDevice as $event) {
			if (self::isVerification($event->type)) {
				$this->handleVerification($account, $client, $event->sender, $event->type, $event->content, $event->canonicalContent);
				continue;
			}
			if ($event->type === 'm.room_key.withheld') {
				$this->receiveWithheld($account, $client, $olm, $event);
				continue;
			}
			if ($event->type !== 'm.room.encrypted') {
				continue;
			}
			try {
				$roomKey = $this->receiveToDevice($account, $client, $olm, $event);
			} catch (CryptoException $e) {
				$this->logger->info('Encrypted to-device event from ' . $event->sender . ' was ignored: ' . $e->getMessage());
				continue;
			}
			if ($roomKey !== null) {
				$roomKeys[] = $roomKey;
			}
		}
		$this->cancelKeyRequests($account, $client, $roomKeys);
		$olm->removeHeldOneTimeKeys($this->timeFactory->getTime() - self::ONE_TIME_KEY_HOLD);
		// Used one-time keys are saved before anything else can fail
		$this->saveOlmAccount($account, $olm);

		try {
			$this->publishKeys($account, $client, $olm, $batch, $isNew);
		} catch (UnknownTokenException $e) {
			throw $e;
		} catch (MatrixException $e) {
			// The keys stay unpublished and are uploaded with the next batch, the room keys of this one are kept
			$this->logger->warning('Keys of the device could not be published for ' . $account->getMxid(), ['exception' => $e]);
		}
		$this->saveOlmAccount($account, $olm);
		return $roomKeys;
	}

	/**
	 * @return ?Event The event with the decrypted type and content, null when the key is missing or the event is invalid
	 */
	public function decryptRoomEvent(Account $account, Client $client, string $roomId, Event $event): ?Event {
		if (!$this->isAvailable()) {
			return null;
		}
		$sessionId = $event->content['session_id'] ?? null;
		if (!is_string($sessionId)) {
			return null;
		}
		// The sender key of the event is deprecated and may be missing, then every device that claims the session is tried
		$senderKey = $event->content['sender_key'] ?? null;
		$candidates = array_filter(
			$this->inboundGroupSessionMapper->findBySessionId((string)$account->getId(), $roomId, $sessionId),
			static fn (InboundGroupSession $stored): bool => !is_string($senderKey) || $stored->getSenderKey() === $senderKey,
		);
		foreach ($candidates as $stored) {
			$decrypted = $this->decryptWithSession($account, $client, $roomId, $event, $stored);
			if ($decrypted !== null) {
				return $event->withDecryptedContent($decrypted['type'], $decrypted['content'], $sessionId, $decrypted['index'], $stored->getSenderKey(), $stored->getAuthenticated());
			}
		}
		return null;
	}

	/**
	 * @return ?array{type: string, content: array<string, mixed>, index: int}
	 */
	protected function decryptWithSession(Account $account, Client $client, string $roomId, Event $event, InboundGroupSession $stored): ?array {
		if ($stored->getSender() !== '' && $stored->getSender() !== $event->sender) {
			// The room key was shared by a device of another user
			$this->logger->warning('Matrix event ' . $event->eventId . ' of ' . $event->sender . ' uses a room key of ' . $stored->getSender());
			return null;
		}

		try {
			$session = InboundSession::unpickle($this->crypto->decrypt($stored->getPickle()));
			$decrypted = MegolmEnvelope::decrypt($session, $event->content, $roomId);
		} catch (CryptoException $e) {
			$this->logger->info('Matrix event ' . $event->eventId . ' could not be decrypted: ' . $e->getMessage());
			return null;
		}

		if ($stored->getSender() === '') {
			// A forwarded or backed up room key belongs to the user whose device has both keys the session claims,
			// it is only bound once a message was decrypted, so garbage events do not bind it to their sender
			$device = $this->findDevice($account, $client, $event->sender, $stored->getSenderKey());
			if ($device === null || $stored->getClaimedEd25519() === null || !hash_equals($device->getEd25519(), $stored->getClaimedEd25519())) {
				$this->logger->warning('Matrix event ' . $event->eventId . ' of ' . $event->sender . ' uses a room key of another device');
				return null;
			}
			$stored->setSender($event->sender);
			$this->inboundGroupSessionMapper->update($stored);
		}
		return $decrypted;
	}

	/**
	 * Identity keys of the devices that sent the session themselves, with the user of the device
	 *
	 * @return array<string, string> Matrix user ids indexed by identity key
	 */
	public function getAuthenticatedSenders(Account $account, string $roomId, string $sessionId): array {
		$senders = [];
		$sessions = $this->inboundGroupSessionMapper->findBySessionId((string)$account->getId(), $roomId, $sessionId);
		foreach ($sessions as $stored) {
			if ($stored->getAuthenticated()) {
				$senders[$stored->getSenderKey()] = $stored->getSender();
			}
		}
		return $senders;
	}

	/**
	 * Encrypt an event for a room. The room key is shared with the devices of
	 * the members that do not have it yet, and replaced regularly and when a
	 * device that had it is not in the room anymore.
	 *
	 * @param list<string> $members Matrix user ids of the joined and invited members
	 * @param array<string, mixed> $content
	 * @param ?int $rotationPeriodMs Rotation of the room, only used when shorter than ROTATION_SECONDS
	 * @param ?int $rotationPeriodMsgs Rotation of the room, only used when shorter than ROTATION_MESSAGES
	 * @return array<string, mixed> Content of the m.room.encrypted event
	 * @throws CryptoException when the device has no keys yet
	 * @throws MatrixException
	 */
	public function encryptRoomEvent(Account $account, Client $client, string $roomId, array $members, string $type, array $content, ?int $rotationPeriodMs = null, ?int $rotationPeriodMsgs = null): array {
		if (!$this->isAvailable() || $account->getOlmAccount() === null) {
			throw new CryptoException('The device has no keys yet');
		}
		$rotationMessages = min(self::ROTATION_MESSAGES, $rotationPeriodMsgs ?? self::ROTATION_MESSAGES);
		$rotationSeconds = min(self::ROTATION_SECONDS, intdiv($rotationPeriodMs ?? self::ROTATION_SECONDS * 1000, 1000));
		return $this->lock->run('crypto/' . $account->getId(), function () use ($account, $client, $roomId, $members, $type, $content, $rotationMessages, $rotationSeconds): array {
			$olm = OlmAccount::unpickle($this->crypto->decrypt((string)$account->getOlmAccount()));
			$recipients = [];
			foreach ($this->getDevices($account, $client, $members) as $mxid => $devices) {
				foreach ($devices as $device) {
					if ($mxid !== $account->getMxid() || $device->getDeviceId() !== $account->getDeviceId()) {
						$recipients[$mxid . '|' . $device->getDeviceId()] = $device;
					}
				}
			}

			$stored = $this->outboundGroupSessionMapper->find((string)$account->getId(), $roomId);
			$session = $stored !== null ? OutboundSession::unpickle($this->crypto->decrypt($stored->getPickle())) : null;
			/** @var list<string> $sharedWith */
			$sharedWith = $stored !== null ? json_decode($stored->getSharedWith(), true) : [];
			if ($session === null
				|| $session->getMessageIndex() >= $rotationMessages
				|| $session->getCreatedAt() + $rotationSeconds <= $this->timeFactory->getTime()
				|| array_diff($sharedWith, array_keys($recipients)) !== []) {
				$session = OutboundSession::create($this->timeFactory->getTime());
				$sharedWith = [];
				// Our own messages can be decrypted when they come back with the sync
				$this->storeRoomKey($account, $account->getMxid(), $olm->getIdentityKeyBase64(), $olm->getSigningKeyBase64(), MegolmEnvelope::roomKeyContent($session, $roomId));
			}

			$missing = array_diff_key($recipients, array_flip($sharedWith));
			$sharedWith = array_merge($sharedWith, $this->shareRoomKey($account, $client, $olm, $roomId, $session, $missing));
			$encrypted = MegolmEnvelope::encrypt($session, $olm, $account->getDeviceId(), $roomId, $type, $content);

			// Stored before the event is sent, so a message index is never used twice
			$stored ??= new OutboundGroupSession();
			$stored->setAccountId((string)$account->getId());
			$stored->setRoomId($roomId);
			$stored->setPickle($this->crypto->encrypt($session->pickle()));
			$stored->setSharedWith(json_encode($sharedWith, JSON_THROW_ON_ERROR));
			$stored->getId() === null ? $this->outboundGroupSessionMapper->insert($stored) : $this->outboundGroupSessionMapper->update($stored);
			return $encrypted;
		});
	}

	/**
	 * @return ?string Unpadded base64 signing key of the device of the server, null before the first sync
	 */
	public function getSigningKey(Account $account): ?string {
		$olm = $account->getOlmAccount();
		return $olm !== null ? OlmAccount::unpickle($this->crypto->decrypt($olm))->getSigningKeyBase64() : null;
	}

	/**
	 * Whether another device of the user cross-signed the device of the server, so
	 * MSC4153-compliant clients keep sharing room keys with it
	 *
	 * @return ?bool null when encryption is not available on the server
	 */
	public function isVerified(Account $account, Client $client, bool $force = false): ?bool {
		$status = $this->getVerificationStatus($account, $client, $force);
		return $status !== null ? $status === self::VERIFICATION_VERIFIED : null;
	}

	/**
	 * Whether encrypted rooms are not mirrored yet, because the user can verify
	 * the device of the server, but did not verify it (yet). Other devices may
	 * not share room keys with it before a successful verification. Users
	 * without cross-signing keys can not verify it, their rooms are mirrored.
	 */
	public function holdsBackEncryptedRooms(Account $account, Client $client): bool {
		return $this->getVerificationStatus($account, $client) === self::VERIFICATION_UNVERIFIED;
	}

	/**
	 * The result is reused for VERIFIED_CHECK_TTL seconds unless $force is set
	 *
	 * @return ?self::VERIFICATION_* null when encryption is not available on the server
	 */
	protected function getVerificationStatus(Account $account, Client $client, bool $force = false): ?string {
		if (!$this->isAvailable()) {
			return null;
		}
		$cacheKey = (string)$account->getId();
		if (!$force) {
			$cached = $this->verifiedCache->get($cacheKey);
			if (in_array($cached, [self::VERIFICATION_VERIFIED, self::VERIFICATION_UNVERIFIED, self::VERIFICATION_NO_CROSS_SIGNING], true)) {
				return $cached;
			}
		}
		$status = $this->checkVerificationStatus($account, $client);
		$this->verifiedCache->set($cacheKey, $status, self::VERIFIED_CHECK_TTL);
		return $status;
	}

	/**
	 * Forget the cached verification status, so the next check is live again
	 */
	public function forgetVerified(Account $account): void {
		$this->verifiedCache->remove((string)$account->getId());
	}

	/**
	 * The other device cross-signed the device of the server. Room keys are
	 * requested again, devices that refused to share them with an unverified
	 * device answer now.
	 */
	public function onVerificationDone(Account $account): void {
		$this->forgetVerified($account);
		$this->keyRerequestCache->set((string)$account->getId(), 1, self::KEY_REQUEST_TTL);
	}

	/**
	 * Whether the room keys of all waiting messages should be requested again,
	 * because the device was verified or the user has a new device. Requests
	 * are answered within KEY_REQUEST_TTL anyway, so the mark expires then.
	 */
	public function takeKeysToRequestAgain(Account $account): bool {
		$cacheKey = (string)$account->getId();
		if ($this->keyRerequestCache->get($cacheKey) === null) {
			return false;
		}
		$this->keyRerequestCache->remove($cacheKey);
		return true;
	}

	/**
	 * @return self::VERIFICATION_*
	 */
	protected function checkVerificationStatus(Account $account, Client $client): string {
		try {
			$keys = $client->getVerificationKeys($account->getMxid(), $account->getDeviceId());
		} catch (MatrixException $e) {
			$this->logger->info('Cross-signing of ' . $account->getMxid() . ' could not be checked', ['exception' => $e]);
			return self::VERIFICATION_UNVERIFIED;
		}
		if (self::crossSigningKey($keys['masterKey'], $account->getMxid(), 'master') === null) {
			return self::VERIFICATION_NO_CROSS_SIGNING;
		}
		$ownKey = $this->getSigningKey($account);
		return $ownKey !== null && $this->isCrossSigned($account, $client, $account->getDeviceId(), $ownKey, $keys)
			? self::VERIFICATION_VERIFIED
			: self::VERIFICATION_UNVERIFIED;
	}

	/**
	 * Whether a device of the user is cross-signed. The chain starts at the
	 * master key that another device of the user verified with SAS, the
	 * homeserver could publish its own cross-signing keys otherwise.
	 *
	 * @param string $ed25519 Signing key the device is known with, an earlier cross-signed key of the same device id does not count
	 * @param ?array{device: \stdClass|null, masterKey: \stdClass|null, selfSigningKey: \stdClass|null} $keys Keys of the device that were queried already
	 */
	protected function isCrossSigned(Account $account, Client $client, string $deviceId, string $ed25519, ?array $keys = null): bool {
		$pinned = $account->getMasterKey();
		if ($pinned === null) {
			return false;
		}
		try {
			$keys ??= $client->getVerificationKeys($account->getMxid(), $deviceId);
		} catch (MatrixException $e) {
			$this->logger->info('Cross-signing of ' . $account->getMxid() . ' could not be checked', ['exception' => $e]);
			return false;
		}
		$mxid = $account->getMxid();
		$masterKey = self::crossSigningKey($keys['masterKey'], $mxid, 'master');
		$selfSigningKey = self::crossSigningKey($keys['selfSigningKey'], $mxid, 'self_signing');
		if ($keys['device'] === null || $keys['selfSigningKey'] === null || $masterKey === null || $selfSigningKey === null || !hash_equals($pinned, $masterKey)) {
			return false;
		}
		$deviceKey = Canonical::toArray($keys['device'])['keys']['ed25519:' . $deviceId] ?? null;
		if (!is_string($deviceKey) || !hash_equals($ed25519, $deviceKey)) {
			return false;
		}
		try {
			return Keys::verifyJson($keys['selfSigningKey'], $mxid, 'ed25519:' . $masterKey, Base64::decode($masterKey))
				&& Keys::verifyJson($keys['device'], $mxid, 'ed25519:' . $selfSigningKey, Base64::decode($selfSigningKey));
		} catch (CryptoException) {
			return false;
		}
	}

	/**
	 * Public key of a cross-signing key of the user, which has exactly one
	 * ed25519 key whose id is the public key
	 *
	 * @param array<string, mixed>|\stdClass|null $signed
	 */
	protected static function crossSigningKey(array|\stdClass|null $signed, string $mxid, string $usage): ?string {
		$key = $signed !== null ? Canonical::toArray($signed) : [];
		$publicKeys = is_array($key['keys'] ?? null) ? $key['keys'] : [];
		if (($key['user_id'] ?? null) !== $mxid
			|| !in_array($usage, is_array($key['usage'] ?? null) ? $key['usage'] : [], true)
			|| count($publicKeys) !== 1) {
			return null;
		}
		$publicKey = reset($publicKeys);
		return is_string($publicKey) && array_key_first($publicKeys) === 'ed25519:' . $publicKey ? $publicKey : null;
	}

	/**
	 * Pin the master key of the user when the device verified with SAS
	 * included it in its MAC
	 */
	protected function pinMasterKey(Account $account, Client $client, SasVerification $verification): void {
		$verifiedKeys = $verification->getVerifiedKeys();
		if ($verifiedKeys === []) {
			return;
		}
		$keys = $client->getVerificationKeys($account->getMxid(), $account->getDeviceId());
		$masterKey = self::crossSigningKey($keys['masterKey'], $account->getMxid(), 'master');
		if ($masterKey !== null && in_array($masterKey, $verifiedKeys, true) && $masterKey !== $account->getMasterKey()) {
			$account->setMasterKey($masterKey);
			$this->accountMapper->update($account);
		}
	}

	/**
	 * Forget the keys and sessions of the device, for example when the
	 * account logged in with a new device
	 */
	public function wipe(Account $account): void {
		$this->deviceMapper->deleteForAccount((string)$account->getId());
		$this->olmSessionMapper->deleteForAccount((string)$account->getId());
		$this->inboundGroupSessionMapper->deleteForAccount((string)$account->getId());
		$this->outboundGroupSessionMapper->deleteForAccount((string)$account->getId());
		$this->verifiedCache->remove((string)$account->getId());
		$account->setOlmAccount(null);
		$account->setBackupKey(null);
		$account->setMasterKey(null);
	}

	/**
	 * @return ?array{0: string, 1: string} Matrix room id and session id of a new room key
	 * @throws CryptoException
	 */
	protected function receiveToDevice(Account $account, Client $client, OlmAccount $olm, Event $event): ?array {
		if (($event->content['algorithm'] ?? null) !== OlmEnvelope::ALGORITHM) {
			return null;
		}
		$ciphertext = OlmEnvelope::ourCiphertext($event->content, $olm);
		$senderKey = $event->content['sender_key'] ?? null;
		if ($ciphertext === null || !is_string($senderKey)) {
			return null;
		}

		try {
			['plaintext' => $plaintext, 'newSession' => $newSession, 'oneTimeKeyId' => $oneTimeKeyId] = $this->decryptOlm($account, $olm, $event->sender, $senderKey, $ciphertext['type'], $ciphertext['body']);
		} catch (ReplayedMessageException $e) {
			// The session works, the batch was only delivered again
			throw $e;
		} catch (CryptoException $e) {
			$this->unwedge($account, $client, $olm, $event->sender, $senderKey);
			throw $e;
		}
		try {
			$payload = OlmEnvelope::validatePayload($plaintext, $event->sender, $olm, $account->getMxid());
		} catch (CryptoException $e) {
			if ($oneTimeKeyId !== null) {
				$olm->holdOneTimeKey($oneTimeKeyId, $this->timeFactory->getTime());
			}
			throw $e;
		}
		if ($newSession !== null) {
			// Only stored for the user once the message is known to come from them, until then the one-time key
			// stays for the next message of the device, which starts the same session as long as it got no reply
			$this->olmSessionMapper->insert($newSession);
			$this->noOlmCache->remove($this->noOlmCacheKey($account, $event->sender, $senderKey));
			if ($oneTimeKeyId !== null) {
				$olm->removeOneTimeKey($oneTimeKeyId);
			}
		}
		if (self::isVerification($payload['type'])) {
			$this->handleVerification($account, $client, $event->sender, $payload['type'], $payload['content'], $payload['canonicalContent']);
			return null;
		}
		if ($payload['type'] !== 'm.room_key' && $payload['type'] !== 'm.forwarded_room_key') {
			return null;
		}

		// The sender has to own the device that the key came from
		$device = $this->findDevice($account, $client, $event->sender, $senderKey);
		if ($device === null || !hash_equals($device->getEd25519(), $payload['claimedEd25519'])) {
			throw new CryptoException('Room key from an unknown device');
		}
		if ($payload['type'] === 'm.room_key') {
			return $this->storeRoomKey($account, $event->sender, $senderKey, $device->getEd25519(), $payload['content']);
		}
		// Other devices of the user answer key requests, the device has to be verified with emoji or cross-signed
		if ($event->sender !== $account->getMxid()
			|| (!$device->getVerified() && !$this->isCrossSigned($account, $client, $device->getDeviceId(), $device->getEd25519()))) {
			throw new CryptoException('Forwarded room key from a device that is not verified');
		}
		return $this->importRoomKey($account, $payload['content']);
	}

	/**
	 * A room key that another device of the user or the key backup had, the
	 * user that shared it originally is only known by the keys of their device
	 * that the key claims. Anyone who can write to the key backup can claim any
	 * keys, so the session is not authenticated.
	 *
	 * @param array<string, mixed> $content m.forwarded_room_key content
	 * @return ?array{0: string, 1: string} Matrix room id and session id when the key is new or goes back further
	 * @throws CryptoException
	 */
	protected function importRoomKey(Account $account, array $content): ?array {
		$roomId = $content['room_id'] ?? null;
		$sessionId = $content['session_id'] ?? null;
		$sessionKey = $content['session_key'] ?? null;
		$senderKey = $content['sender_key'] ?? null;
		// m.forwarded_room_key names it sender_claimed_ed25519_key, the key backup sender_claimed_keys
		$claimedEd25519 = $content['sender_claimed_ed25519_key'] ?? (is_array($content['sender_claimed_keys'] ?? null) ? ($content['sender_claimed_keys']['ed25519'] ?? null) : null);
		if (($content['algorithm'] ?? null) !== MegolmEnvelope::ALGORITHM || !is_string($roomId) || !is_string($sessionId) || !is_string($sessionKey) || !is_string($senderKey) || !is_string($claimedEd25519)) {
			return null;
		}
		$session = InboundSession::fromExportedKey($sessionKey);
		if ($session->getId() !== $sessionId) {
			throw new CryptoException('Forwarded room key does not match the session id');
		}

		$stored = $this->inboundGroupSessionMapper->find((string)$account->getId(), $roomId, $senderKey, $sessionId, $claimedEd25519);
		if ($stored !== null) {
			// Only an earlier state of the same session is taken, the sender and whether it is authenticated stay
			if (!$this->isEarlierState($stored, $session)) {
				return null;
			}
		} else {
			$stored = new InboundGroupSession();
			$stored->setAccountId((string)$account->getId());
			$stored->setRoomId($roomId);
			$stored->setSessionId($sessionId);
			// Set when the first message is decrypted, see decryptWithSession()
			$stored->setSender('');
			$stored->setSenderKey($senderKey);
			$stored->setClaimedEd25519($claimedEd25519);
			$stored->setAuthenticated(false);
		}
		$stored->setFirstKnownIndex($session->getFirstKnownIndex());
		$stored->setPickle($this->crypto->encrypt($session->pickle()));
		$stored->getId() === null ? $this->inboundGroupSessionMapper->insert($stored) : $this->inboundGroupSessionMapper->update($stored);
		return [$roomId, $sessionId];
	}

	/**
	 * Ask the other devices of the user for the room keys of events that could not be decrypted
	 *
	 * @param list<Event> $events Encrypted events
	 * @param bool $again Whether sessions that were requested already are requested again, for devices that can answer now
	 * @return list<array{0: string, 1: string}> Matrix room id and session id of room keys found in the key backup
	 * @throws MatrixException
	 */
	public function requestRoomKeys(Account $account, Client $client, string $roomId, array $events, bool $again = false): array {
		if (!$this->isAvailable() || $account->getOlmAccount() === null) {
			return [];
		}
		$backup = $account->getBackupKey() !== null ? json_decode($this->crypto->decrypt($account->getBackupKey()), true) : null;
		$roomKeys = [];
		$requested = [];
		foreach ($events as $event) {
			$sessionId = $event->content['session_id'] ?? null;
			$senderKey = $event->content['sender_key'] ?? null;
			if (!is_string($sessionId) || isset($requested[$sessionId]) || count($requested) >= self::KEY_REQUESTS
				|| $this->hasSession($account, $roomId, $sessionId, $event->sender, is_string($senderKey) ? $senderKey : null, self::messageIndex($event->content['ciphertext'] ?? null))) {
				continue;
			}
			$requested[$sessionId] = true;
			if (is_array($backup)) {
				$roomKey = $this->getFromBackup($account, $client, Base64::decode($backup['key']), $backup['version'], $roomId, $sessionId);
				if ($roomKey !== null) {
					$roomKeys[] = $roomKey;
					continue;
				}
			}
			$cacheKey = $this->keyRequestCacheKey($account, $roomId, $sessionId);
			if (!$again && $this->keyRequestCache->get($cacheKey) !== null) {
				// Asked already, the other devices answer when they get the key
				continue;
			}
			$requestId = $this->secureRandom->generate(24, ISecureRandom::CHAR_ALPHANUMERIC);
			$body = ['algorithm' => MegolmEnvelope::ALGORITHM, 'room_id' => $roomId, 'session_id' => $sessionId];
			if (is_string($senderKey)) {
				$body['sender_key'] = $senderKey;
			}
			$client->sendToDevice('m.room_key_request', [$account->getMxid() => ['*' => [
				'action' => 'request',
				'body' => $body,
				'request_id' => $requestId,
				'requesting_device_id' => $account->getDeviceId(),
			]]], $requestId);
			$this->keyRequestCache->set($cacheKey, json_encode([
				'id' => $requestId,
				'sender' => $event->sender,
				'senderKey' => is_string($senderKey) ? $senderKey : null,
				'index' => self::messageIndex($event->content['ciphertext'] ?? null),
			], JSON_THROW_ON_ERROR), self::KEY_REQUEST_TTL);
		}
		$this->cancelKeyRequests($account, $client, $roomKeys);
		return $roomKeys;
	}

	/**
	 * Tell the other devices of the user that the room keys arrived, so they
	 * do not answer the requests for them anymore. A later state of the
	 * session or a copy of another device does not answer the request.
	 *
	 * @param list<array{0: string, 1: string}> $roomKeys Matrix room id and session id of new room keys
	 */
	protected function cancelKeyRequests(Account $account, Client $client, array $roomKeys): void {
		foreach ($roomKeys as [$roomId, $sessionId]) {
			$cacheKey = $this->keyRequestCacheKey($account, $roomId, $sessionId);
			$cached = $this->keyRequestCache->get($cacheKey);
			$request = is_string($cached) ? json_decode($cached, true) : null;
			if (!is_array($request) || !is_string($request['id'] ?? null)
				|| !$this->hasSession($account, $roomId, $sessionId, (string)$request['sender'], $request['senderKey'] ?? null, $request['index'] ?? null)) {
				continue;
			}
			$requestId = $request['id'];
			try {
				$client->sendToDevice('m.room_key_request', [$account->getMxid() => ['*' => [
					'action' => 'request_cancellation',
					'request_id' => $requestId,
					'requesting_device_id' => $account->getDeviceId(),
				]]], $this->secureRandom->generate(24, ISecureRandom::CHAR_ALPHANUMERIC));
				$this->keyRequestCache->remove($cacheKey);
			} catch (MatrixException $e) {
				$this->logger->info('Room key request ' . $requestId . ' could not be cancelled', ['exception' => $e]);
			}
		}
	}

	/** The session is not readable from the cache key, salted with the secret of the instance */
	protected function keyRequestCacheKey(Account $account, string $roomId, string $sessionId): string {
		return $account->getId() . '/' . bin2hex($this->crypto->calculateHMAC($roomId . '/' . $sessionId));
	}

	/**
	 * Whether the session is known from a device of the sender or not bound to a user yet,
	 * from the device of the sender key when the event names one
	 *
	 * @param ?int $index Message index of the event, a session that starts after it does not count
	 */
	protected function hasSession(Account $account, string $roomId, string $sessionId, string $sender, ?string $senderKey, ?int $index): bool {
		foreach ($this->inboundGroupSessionMapper->findBySessionId((string)$account->getId(), $roomId, $sessionId) as $stored) {
			if (($senderKey !== null && $stored->getSenderKey() !== $senderKey)
				|| ($stored->getSender() !== '' && $stored->getSender() !== $sender)) {
				continue;
			}
			// The other devices and the key backup may have an earlier state of the session
			if ($index === null || $stored->getFirstKnownIndex() <= $index) {
				return true;
			}
		}
		return false;
	}

	/**
	 * Message index of a Megolm message, it is readable without the room key but not verified
	 */
	protected static function messageIndex(mixed $ciphertext): ?int {
		if (!is_string($ciphertext)) {
			return null;
		}
		try {
			return MegolmMessage::decode(Base64::decode($ciphertext))['index'];
		} catch (\Throwable) {
			return null;
		}
	}

	/**
	 * Restore the room keys of the key backup with the recovery key of the
	 * user. The key of the backup is kept, missing room keys are looked up in
	 * the backup later on.
	 *
	 * @return list<array{0: string, 1: string}> Matrix room id and session id of new room keys
	 * @throws \InvalidArgumentException `unavailable`, `recovery-key` when the key is wrong, `backup` when there is no backup
	 * @throws MatrixException
	 */
	public function restoreBackup(Account $account, Client $client, #[\SensitiveParameter] string $recoveryKey): array {
		if (!$this->isAvailable()) {
			throw new \InvalidArgumentException('unavailable');
		}
		try {
			$key = Backup::decodeRecoveryKey($recoveryKey);
		} catch (CryptoException) {
			throw new \InvalidArgumentException('recovery-key');
		}

		try {
			$keyId = $client->getAccountData($account->getMxid(), 'm.secret_storage.default_key')['key'] ?? null;
			if (!is_string($keyId)) {
				throw new \InvalidArgumentException('backup');
			}
			$description = $client->getAccountData($account->getMxid(), 'm.secret_storage.key.' . $keyId);
			$secret = $client->getAccountData($account->getMxid(), Backup::SECRET_NAME)['encrypted'][$keyId] ?? null;
			$version = $client->getRoomKeysVersion();
		} catch (MatrixException $e) {
			if ($e->getErrcode() === 'M_NOT_FOUND') {
				throw new \InvalidArgumentException('backup');
			}
			throw $e;
		}
		if (!is_array($secret) || ($version['algorithm'] ?? null) !== Backup::ALGORITHM || !is_string($version['version'] ?? null)) {
			throw new \InvalidArgumentException('backup');
		}
		if (!Backup::matchesKeyDescription($key, $description)) {
			throw new \InvalidArgumentException('recovery-key');
		}
		try {
			$backupKey = Base64::decode(Backup::decryptSecret($key, Backup::SECRET_NAME, $secret));
		} catch (CryptoException) {
			throw new \InvalidArgumentException('recovery-key');
		}
		if (strlen($backupKey) !== 32 || !hash_equals((string)($version['auth_data']['public_key'] ?? ''), Base64::encode(Keys::curve25519PublicKey($backupKey)))) {
			// The backup was made with another key
			throw new \InvalidArgumentException('backup');
		}

		$account->setBackupKey($this->crypto->encrypt(json_encode(['key' => Base64::encode($backupKey), 'version' => $version['version']], JSON_THROW_ON_ERROR)));
		$this->accountMapper->update($account);

		$sessions = $client->getRoomKeys($version['version']);
		return $this->lock->run('crypto/' . $account->getId(), function () use ($account, $client, $backupKey, $sessions): array {
			$roomKeys = [];
			foreach ($sessions as $roomId => $roomSessions) {
				foreach ($roomSessions as $sessionId => $data) {
					$roomKey = $this->importBackupSession($account, $backupKey, $roomId, $sessionId, $data);
					if ($roomKey !== null) {
						$roomKeys[] = $roomKey;
					}
				}
			}
			$this->cancelKeyRequests($account, $client, $roomKeys);
			return $roomKeys;
		});
	}

	/**
	 * @return ?array{0: string, 1: string} Matrix room id and session id when the backup has the room key
	 * @throws MatrixException
	 */
	protected function getFromBackup(Account $account, Client $client, #[SensitiveParameter] string $backupKey, string $version, string $roomId, string $sessionId): ?array {
		try {
			$data = $client->getRoomKeys($version, $roomId, $sessionId)[$roomId][$sessionId] ?? [];
		} catch (MatrixException $e) {
			if ($e->getErrcode() === 'M_NOT_FOUND') {
				return null;
			}
			throw $e;
		}
		return $this->lock->run('crypto/' . $account->getId(), fn (): ?array => $this->importBackupSession($account, $backupKey, $roomId, $sessionId, $data));
	}

	/**
	 * @param array<string, mixed> $data Session of the backup
	 * @return ?array{0: string, 1: string} Matrix room id and session id when the room key is new
	 */
	protected function importBackupSession(Account $account, #[SensitiveParameter] string $backupKey, string $roomId, string $sessionId, array $data): ?array {
		try {
			$content = Backup::decryptSession($backupKey, is_array($data['session_data'] ?? null) ? $data['session_data'] : []);
			return $this->importRoomKey($account, ['room_id' => $roomId, 'session_id' => $sessionId] + $content);
		} catch (CryptoException $e) {
			$this->logger->info('Session ' . $sessionId . ' of the key backup could not be restored: ' . $e->getMessage());
			return null;
		}
	}

	protected static function isVerification(string $type): bool {
		return str_starts_with($type, 'm.key.verification.');
	}

	/**
	 * Only other devices of the user verify the device of the server
	 *
	 * A failing verification event is ignored, so it does not block the sync
	 *
	 * @param array<string, mixed> $content
	 * @param ?string $canonicalContent Canonical JSON of the content as sent, see {@see Event::$canonicalContent}
	 */
	protected function handleVerification(Account $account, Client $client, string $sender, string $type, array $content, ?string $canonicalContent = null): void {
		if ($sender !== $account->getMxid()) {
			return;
		}
		$findDevice = function (string $deviceId) use ($account, $client): ?MatrixDevice {
			$mxid = $account->getMxid();
			return $this->getDevices($account, $client, [$mxid])[$mxid][$deviceId]
				?? $this->getDevices($account, $client, [$mxid], true)[$mxid][$deviceId]
				?? null;
		};
		try {
			$verification = $this->verificationService->handle(
				$account, $client, $type, $content,
				fn (string $deviceId): ?string => $findDevice($deviceId)?->getEd25519(),
				fn (): array => array_map(strval(...), array_keys($this->getDevices($account, $client, [$account->getMxid()])[$account->getMxid()])),
				$canonicalContent,
			);
			if ($verification?->state !== SasVerification::STATE_DONE) {
				return;
			}
			// The other device proved it has the key, so the room keys it forwards are trusted
			$device = $verification->theirDeviceId !== null ? $findDevice($verification->theirDeviceId) : null;
			if ($device !== null && !$device->getVerified() && hash_equals($device->getEd25519(), (string)$verification->getTheirEd25519())) {
				$device->setVerified(true);
				$this->deviceMapper->update($device);
			}

			$this->pinMasterKey($account, $client, $verification);
			// The other device just cross-signed this device
			$this->onVerificationDone($account);
		} catch (\Throwable $e) {
			$this->logger->warning('Matrix verification event ' . $type . ' was ignored for ' . $account->getMxid(), ['exception' => $e]);
		}
	}

	/**
	 * @return array{plaintext: string, newSession: ?OlmSession, oneTimeKeyId: ?string} A session started by the message is not stored yet and its one-time key not removed
	 * @throws CryptoException
	 */
	protected function decryptOlm(Account $account, OlmAccount $olm, string $mxid, string $senderKey, int $type, string $body): array {
		foreach ($this->olmSessionMapper->findForDevice((string)$account->getId(), $mxid, $senderKey) as $stored) {
			$session = Session::unpickle($this->crypto->decrypt($stored->getPickle()));
			if ($type === Message::TYPE_PREKEY && !$session->matchesPreKeyMessage(Base64::decode($body))) {
				continue;
			}
			try {
				$plaintext = $session->decrypt($type, $body);
			} catch (CryptoException $e) {
				if ($type === Message::TYPE_PREKEY) {
					throw $e;
				}
				continue;
			}
			$stored->setPickle($this->crypto->encrypt($session->pickle()));
			$stored->setLastUsed($this->timeFactory->getTime());
			$this->olmSessionMapper->update($stored);
			return ['plaintext' => $plaintext, 'newSession' => null, 'oneTimeKeyId' => null];
		}

		if ($type !== Message::TYPE_PREKEY) {
			throw new CryptoException('No Olm session for the message');
		}
		['session' => $session, 'plaintext' => $plaintext, 'oneTimeKeyId' => $oneTimeKeyId] = Session::fromPreKeyMessage($olm, $body, Base64::decode($senderKey), false);
		$stored = new OlmSession();
		$stored->setAccountId((string)$account->getId());
		$stored->setMxid($mxid);
		$stored->setSenderKey($senderKey);
		$stored->setSessionId($session->getId());
		$stored->setPickle($this->crypto->encrypt($session->pickle()));
		$stored->setLastUsed($this->timeFactory->getTime());
		return ['plaintext' => $plaintext, 'newSession' => $stored, 'oneTimeKeyId' => $oneTimeKeyId];
	}

	/**
	 * Device of a user with the identity key, the devices are queried again
	 * when the key is unknown
	 */
	protected function findDevice(Account $account, Client $client, string $mxid, string $curve25519): ?MatrixDevice {
		return self::matchDevice($this->getDevices($account, $client, [$mxid])[$mxid], $curve25519)
			?? self::matchDevice($this->getDevices($account, $client, [$mxid], true)[$mxid], $curve25519);
	}

	/**
	 * @param array<string, MatrixDevice> $devices
	 */
	protected static function matchDevice(array $devices, string $curve25519): ?MatrixDevice {
		return array_find($devices, fn ($device) => hash_equals($device->getCurve25519(), $curve25519));
	}

	/**
	 * Devices of users, queried from the homeserver when none are known, they
	 * changed or $refresh is set
	 *
	 * @param list<string> $mxids
	 * @return array<string, array<string, MatrixDevice>> indexed by user id and device id
	 */
	protected function getDevices(Account $account, Client $client, array $mxids, bool $refresh = false): array {
		$devices = $outdated = [];
		foreach (array_unique($mxids) as $mxid) {
			$devices[$mxid] = $this->deviceMapper->findForUser((string)$account->getId(), $mxid);
			if ($refresh || $devices[$mxid] === [] || array_filter($devices[$mxid], static fn (MatrixDevice $device): bool => $device->getOutdated()) !== []) {
				$outdated[] = $mxid;
			}
		}
		if ($outdated === []) {
			return $devices;
		}

		try {
			$published = $client->queryKeys($outdated);
		} catch (MatrixException $e) {
			$this->logger->info('Devices of ' . implode(', ', $outdated) . ' could not be queried', ['exception' => $e]);
			return $devices;
		}
		foreach ($outdated as $mxid) {
			// Users the homeserver could not query keep their known devices
			if (isset($published[$mxid])) {
				$devices[$mxid] = $this->updateDevices($account, $mxid, $devices[$mxid], $published[$mxid]);
			}
		}
		return $devices;
	}

	/**
	 * @param array<string, MatrixDevice> $known Stored devices of the user
	 * @param array<string, array<string, mixed>|\stdClass> $published Signed device keys indexed by device id
	 * @return array<string, MatrixDevice> Current devices of the user
	 */
	protected function updateDevices(Account $account, string $mxid, array $known, array $published): array {
		$devices = [];
		foreach ($published as $deviceId => $raw) {
			try {
				$keys = DeviceKeys::fromArray($mxid, $deviceId, $raw);
			} catch (CryptoException $e) {
				$this->logger->info('Device ' . $deviceId . ' of ' . $mxid . ' was ignored: ' . $e->getMessage());
				continue;
			}

			$device = $known[$deviceId] ?? null;
			if ($device !== null && ($device->getCurve25519() !== $keys->curve25519 || $device->getEd25519() !== $keys->ed25519)) {
				// Devices never change their keys, so the new keys are not trusted
				$this->logger->warning('Device ' . $deviceId . ' of ' . $mxid . ' was published with different keys');
			} elseif ($device === null) {
				$device = new MatrixDevice();
				$device->setAccountId((string)$account->getId());
				$device->setMxid($mxid);
				$device->setDeviceId($deviceId);
				$device->setCurve25519($keys->curve25519);
				$device->setEd25519($keys->ed25519);
				$device = $this->deviceMapper->insert($device);
				if ($mxid === $account->getMxid() && $deviceId !== $account->getDeviceId()) {
					// A new device of the user may have the keys the others didn't have or didn't provide
					$this->keyRerequestCache->set((string)$account->getId(), 1, self::KEY_REQUEST_TTL);
				}
			}
			if ($device->getOutdated()) {
				$device->setOutdated(false);
				$this->deviceMapper->update($device);
			}
			$devices[$deviceId] = $device;
		}

		foreach (array_diff_key($known, $devices) as $removed) {
			$this->deviceMapper->delete($removed);
		}
		return $devices;
	}

	/**
	 * Send the room key to devices, over an existing Olm session or a new one
	 * started with a one-time key of the device
	 *
	 * @param array<string, MatrixDevice> $devices indexed by `user id|device id`
	 * @return list<string> The devices that got the key, as `user id|device id`
	 * @throws MatrixException
	 */
	protected function shareRoomKey(Account $account, Client $client, OlmAccount $olm, string $roomId, OutboundSession $session, array $devices): array {
		$sessions = $withoutSession = [];
		foreach ($devices as $key => $device) {
			$stored = $this->olmSessionMapper->findForDevice((string)$account->getId(), $device->getMxid(), $device->getCurve25519())[0] ?? null;
			if ($stored === null) {
				$withoutSession[$key] = $device;
			} else {
				$sessions[$key] = $stored;
			}
		}

		$sessions += $this->createOlmSessions($account, $client, $olm, $withoutSession);
		$this->sendOlm($account, $client, $olm, $devices, $sessions, 'm.room_key', MegolmEnvelope::roomKeyContent($session, $roomId));
		$this->sendNoOlm($account, $client, $olm, array_diff_key($devices, $sessions));
		return array_keys($sessions);
	}

	/**
	 * Tell devices that no Olm session could be started with them, so they do
	 * not get room keys. A device is told once, until an Olm session with it
	 * was started again.
	 *
	 * @param array<string, MatrixDevice> $devices
	 */
	protected function sendNoOlm(Account $account, Client $client, OlmAccount $olm, array $devices): void {
		$messages = [];
		$cacheKeys = [];
		foreach ($devices as $device) {
			$cacheKey = $this->noOlmCacheKey($account, $device->getMxid(), $device->getCurve25519());
			if ($this->noOlmCache->get($cacheKey) !== null) {
				continue;
			}
			$messages[$device->getMxid()][$device->getDeviceId()] = [
				'algorithm' => MegolmEnvelope::ALGORITHM,
				'code' => 'm.no_olm',
				'reason' => 'Unable to establish a secure channel',
				'sender_key' => $olm->getIdentityKeyBase64(),
			];
			$cacheKeys[] = $cacheKey;
		}
		if ($messages === []) {
			return;
		}
		try {
			$client->sendToDevice('m.room_key.withheld', $messages, $this->secureRandom->generate(24, ISecureRandom::CHAR_ALPHANUMERIC));
		} catch (MatrixException $e) {
			$this->logger->info('Devices without Olm session could not be told about it', ['exception' => $e]);
			return;
		}
		foreach ($cacheKeys as $cacheKey) {
			$this->noOlmCache->set($cacheKey, true, self::NO_OLM_TTL);
		}
	}

	/**
	 * A device did not send a room key. With m.no_olm it could not start an
	 * Olm session with the device, so a new one is started from this side.
	 * The event is not encrypted and may come from anyone, it starts at most
	 * one session per UNWEDGE_INTERVAL.
	 */
	protected function receiveWithheld(Account $account, Client $client, OlmAccount $olm, Event $event): void {
		$code = $event->content['code'] ?? null;
		$senderKey = $event->content['sender_key'] ?? null;
		if ($code === 'm.no_olm' && is_string($senderKey)) {
			$this->unwedge($account, $client, $olm, $event->sender, $senderKey);
			return;
		}
		$roomId = $event->content['room_id'] ?? null;
		$sessionId = $event->content['session_id'] ?? null;
		if (!in_array($code, self::WITHHELD_CODES, true) || !is_string($roomId) || !is_string($sessionId)) {
			return;
		}
		// Anyone can send it, so it only counts for messages of the same sender and only changes the placeholder
		$this->withheldCache->set($this->withheldCacheKey((string)$account->getId(), $roomId, $sessionId), json_encode([
			'sender' => $event->sender,
			'code' => $code,
		], JSON_THROW_ON_ERROR), self::WITHHELD_TTL);
		$this->receivedWithheld[(string)$account->getId()][] = ['roomId' => $roomId, 'sessionId' => $sessionId, 'sender' => $event->sender, 'code' => $code];
	}

	/**
	 * Why the sender of a message withheld its room key
	 *
	 * @return ?value-of<self::WITHHELD_CODES>
	 */
	public function getWithheldCode(string $accountId, string $roomId, string $sessionId, string $sender): ?string {
		$cached = $this->withheldCache->get($this->withheldCacheKey($accountId, $roomId, $sessionId));
		$withheld = is_string($cached) ? json_decode($cached, true, 512, JSON_THROW_ON_ERROR) : null;
		if (!is_array($withheld) || ($withheld['sender'] ?? null) !== $sender || !in_array($withheld['code'] ?? null, self::WITHHELD_CODES, true)) {
			return null;
		}
		return $withheld['code'];
	}

	/**
	 * Room keys withheld in the last sync of the account, to update the placeholders of messages that arrived before
	 *
	 * @return list<array{roomId: string, sessionId: string, sender: string, code: string}>
	 */
	public function takeReceivedWithheld(Account $account): array {
		$withheld = $this->receivedWithheld[(string)$account->getId()] ?? [];
		unset($this->receivedWithheld[(string)$account->getId()]);
		return $withheld;
	}

	/** The session is not readable from the cache key, salted with the secret of the instance */
	protected function withheldCacheKey(string $accountId, string $roomId, string $sessionId): string {
		return $accountId . '/' . bin2hex($this->crypto->calculateHMAC($roomId . '/' . $sessionId));
	}

	/** The device is not readable from the cache key, salted with the secret of the instance */
	protected function noOlmCacheKey(Account $account, string $mxid, string $curve25519): string {
		return $account->getId() . '/' . bin2hex($this->crypto->calculateHMAC($mxid . '/' . $curve25519));
	}

	/**
	 * Start new Olm sessions with one-time keys of the devices
	 *
	 * @param array<string, MatrixDevice> $devices
	 * @return array<string, OlmSession> Sessions of the devices that had a valid one-time key, with the keys of $devices
	 * @throws MatrixException
	 */
	protected function createOlmSessions(Account $account, Client $client, OlmAccount $olm, array $devices): array {
		if ($devices === []) {
			return [];
		}
		$claim = [];
		foreach ($devices as $device) {
			$claim[$device->getMxid()][$device->getDeviceId()] = 'signed_curve25519';
		}
		$claimed = $client->claimKeys($claim);
		$sessions = [];
		foreach ($devices as $key => $device) {
			$oneTimeKey = self::verifiedOneTimeKey($device, $claimed[$device->getMxid()][$device->getDeviceId()] ?? []);
			if ($oneTimeKey === null) {
				$this->logger->info('Device ' . $device->getDeviceId() . ' of ' . $device->getMxid() . ' has no valid one-time key, no Olm session was started');
				continue;
			}
			$olmSession = Session::createOutbound($olm, Base64::decode($device->getCurve25519()), Base64::decode($oneTimeKey));
			$stored = new OlmSession();
			$stored->setAccountId((string)$account->getId());
			$stored->setMxid($device->getMxid());
			$stored->setSenderKey($device->getCurve25519());
			$stored->setSessionId($olmSession->getId());
			$stored->setPickle($this->crypto->encrypt($olmSession->pickle()));
			$sessions[$key] = $this->olmSessionMapper->insert($stored);
			$this->noOlmCache->remove($this->noOlmCacheKey($account, $device->getMxid(), $device->getCurve25519()));
		}
		return $sessions;
	}

	/**
	 * Send an event to devices, encrypted with their Olm session
	 *
	 * @param array<string, MatrixDevice> $devices
	 * @param array<string, OlmSession> $sessions With the keys of $devices
	 * @param array<string, mixed> $content
	 * @throws MatrixException
	 */
	protected function sendOlm(Account $account, Client $client, OlmAccount $olm, array $devices, array $sessions, string $type, array $content): void {
		$messages = [];
		foreach ($sessions as $key => $stored) {
			$device = $devices[$key];
			$olmSession = Session::unpickle($this->crypto->decrypt($stored->getPickle()));
			$recipient = new DeviceKeys($device->getMxid(), $device->getDeviceId(), $device->getCurve25519(), $device->getEd25519(), [], []);
			$messages[$device->getMxid()][$device->getDeviceId()] = OlmEnvelope::encrypt($olm, $account->getMxid(), $account->getDeviceId(), $olmSession, $recipient, $type, $content);
			$stored->setPickle($this->crypto->encrypt($olmSession->pickle()));
			$stored->setLastUsed($this->timeFactory->getTime());
			$this->olmSessionMapper->update($stored);
		}
		if ($messages !== []) {
			$client->sendToDevice('m.room.encrypted', $messages, $this->secureRandom->generate(24, ISecureRandom::CHAR_ALPHANUMERIC));
		}
	}

	/**
	 * A message of the device could not be decrypted, so the device may have
	 * lost its Olm session: a new one is started with an m.dummy event, at most
	 * once per UNWEDGE_INTERVAL
	 */
	protected function unwedge(Account $account, Client $client, OlmAccount $olm, string $mxid, string $senderKey): void {
		// Another user may publish the identity key too, a new session for their device must not delay the real one
		$cacheKey = $account->getId() . '/' . $mxid . '/' . $senderKey;
		if ($this->unwedgeCache->get($cacheKey) !== null) {
			return;
		}
		$this->unwedgeCache->set($cacheKey, true, self::UNWEDGE_INTERVAL);

		try {
			$device = $this->findDevice($account, $client, $mxid, $senderKey);
			if ($device === null) {
				return;
			}
			$devices = ['device' => $device];
			$this->sendOlm($account, $client, $olm, $devices, $this->createOlmSessions($account, $client, $olm, $devices), 'm.dummy', []);
		} catch (MatrixException $e) {
			$this->logger->info('No new Olm session could be started with a device of ' . $mxid, ['exception' => $e]);
		}
	}

	/**
	 * @param array<string, mixed> $claimed Claimed keys of the device, indexed by key id
	 * @return ?string Unpadded base64 one-time key, when the device signed it
	 */
	protected static function verifiedOneTimeKey(MatrixDevice $device, array $claimed): ?string {
		foreach ($claimed as $keyId => $signed) {
			if (!str_starts_with(mb_strtolower((string)$keyId), 'signed_curve25519:') || (!is_array($signed) && !$signed instanceof \stdClass)) {
				continue;
			}
			$key = Canonical::toArray($signed)['key'] ?? null;
			if (is_string($key)
				&& Keys::verifyJson(
					$signed,
					$device->getMxid(),
					'ed25519:' . $device->getDeviceId(),
					Base64::decode($device->getEd25519()))) {
				return $key;
			}
		}
		return null;
	}

	/**
	 * A room key the device that created it sent over Olm, so the session is
	 * authenticated. It replaces a forwarded or backed up copy of the session,
	 * keeping the earlier state when both are the same session.
	 *
	 * @param string $ed25519 Signing key of the device
	 * @param array<string, mixed> $content m.room_key content
	 * @return ?array{0: string, 1: string} Matrix room id and session id when the key is new, goes back further or authenticates a copy
	 * @throws CryptoException
	 */
	protected function storeRoomKey(Account $account, string $sender, string $senderKey, string $ed25519, array $content): ?array {
		$roomId = $content['room_id'] ?? null;
		$sessionId = $content['session_id'] ?? null;
		$sessionKey = $content['session_key'] ?? null;
		if (($content['algorithm'] ?? null) !== MegolmEnvelope::ALGORITHM || !is_string($roomId) || !is_string($sessionId) || !is_string($sessionKey)) {
			return null;
		}
		$session = InboundSession::fromSessionKey($sessionKey);
		if ($session->getId() !== $sessionId) {
			throw new CryptoException('Room key does not match the session id');
		}

		// Copies that claim other signing keys stay apart, only the device itself can send the key over Olm
		$stored = $this->inboundGroupSessionMapper->find((string)$account->getId(), $roomId, $senderKey, $sessionId, $ed25519);
		if ($stored !== null && $stored->getAuthenticated()) {
			// Only the same device can share an earlier state of the session
			if ($stored->getSender() !== $sender || !$this->isEarlierState($stored, $session)) {
				return null;
			}
		} elseif ($stored !== null) {
			// A forwarded or backed up copy, which may also have been made up by whoever can write to the key backup
			$copy = InboundSession::unpickle($this->crypto->decrypt($stored->getPickle()));
			if ($copy->isEarlierStateOf($session)) {
				// The copy goes back further and is proven to be the same session
				$session = $copy;
			}
		} else {
			$stored = new InboundGroupSession();
			$stored->setAccountId((string)$account->getId());
			$stored->setRoomId($roomId);
			$stored->setSessionId($sessionId);
			$stored->setSenderKey($senderKey);
		}
		$stored->setSender($sender);
		$stored->setClaimedEd25519($ed25519);
		$stored->setAuthenticated(true);
		$stored->setFirstKnownIndex($session->getFirstKnownIndex());
		$stored->setPickle($this->crypto->encrypt($session->pickle()));
		$stored->getId() === null ? $this->inboundGroupSessionMapper->insert($stored) : $this->inboundGroupSessionMapper->update($stored);
		return [$roomId, $sessionId];
	}

	/**
	 * Whether the room key goes back further than the stored one and is the
	 * same session, so replacing the stored key does not break decryption
	 */
	protected function isEarlierState(InboundGroupSession $stored, InboundSession $session): bool {
		if ($stored->getFirstKnownIndex() <= $session->getFirstKnownIndex()) {
			return false;
		}
		if (!$session->isEarlierStateOf(InboundSession::unpickle($this->crypto->decrypt($stored->getPickle())))) {
			$this->logger->warning('Room key ' . $stored->getSessionId() . ' was ignored, it does not match the stored state of the session');
			return false;
		}
		return true;
	}

	/**
	 * Upload the device keys with new one-time keys when the device is new
	 * or half of the one-time keys were used, and a new fallback key once
	 * the old one was used
	 *
	 * @throws MatrixException
	 */
	protected function publishKeys(Account $account, Client $client, OlmAccount $olm, SyncBatch $batch, bool $isNew): void {
		$needsOneTimeKeys = $isNew || ($batch->oneTimeKeyCount !== null && $batch->oneTimeKeyCount < self::ONE_TIME_KEYS / 2);
		$needsFallbackKey = $isNew || ($batch->unusedFallbackKeyTypes !== null && !in_array('signed_curve25519', $batch->unusedFallbackKeyTypes, true));
		// Keys of a failed upload are uploaded again instead of new ones, the server may have stored them already
		if ($needsOneTimeKeys && $olm->getUnpublishedOneTimeKeys() === []) {
			$olm->generateOneTimeKeys(self::ONE_TIME_KEYS - ($batch->oneTimeKeyCount ?? 0));
		}
		if ($needsFallbackKey && $olm->getUnpublishedFallbackKey() === null) {
			$olm->generateFallbackKey();
		}

		$keys = $olm->keysForUpload($account->getMxid(), $account->getDeviceId());
		if ($keys['one_time_keys'] === [] && $keys['fallback_keys'] === []) {
			return;
		}
		// Saved before the upload, otherwise the next attempt generates other keys with the same ids, which the server rejects
		$this->saveOlmAccount($account, $olm);
		$client->uploadKeys($olm->deviceKeys($account->getMxid(), $account->getDeviceId()), $keys['one_time_keys'], $keys['fallback_keys']);
		$olm->markKeysAsPublished();
	}

	protected function saveOlmAccount(Account $account, OlmAccount $olm): void {
		$account->setOlmAccount($this->crypto->encrypt($olm->pickle()));
		$this->accountMapper->update($account);
	}
}
