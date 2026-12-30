<?php

declare(strict_types=1);
/**
 * SPDX-FileCopyrightText: 2026 Nextcloud GmbH and Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\Talk\Matrix\Service;

use OCA\Talk\CachePrefix;
use OCA\Talk\Config;
use OCA\Talk\Matrix\BackgroundJob\MatrixAccountSync;
use OCA\Talk\Matrix\Client\Client;
use OCA\Talk\Matrix\Client\Exception\MatrixException;
use OCA\Talk\Matrix\Client\Exception\UnknownTokenException;
use OCA\Talk\Matrix\Client\Model\LoginResult;
use OCA\Talk\Matrix\Client\Util\Identifier;
use OCA\Talk\Matrix\ClientFactory;
use OCA\Talk\Matrix\Model\Account;
use OCA\Talk\Matrix\Model\AccountMapper;
use OCA\Talk\Matrix\Model\Homeserver;
use OCA\Talk\Matrix\Model\HomeserverMapper;
use OCA\Talk\Matrix\Sync\RoomSyncService;
use OCP\AppFramework\Db\DoesNotExistException;
use OCP\AppFramework\Utility\ITimeFactory;
use OCP\BackgroundJob\IJobList;
use OCP\DB\Exception;
use OCP\Defaults;
use OCP\ICache;
use OCP\ICacheFactory;
use OCP\IUser;
use OCP\Notification\IManager as INotificationManager;
use OCP\Notification\INotification;
use OCP\Security\ICrypto;
use Psr\Log\LoggerInterface;

/**
 * Linking, re-login and unlinking of Matrix accounts. Talk becomes a device on
 * the user's Matrix account, the password is used once and never stored.
 */
class AccountService {
	/** Seconds the result of a connection check is reused */
	public const CONNECTION_CHECK_TTL = 300;
	/** Seconds an upload or download of media may take */
	public const MEDIA_TIMEOUT = 600;

	private ICache $connectionCache;

	public function __construct(
		private readonly AccountMapper $mapper,
		private readonly HomeserverMapper $homeserverMapper,
		private readonly ClientFactory $clientFactory,
		private readonly RoomSyncService $roomSyncService,
		private readonly Config $config,
		private readonly ICrypto $crypto,
		private readonly CryptoService $cryptoService,
		private readonly Defaults $defaults,
		private readonly INotificationManager $notificationManager,
		private readonly IJobList $jobList,
		private readonly ITimeFactory $timeFactory,
		private readonly LoggerInterface $logger,
		ICacheFactory $cacheFactory,
	) {
		$this->connectionCache = $cacheFactory->createDistributed(CachePrefix::MATRIX_CONNECTION);
	}

	public function getForUser(string $userId): ?Account {
		try {
			return $this->mapper->getByUserId($userId);
		} catch (DoesNotExistException) {
			return null;
		}
	}

	/**
	 * @param string $offset Only return accounts of users after this user id
	 * @param string $homeserverId Only return accounts on this homeserver, empty for all
	 * @return list<Account>
	 */
	public function getAll(string $offset = '', int $limit = 1000, string $homeserverId = ''): array {
		return $this->mapper->getAll($offset, $limit, $homeserverId);
	}

	/**
	 * @throws \InvalidArgumentException 'not-allowed' | 'already-linked' | 'homeserver' | 'user' | 'matrix'
	 * @throws MatrixException login failure, ForbiddenException for wrong credentials
	 */
	public function link(IUser $user, string $homeserverId, string $matrixUser, #[\SensitiveParameter] string $password): Account {
		$homeserver = $this->getHomeserverToLink($user, $homeserverId);

		try {
			$mxid = Identifier::normalizeUserId($matrixUser, $homeserver->getServerName());
		} catch (\InvalidArgumentException) {
			throw new \InvalidArgumentException('user');
		}
		if (!$this->belongsToHomeserver($mxid, $homeserver)) {
			throw new \InvalidArgumentException('user');
		}

		$client = $this->clientFactory->forHomeserver($homeserver);
		$login = $client->loginWithPassword(Identifier::localpart($mxid), $password, $this->getDeviceName());
		if ($login->userId === '' || !$this->belongsToHomeserver($login->userId, $homeserver)) {
			$this->logoutQuietly($client, $login->accessToken, $login->userId);
			throw new \InvalidArgumentException('user');
		}

		$account = $this->insertAccount($user, $homeserver, $client, $login->userId, $login);
		$this->cryptoService->initDevice($account, $client->withAccessToken($login->accessToken));
		$this->queueSync($account);
		return $account;
	}

	/**
	 * Link an account with the login token of a single sign-on, the homeserver
	 * decides which Matrix user it belongs to
	 *
	 * @throws \InvalidArgumentException 'not-allowed' | 'already-linked' | 'homeserver' | 'user' | 'matrix'
	 * @throws MatrixException login failure, ForbiddenException for an invalid or expired token
	 */
	public function linkWithLoginToken(IUser $user, string $homeserverId, #[\SensitiveParameter] string $loginToken): Account {
		$homeserver = $this->getHomeserverToLink($user, $homeserverId);

		$client = $this->clientFactory->forHomeserver($homeserver);
		$login = $client->loginWithToken($loginToken, $this->getDeviceName());
		if ($login->userId === '' || !$this->belongsToHomeserver($login->userId, $homeserver)) {
			$this->logoutQuietly($client, $login->accessToken, $login->userId);
			throw new \InvalidArgumentException('user');
		}

		$account = $this->insertAccount($user, $homeserver, $client, $login->userId, $login);
		$this->cryptoService->initDevice($account, $client->withAccessToken($login->accessToken));
		$this->queueSync($account);
		return $account;
	}

	/**
	 * The next background job run syncs the account, without waiting for the
	 * sync interval. The initial sync can take long, so not in the request.
	 */
	private function queueSync(Account $account): void {
		$this->jobList->add(MatrixAccountSync::class, MatrixAccountSync::argument((string)$account->getId()));
	}

	/**
	 * @throws \InvalidArgumentException 'not-allowed' | 'already-linked' | 'homeserver'
	 */
	private function getHomeserverToLink(IUser $user, string $homeserverId): Homeserver {
		if (!$this->config->canLinkMatrixAccount($user)) {
			throw new \InvalidArgumentException('not-allowed');
		}
		if ($this->getForUser($user->getUID()) !== null) {
			throw new \InvalidArgumentException('already-linked');
		}
		return $this->getEnabledHomeserver($homeserverId);
	}

	private function belongsToHomeserver(string $mxid, Homeserver $homeserver): bool {
		try {
			return strcasecmp(Identifier::serverName($mxid), $homeserver->getServerName()) === 0;
		} catch (\InvalidArgumentException) {
			return false;
		}
	}

	/**
	 * A Matrix user can only be linked by one user. This is checked only after
	 * the homeserver accepted the login, so only someone who can log in as the
	 * Matrix user learns that linking failed.
	 *
	 * @throws \InvalidArgumentException 'matrix' when the Matrix user is linked by another user
	 */
	private function insertAccount(IUser $user, Homeserver $homeserver, Client $client, string $mxid, LoginResult $login): Account {
		try {
			$this->mapper->getByMxid($mxid);
			$this->logoutQuietly($client, $login->accessToken, $mxid);
			throw new \InvalidArgumentException('matrix');
		} catch (DoesNotExistException) {
		}

		$account = new Account();
		$account->setUserId($user->getUID());
		$account->setHomeserverId((string)$homeserver->getId());
		$account->setMxid($mxid);
		$account->setAccessToken($this->crypto->encrypt($login->accessToken));
		$account->setDeviceId($login->deviceId);
		try {
			return $this->mapper->insert($account);
		} catch (Exception $e) {
			if ($e->getReason() !== Exception::REASON_UNIQUE_CONSTRAINT_VIOLATION) {
				throw $e;
			}
			// Linked at the same time by another request
			$this->logoutQuietly($client, $login->accessToken, $mxid);
			throw new \InvalidArgumentException('matrix');
		}
	}

	private function logoutQuietly(Client $client, #[\SensitiveParameter] string $accessToken, string $mxid): void {
		if ($accessToken === '') {
			return;
		}
		try {
			$client->withAccessToken($accessToken)->logout();
		} catch (MatrixException $e) {
			$this->logger->info('Matrix logout of a rejected login failed for ' . $mxid, ['exception' => $e]);
		}
	}

	/**
	 * Log in again after the homeserver rejected the access token, the device id
	 * is reused so the device of Talk stays the same
	 *
	 * @throws \InvalidArgumentException 'not-allowed' | 'homeserver' | 'user'
	 * @throws MatrixException login failure, ForbiddenException for wrong credentials
	 */
	public function relogin(IUser $user, Account $account, #[\SensitiveParameter] string $password): Account {
		$homeserver = $this->getHomeserverToRelogin($user, $account);

		$client = $this->clientFactory->forHomeserver($homeserver);
		$login = $client->loginWithPassword(Identifier::localpart($account->getMxid()), $password, $this->getDeviceName(), $account->getDeviceId());
		return $this->applyRelogin($account, $client, $login);
	}

	/**
	 * Log in again with the login token of a single sign-on, the device id is
	 * reused so the device of Talk stays the same
	 *
	 * @throws \InvalidArgumentException 'not-allowed' | 'homeserver' | 'user'
	 * @throws MatrixException login failure, ForbiddenException for an invalid or expired token
	 */
	public function reloginWithLoginToken(IUser $user, Account $account, #[\SensitiveParameter] string $loginToken): Account {
		$homeserver = $this->getHomeserverToRelogin($user, $account);

		$client = $this->clientFactory->forHomeserver($homeserver);
		$login = $client->loginWithToken($loginToken, $this->getDeviceName(), $account->getDeviceId());
		return $this->applyRelogin($account, $client, $login);
	}

	/**
	 * @throws \InvalidArgumentException 'not-allowed' | 'homeserver'
	 */
	private function getHomeserverToRelogin(IUser $user, Account $account): Homeserver {
		if (!$this->config->canLinkMatrixAccount($user)) {
			throw new \InvalidArgumentException('not-allowed');
		}
		return $this->getEnabledHomeserver($account->getHomeserverId());
	}

	/**
	 * @throws \InvalidArgumentException 'user' when the login belongs to another Matrix user
	 */
	private function applyRelogin(Account $account, Client $client, LoginResult $login): Account {
		if ($login->userId === '' || strcasecmp($login->userId, $account->getMxid()) !== 0) {
			$this->logoutQuietly($client, $login->accessToken, $login->userId);
			throw new \InvalidArgumentException('user');
		}

		$newDevice = $login->deviceId !== $account->getDeviceId();
		if ($newDevice) {
			// The keys belong to the old device
			$this->cryptoService->wipe($account);
		}
		$account->setAccessToken($this->crypto->encrypt($login->accessToken));
		$account->setDeviceId($login->deviceId);
		$account->setStatus(Account::STATUS_ACTIVE);
		$account->setLastError(null);
		$account = $this->mapper->update($account);
		$this->notificationManager->markProcessed($this->getReloginNotification($account));
		$this->connectionCache->set((string)$account->getId(), 1, self::CONNECTION_CHECK_TTL);
		if ($newDevice) {
			$this->cryptoService->initDevice($account, $client->withAccessToken($login->accessToken));
		}
		$this->queueSync($account);
		return $account;
	}

	/**
	 * Ask the homeserver whether the access token is still valid and mark the
	 * account when it is not. The result is reused for CONNECTION_CHECK_TTL
	 * seconds unless $force is set.
	 *
	 * @return bool Whether the homeserver accepted the access token
	 */
	public function checkConnection(Account $account, bool $force = false): bool {
		if ($account->getStatus() !== Account::STATUS_ACTIVE) {
			return false;
		}

		$cacheKey = (string)$account->getId();
		if (!$force) {
			$cached = $this->connectionCache->get($cacheKey);
			if ($cached !== null) {
				return (bool)$cached;
			}
		}

		try {
			$userId = $this->getClient($account, 10)->whoami();
			if ($userId !== $account->getMxid()) {
				// The details are for the administrator, the user only needs to log in again
				$this->logger->warning('Matrix access token of ' . $account->getMxid() . ' belongs to ' . ($userId !== '' ? $userId : 'no user') . ', a new login is needed');
				$this->markTokenInvalid($account, 'The access token is not valid for this Matrix account');
				return false;
			}
			$connected = true;
		} catch (UnknownTokenException $e) {
			$this->markTokenInvalid($account, $e->getMessage());
			return false;
		} catch (\Exception $e) {
			$this->logger->info('Could not check the Matrix access token of ' . $account->getMxid(), ['exception' => $e]);
			$connected = false;
		}

		$this->connectionCache->set($cacheKey, $connected ? 1 : 0, self::CONNECTION_CHECK_TTL);
		return $connected;
	}

	/**
	 * Stop using the access token and ask the user to log in again
	 */
	public function markTokenInvalid(Account $account, string $reason): Account {
		$account->setStatus(Account::STATUS_TOKEN_INVALID);
		$account->setLastError($reason);
		$account->setAccessToken('');
		$account = $this->mapper->update($account);
		$this->connectionCache->remove((string)$account->getId());

		$notification = $this->getReloginNotification($account);
		$notification->setDateTime($this->timeFactory->getDateTime());
		$this->notificationManager->notify($notification);
		return $account;
	}

	/**
	 * Log the device out on the homeserver (best effort), remove the user from
	 * the mirrored Matrix rooms and forget the account
	 */
	public function unlink(Account $account): void {
		if ($account->getAccessToken() !== '') {
			try {
				$this->getClient($account, 10)->logout();
			} catch (\Exception $e) {
				$this->logger->info('Matrix logout during unlink failed for ' . $account->getMxid(), ['exception' => $e]);
			}
		}
		$this->notificationManager->markProcessed($this->getReloginNotification($account));
		$this->roomSyncService->removeAccount($account);
		$this->cryptoService->wipe($account);
		$this->mapper->delete($account);
	}

	/**
	 * @return int Number of unlinked accounts
	 */
	public function unlinkAllOnHomeserver(string $homeserverId): int {
		$count = 0;
		while ($accounts = $this->mapper->getByHomeserver($homeserverId, 1000)) {
			foreach ($accounts as $account) {
				$this->unlink($account);
				$count++;
			}
		}
		return $count;
	}

	public function unlinkUser(string $userId): void {
		$account = $this->getForUser($userId);
		if ($account !== null) {
			$this->unlink($account);
		}
	}

	/**
	 * Client authenticated with the access token of the account
	 *
	 * @throws DoesNotExistException when the homeserver was removed
	 */
	public function getClient(Account $account, int $timeout = 30): Client {
		$homeserver = $this->homeserverMapper->getById($account->getHomeserverId());
		return $this->clientFactory->forHomeserver($homeserver, $this->crypto->decrypt($account->getAccessToken()), $timeout);
	}

	/**
	 * @throws \InvalidArgumentException 'homeserver'
	 */
	private function getEnabledHomeserver(string $homeserverId): Homeserver {
		try {
			$homeserver = $this->homeserverMapper->getById($homeserverId);
		} catch (DoesNotExistException) {
			throw new \InvalidArgumentException('homeserver');
		}
		if (!$homeserver->getEnabled()) {
			throw new \InvalidArgumentException('homeserver');
		}
		return $homeserver;
	}

	private function getDeviceName(): string {
		return 'Nextcloud Talk (' . $this->defaults->getName() . ')';
	}

	private function getReloginNotification(Account $account): INotification {
		return $this->notificationManager->createNotification()
			->setApp('spreed')
			->setUser($account->getUserId())
			->setObject('matrix_account', (string)$account->getId())
			->setSubject('matrix_relogin', ['mxid' => $account->getMxid()]);
	}
}
