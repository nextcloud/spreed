<?php

declare(strict_types=1);
/**
 * SPDX-FileCopyrightText: 2026 Nextcloud GmbH and Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\Talk\Tests\php\Controller;

use OCA\Talk\Controller\MatrixAccountController;
use OCA\Talk\Matrix\Client\Client;
use OCA\Talk\Matrix\Client\Crypto\Base64;
use OCA\Talk\Matrix\Client\Crypto\CryptoException;
use OCA\Talk\Matrix\Client\Crypto\Keys;
use OCA\Talk\Matrix\Client\Crypto\Verification\Emoji;
use OCA\Talk\Matrix\Client\Crypto\Verification\SasVerification;
use OCA\Talk\Matrix\Client\Exception\RateLimitedException;
use OCA\Talk\Matrix\Model\Account;
use OCA\Talk\Matrix\Service\AccountService;
use OCA\Talk\Matrix\Service\CryptoService;
use OCA\Talk\Matrix\Service\VerificationService;
use OCA\Talk\Matrix\Sync\RoomSyncService;
use OCA\Talk\Matrix\Sync\SyncService;
use OCP\AppFramework\Http;
use OCP\IUser;
use OCP\IUserSession;
use OCP\L10N\IFactory;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\MockObject\MockObject;
use Test\TestCase;

class MatrixAccountControllerTest extends TestCase {
	private AccountService&MockObject $accountService;
	private CryptoService&MockObject $cryptoService;
	private VerificationService&MockObject $verificationService;
	private SyncService&MockObject $syncService;
	private RoomSyncService&MockObject $roomSyncService;
	private Account $account;
	private MatrixAccountController $controller;

	protected function setUp(): void {
		parent::setUp();
		$user = $this->createMock(IUser::class);
		$user->method('getUID')->willReturn('alice');
		$userSession = $this->createMock(IUserSession::class);
		$userSession->method('getUser')->willReturn($user);
		$this->account = Account::fromRow(['id' => '7', 'user_id' => 'alice', 'mxid' => '@alice:hs', 'status' => Account::STATUS_ACTIVE]);
		$this->accountService = $this->createMock(AccountService::class);
		$this->accountService->method('getForUser')->with('alice')->willReturnCallback(fn (): Account => $this->account);
		$this->accountService->method('getClient')->willReturn($this->createMock(Client::class));
		$this->cryptoService = $this->createMock(CryptoService::class);
		$this->verificationService = $this->createMock(VerificationService::class);
		$this->syncService = $this->createMock(SyncService::class);
		$this->roomSyncService = $this->createMock(RoomSyncService::class);
		$l10nFactory = $this->createMock(IFactory::class);
		$l10nFactory->method('getUserLanguage')->willReturnMap([
			[$user, 'de'],
			[null, 'en'],
		]);

		$arguments = [];
		foreach ((new \ReflectionClass(MatrixAccountController::class))->getConstructor()->getParameters() as $parameter) {
			$arguments[] = match ((string)$parameter->getType()) {
				'string' => 'spreed',
				IUserSession::class => $userSession,
				AccountService::class => $this->accountService,
				CryptoService::class => $this->cryptoService,
				VerificationService::class => $this->verificationService,
				SyncService::class => $this->syncService,
				RoomSyncService::class => $this->roomSyncService,
				IFactory::class => $l10nFactory,
				default => $this->createMock((string)$parameter->getType()),
			};
		}
		$this->controller = new MatrixAccountController(...$arguments);
	}

	public function testStartVerificationWithoutSodium(): void {
		$this->cryptoService->method('isAvailable')->willReturn(false);
		$this->verificationService->expects(self::never())->method('start');

		self::assertSame(['error' => 'unavailable'], $this->controller->startVerification()->getData());
	}

	public function testStartVerificationSyncsWhenThereAreNoKeys(): void {
		$this->cryptoService->method('isAvailable')->willReturn(true);
		$this->cryptoService->method('getSigningKey')->willReturnOnConsecutiveCalls(null, 'key');
		$this->syncService->expects(self::once())->method('syncAccount')->with($this->account);
		$this->verificationService->expects(self::once())
			->method('start')
			->with($this->account, self::anything(), 'key')
			->willReturn(SasVerification::request('txn', '@alice:hs', 'TALK', 'key', 1000));

		self::assertSame(Http::STATUS_CREATED, $this->controller->startVerification()->getStatus());
	}

	public function testStartVerificationWithoutKeysAfterSync(): void {
		$this->cryptoService->method('isAvailable')->willReturn(true);
		$this->cryptoService->method('getSigningKey')->willReturn(null);
		$this->verificationService->expects(self::never())->method('start');

		self::assertSame(['error' => 'keys'], $this->controller->startVerification()->getData());
	}

	public function testStartVerificationOfInactiveAccount(): void {
		$this->account->setStatus(Account::STATUS_TOKEN_INVALID);
		$this->verificationService->expects(self::never())->method('start');

		self::assertSame(Http::STATUS_NOT_FOUND, $this->controller->startVerification()->getStatus());
	}

	public function testStartVerification(): void {
		$this->cryptoService->method('isAvailable')->willReturn(true);
		$this->cryptoService->method('getSigningKey')->willReturn('key');
		$this->syncService->expects(self::never())->method('syncAccount');
		$this->verificationService->expects(self::once())
			->method('start')
			->with($this->account, self::anything(), 'key')
			->willReturn(SasVerification::request('txn', '@alice:hs', 'TALK', 'key', 1000));

		$response = $this->controller->startVerification();

		self::assertSame(Http::STATUS_CREATED, $response->getStatus());
		self::assertSame(['state' => SasVerification::STATE_REQUESTED, 'emoji' => [], 'reason' => null], $response->getData());
	}

	public function testGetRunningVerificationSyncsFirst(): void {
		$verification = SasVerification::request('txn', '@alice:hs', 'TALK', 'key', 1000);
		$this->verificationService->method('get')->willReturn($verification);
		$this->syncService->expects(self::once())->method('syncAccount')->with($this->account);

		self::assertSame(SasVerification::STATE_REQUESTED, $this->controller->getVerification()->getData()['state']);
	}

	public function testGetFinishedVerificationDoesNotSync(): void {
		$verification = SasVerification::request('txn', '@alice:hs', 'TALK', 'key', 1000);
		$verification->cancel('m.user', 'Cancelled by the user');
		$this->verificationService->method('get')->willReturn($verification);
		$this->syncService->expects(self::never())->method('syncAccount');

		self::assertSame(['state' => SasVerification::STATE_CANCELLED, 'emoji' => [], 'reason' => 'Cancelled by the user'], $this->controller->getVerification()->getData());
	}

	public function testVerificationEmojiInTheLanguageOfTheUser(): void {
		$keyA = Base64::encode(Keys::ed25519KeyPair()['public']);
		$keyB = Base64::encode(Keys::ed25519KeyPair()['public']);
		$lookup = static fn (string $device): ?string => $device === 'DEVA' ? $keyA : ($device === 'DEVB' ? $keyB : null);
		$talk = SasVerification::request('t', '@alice:hs', 'DEVA', $keyA, 1);
		$talk->takeOutgoing();
		$other = new SasVerification('t', '@alice:hs', 'DEVB', $keyB, 1);
		$other->state = SasVerification::STATE_READY;
		$talk->handle('m.key.verification.ready', ['from_device' => 'DEVB', 'methods' => ['m.sas.v1']], $lookup);
		$other->handle('m.key.verification.start', $talk->takeOutgoing()[0]['content'], $lookup);
		$talk->handle('m.key.verification.accept', $other->takeOutgoing()[0]['content'], $lookup);
		$other->handle('m.key.verification.key', $talk->takeOutgoing()[0]['content'], $lookup);
		$talk->handle('m.key.verification.key', $other->takeOutgoing()[0]['content'], $lookup);
		self::assertSame(SasVerification::STATE_KEYS_EXCHANGED, $talk->state);
		$this->verificationService->method('get')->willReturn($talk);

		self::assertSame(Emoji::translate($talk->emoji(), 'de', 'en'), $this->controller->getVerification()->getData()['emoji']);
	}

	public function testGetWithoutVerification(): void {
		self::assertSame(Http::STATUS_NOT_FOUND, $this->controller->getVerification()->getStatus());
	}

	public function testConfirmWithoutEmoji(): void {
		$this->verificationService->method('confirm')->willThrowException(new CryptoException('Nothing to confirm'));

		self::assertSame(Http::STATUS_BAD_REQUEST, $this->controller->confirmVerification()->getStatus());
	}

	public static function dataRestoreBackupErrors(): array {
		return [
			'wrong key' => ['recovery-key', Http::STATUS_BAD_REQUEST],
			'no backup' => ['backup', Http::STATUS_NOT_FOUND],
			'no sodium' => ['unavailable', Http::STATUS_BAD_REQUEST],
		];
	}

	#[DataProvider('dataRestoreBackupErrors')]
	public function testRestoreBackupErrors(string $error, int $status): void {
		$this->cryptoService->method('restoreBackup')->willThrowException(new \InvalidArgumentException($error));

		$response = $this->controller->restoreBackup('key');

		self::assertSame($status, $response->getStatus());
		self::assertSame(['error' => $error], $response->getData());
	}

	public function testRestoreBackup(): void {
		$this->cryptoService->method('restoreBackup')->with($this->account, self::anything(), 'key')->willReturn([['!room:hs', 'S1'], ['!room:hs', 'S2']]);
		$this->roomSyncService->expects(self::once())->method('decryptWaitingEvents')->with($this->account, self::anything(), [['!room:hs', 'S1'], ['!room:hs', 'S2']]);

		self::assertSame(['restored' => 2], $this->controller->restoreBackup('key')->getData());
	}

	public function testLinkRateLimited(): void {
		$this->accountService->method('link')->willThrowException(new RateLimitedException('Too Many Requests', Http::STATUS_TOO_MANY_REQUESTS, 'M_LIMIT_EXCEEDED', ['retry_after_ms' => 124500]));

		$response = $this->controller->linkAccount('1', 'alice', 'secret');

		self::assertSame(Http::STATUS_TOO_MANY_REQUESTS, $response->getStatus());
		self::assertSame(['error' => 'ratelimited', 'retryAfter' => 125], $response->getData());
	}

	public function testReloginRateLimitedWithoutRetryAfter(): void {
		$this->accountService->method('relogin')->willThrowException(new RateLimitedException('Too Many Requests', Http::STATUS_TOO_MANY_REQUESTS, 'M_LIMIT_EXCEEDED'));

		$response = $this->controller->reloginAccount('secret');

		self::assertSame(Http::STATUS_TOO_MANY_REQUESTS, $response->getStatus());
		self::assertSame(['error' => 'ratelimited', 'retryAfter' => null], $response->getData());
	}
}
