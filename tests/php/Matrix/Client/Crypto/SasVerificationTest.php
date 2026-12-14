<?php

declare(strict_types=1);
/**
 * SPDX-FileCopyrightText: 2026 Nextcloud GmbH and Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\Talk\Tests\php\Matrix\Client\Crypto;

use OCA\Talk\Matrix\Client\Crypto\Base64;
use OCA\Talk\Matrix\Client\Crypto\Keys;
use OCA\Talk\Matrix\Client\Crypto\Verification\Emoji;
use OCA\Talk\Matrix\Client\Crypto\Verification\Sas;
use OCA\Talk\Matrix\Client\Crypto\Verification\SasVerification;
use OCA\Talk\Matrix\Client\Util\Canonical;
use PHPUnit\Framework\Attributes\DataProvider;
use Test\TestCase;

class SasVerificationTest extends TestCase {
	public function testEmojiDerivation(): void {
		// 6 bytes are 7 six-bit indices: 0b000000 000001 000010 000011 000100 000101 000110
		$emoji = Emoji::fromSasBytes("\x00\x10\x83\x10\x51\x87");
		self::assertSame(['Dog', 'Cat', 'Lion', 'Horse', 'Unicorn', 'Pig', 'Elephant'], array_column($emoji, 'name'));
		self::assertSame([0, 1, 2, 3, 4, 5, 6], array_column($emoji, 'number'));
		self::assertSame('🐶', $emoji[0]['emoji']);
	}

	public function testEmojiTableOfTheSpecification(): void {
		$table = Emoji::table();
		self::assertCount(64, $table);
		self::assertSame(range(0, 63), array_column($table, 'number'), 'Positions are the numbers');
		self::assertSame(['🐶', 'Dog'], [$table[0]['emoji'], $table[0]['description']]);
		self::assertSame(['📌', 'Pin'], [$table[63]['emoji'], $table[63]['description']]);
	}

	public static function dataEmojiName(): array {
		return [
			'exact' => ['de', 'Hund'],
			'exact with region' => ['pt_BR', 'Cachorro'],
			'region falls back to the language' => ['de_DE', 'Hund'],
			'Portugal' => ['pt_PT', 'Cão'],
			'Norwegian' => ['nb', 'Hund'],
			'simplified Chinese' => ['zh_CN', '狗'],
			'traditional Chinese' => ['zh_TW', '狗'],
			'missing translation' => ['szl', 'Dog'],
			'unknown language' => ['xx', 'Dog'],
			'variant without match' => ['sr@latin', 'Dog'],
			'English' => ['en_GB', 'Dog'],
			'empty' => ['', 'Dog'],
		];
	}

	#[DataProvider('dataEmojiName')]
	public function testEmojiName(string $language, string $expected): void {
		self::assertSame([['emoji' => '🐶', 'name' => $expected]], Emoji::translate([['number' => 0, 'emoji' => '🐶', 'name' => 'Dog']], $language, 'en'));
	}

	public static function dataEmojiNameWithInstanceLanguage(): array {
		return [
			'instance language when the user language has no column' => ['xx', 'de', 0, 'Hund'],
			'English user stays English' => ['en', 'de', 0, 'Dog'],
			'user language without region before instance language' => ['de_DE', 'fr', 0, 'Hund'],
			'instance language with Matrix code' => ['xx', 'zh_CN', 0, '狗'],
			'instance language Norwegian' => ['xx', 'nb', 0, 'Hund'],
			'existing empty column of the user language' => ['szl', 'de', 0, 'Dog'],
			'gap in the column of the user language' => ['si', 'de', 4, 'Unicorn'],
			'neither language has a column' => ['xx', 'yy', 0, 'Dog'],
		];
	}

	#[DataProvider('dataEmojiNameWithInstanceLanguage')]
	public function testEmojiNameWithInstanceLanguage(string $userLanguage, string $instanceLanguage, int $number, string $expected): void {
		self::assertSame($expected, Emoji::translate([['number' => $number, 'emoji' => '', 'name' => '']], $userLanguage, $instanceLanguage)[0]['name']);
	}

	public function testEmojiNamesOfTheSas(): void {
		$emoji = Emoji::fromSasBytes("\x00\x10\x83\x10\x51\x87");
		self::assertSame(['Hund', 'Katze', 'Löwe', 'Pferd', 'Einhorn', 'Schwein', 'Elefant'], array_column(Emoji::translate($emoji, 'de', 'en'), 'name'));
		self::assertSame(array_column($emoji, 'emoji'), array_column(Emoji::translate($emoji, 'de', 'en'), 'emoji'));
	}

	public function testUnknownEmojiName(): void {
		$this->expectException(\InvalidArgumentException::class);
		Emoji::translate([['number' => 64, 'emoji' => '?', 'name' => '?']], 'de', 'en');
	}

	public function testFullFlowBetweenTwoDevices(): void {
		$user = '@alice:hs';
		$keyA = Base64::encode(Keys::ed25519KeyPair()['public']);
		$keyB = Base64::encode(Keys::ed25519KeyPair()['public']);
		$lookup = static fn (string $device) => $device === 'DEVA' ? $keyA : ($device === 'DEVB' ? $keyB : null);

		// A (Talk) requests; B is the existing client
		$a = SasVerification::request('txn1', $user, 'DEVA', $keyA, 1000);
		[$request] = $a->takeOutgoing();
		self::assertSame('m.key.verification.request', $request['type']);

		// B answers ready; A starts; B accepts; keys are exchanged
		$b = new SasVerification('txn1', $user, 'DEVB', $keyB, 1000);
		$b->state = SasVerification::STATE_READY; // B side after sending ready
		$a->handle('m.key.verification.ready', ['from_device' => 'DEVB', 'methods' => ['m.sas.v1'], 'transaction_id' => 'txn1'], $lookup);
		[$start] = $a->takeOutgoing();
		self::assertSame('m.key.verification.start', $start['type']);
		self::assertSame(SasVerification::STATE_STARTED, $a->state);

		$b->handle('m.key.verification.start', $start['content'], $lookup);
		[$accept] = $b->takeOutgoing();
		self::assertSame('m.key.verification.accept', $accept['type']);
		self::assertSame('hkdf-hmac-sha256.v2', $accept['content']['message_authentication_code']);

		$a->handle('m.key.verification.accept', $accept['content'], $lookup);
		[$keyFromA] = $a->takeOutgoing();
		self::assertSame('m.key.verification.key', $keyFromA['type']);
		$b->handle('m.key.verification.key', $keyFromA['content'], $lookup);
		[$keyFromB] = $b->takeOutgoing();
		self::assertSame('m.key.verification.key', $keyFromB['type']);
		$a->handle('m.key.verification.key', $keyFromB['content'], $lookup);

		self::assertSame(SasVerification::STATE_KEYS_EXCHANGED, $a->state);
		self::assertSame(SasVerification::STATE_KEYS_EXCHANGED, $b->state);
		self::assertSame($a->emoji(), $b->emoji(), 'Both sides show the same emoji');
		self::assertCount(7, $a->emoji());

		// Both users confirm; MACs cross; done
		$a->confirm();
		[$macA] = $a->takeOutgoing();
		self::assertSame('m.key.verification.mac', $macA['type']);
		$b->handle('m.key.verification.mac', $macA['content'], $lookup);
		self::assertSame(SasVerification::STATE_KEYS_EXCHANGED, $b->state, 'B waits for the confirmation of its user');
		$b->confirm();
		$outB = $b->takeOutgoing();
		self::assertSame(['m.key.verification.mac', 'm.key.verification.done'], array_column($outB, 'type'));
		self::assertSame(SasVerification::STATE_DONE, $b->state);
		$a->handle('m.key.verification.mac', $outB[0]['content'], $lookup);
		self::assertSame(SasVerification::STATE_DONE, $a->state);
		self::assertSame(['m.key.verification.done'], array_column($a->takeOutgoing(), 'type'));
		self::assertSame($keyB, $a->getTheirEd25519());

		self::assertSame(SasVerification::STATE_DONE, SasVerification::unpickle($a->pickle())->state);
	}

	/**
	 * Device B also includes the master key in its MAC, like Element does
	 *
	 * @return array{0: SasVerification, 1: array<string, mixed>} Device A and the MAC of B
	 */
	private static function macWithMasterKey(string $masterKey, string $macOfMasterKey): array {
		$keyA = Base64::encode(Keys::ed25519KeyPair()['public']);
		$keyB = Base64::encode(Keys::ed25519KeyPair()['public']);
		[$a, $b] = self::exchangeKeys($keyA, $keyB, static fn (string $device): ?string => $device === 'DEVB' ? $keyB : null);
		$a->confirm();
		$a->takeOutgoing();
		$b->confirm();
		$mac = $b->takeOutgoing()[0]['content'];

		$sas = self::invokePrivate($b, 'sas');
		$masterKeyId = 'ed25519:' . $masterKey;
		$mac['mac'][$masterKeyId] = $sas->mac($macOfMasterKey, '@alice:hs', 'DEVB', '@alice:hs', 'DEVA', 't', $masterKeyId);
		$keyIds = array_keys($mac['mac']);
		sort($keyIds);
		$mac['keys'] = $sas->mac(implode(',', $keyIds), '@alice:hs', 'DEVB', '@alice:hs', 'DEVA', 't', 'KEY_IDS');
		return [$a, $mac];
	}

	public function testMasterKeyInTheMacIsVerified(): void {
		$masterKey = Base64::encode(Keys::ed25519KeyPair()['public']);
		[$a, $mac] = self::macWithMasterKey($masterKey, $masterKey);
		self::assertSame([], $a->getVerifiedKeys(), 'Nothing before the verification is done');

		$a->handle('m.key.verification.mac', $mac, static fn (): ?string => null);

		self::assertSame(SasVerification::STATE_DONE, $a->state);
		self::assertSame([$masterKey], $a->getVerifiedKeys());
		self::assertSame([$masterKey], SasVerification::unpickle($a->pickle())->getVerifiedKeys());
	}

	public function testMasterKeyWithWrongMacCancels(): void {
		$masterKey = Base64::encode(Keys::ed25519KeyPair()['public']);
		[$a, $mac] = self::macWithMasterKey($masterKey, Base64::encode(Keys::ed25519KeyPair()['public']));

		$a->handle('m.key.verification.mac', $mac, static fn (): ?string => null);

		self::assertSame(SasVerification::STATE_CANCELLED, $a->state);
		self::assertSame([], $a->getVerifiedKeys());
	}

	public function testTamperedMacCancels(): void {
		$user = '@alice:hs';
		$keyA = Base64::encode(Keys::ed25519KeyPair()['public']);
		$keyB = Base64::encode(Keys::ed25519KeyPair()['public']);
		$lookup = static fn (string $device) => $device === 'DEVA' ? $keyA : $keyB;
		$a = SasVerification::request('t', $user, 'DEVA', $keyA, 1);
		$a->takeOutgoing();
		$b = new SasVerification('t', $user, 'DEVB', $keyB, 1);
		$b->state = SasVerification::STATE_READY;
		$a->handle('m.key.verification.ready', ['from_device' => 'DEVB', 'methods' => ['m.sas.v1']], $lookup);
		$b->handle('m.key.verification.start', $a->takeOutgoing()[0]['content'], $lookup);
		$a->handle('m.key.verification.accept', $b->takeOutgoing()[0]['content'], $lookup);
		$b->handle('m.key.verification.key', $a->takeOutgoing()[0]['content'], $lookup);
		$a->handle('m.key.verification.key', $b->takeOutgoing()[0]['content'], $lookup);
		$a->confirm();
		$mac = $a->takeOutgoing()[0]['content'];
		$mac['keys'] = 'AAAA';
		$b->handle('m.key.verification.mac', $mac, $lookup);
		self::assertSame(SasVerification::STATE_CANCELLED, $b->state);
		self::assertSame('m.key.verification.cancel', $b->takeOutgoing()[0]['type']);
	}

	/**
	 * Both devices run until the keys are exchanged
	 *
	 * @param \Closure(string): ?string $lookupOfA
	 * @return array{0: SasVerification, 1: SasVerification}
	 */
	private static function exchangeKeys(string $keyA, string $keyB, \Closure $lookupOfA, ?\Closure $tamperKeyOfB = null): array {
		$lookupOfB = static fn (string $device): ?string => $device === 'DEVA' ? $keyA : null;
		$a = SasVerification::request('t', '@alice:hs', 'DEVA', $keyA, 1);
		$a->takeOutgoing();
		$b = new SasVerification('t', '@alice:hs', 'DEVB', $keyB, 1);
		$b->state = SasVerification::STATE_READY;
		$a->handle('m.key.verification.ready', ['from_device' => 'DEVB', 'methods' => ['m.sas.v1']], $lookupOfA);
		$b->handle('m.key.verification.start', $a->takeOutgoing()[0]['content'], $lookupOfB);
		$a->handle('m.key.verification.accept', $b->takeOutgoing()[0]['content'], $lookupOfA);
		$b->handle('m.key.verification.key', $a->takeOutgoing()[0]['content'], $lookupOfB);
		$keyOfB = $b->takeOutgoing()[0]['content'];
		$a->handle('m.key.verification.key', $tamperKeyOfB !== null ? $tamperKeyOfB($keyOfB) : $keyOfB, $lookupOfA);
		return [$a, $b];
	}

	public function testCommitmentHashesTheStartAsSent(): void {
		$keyA = Base64::encode(Keys::ed25519KeyPair()['public']);
		$keyB = Base64::encode(Keys::ed25519KeyPair()['public']);
		$lookup = static fn (string $device) => $device === 'DEVA' ? $keyA : ($device === 'DEVB' ? $keyB : null);
		$a = SasVerification::request('txn1', '@alice:hs', 'DEVA', $keyA, 1000);
		$a->takeOutgoing();
		$a->handle('m.key.verification.ready', ['from_device' => 'DEVB', 'methods' => ['m.sas.v1'], 'transaction_id' => 'txn1'], $lookup);
		// Another client adds a field the arrays cannot keep apart from an empty map
		$content = $a->takeOutgoing()[0]['content'] + ['org.example.extra' => []];
		$canonical = Canonical::encode(json_decode(json_encode($content, JSON_THROW_ON_ERROR), false, 512, JSON_THROW_ON_ERROR));
		self::assertStringContainsString('"org.example.extra":[]', $canonical);

		$b = new SasVerification('txn1', '@alice:hs', 'DEVB', $keyB, 1000);
		$b->state = SasVerification::STATE_READY;
		$b->handle('m.key.verification.start', $content, $lookup, $canonical);
		$commitment = $b->takeOutgoing()[0]['content']['commitment'];
		$a->handle('m.key.verification.accept', ['transaction_id' => 'txn1', 'key_agreement_protocol' => 'curve25519-hkdf-sha256', 'hash' => 'sha256', 'message_authentication_code' => 'hkdf-hmac-sha256.v2', 'short_authentication_string' => ['emoji'], 'commitment' => 'x'], $lookup);
		$b->handle('m.key.verification.key', $a->takeOutgoing()[0]['content'], $lookup);
		$publicKeyOfB = $b->takeOutgoing()[0]['content']['key'];

		self::assertSame(Sas::commitment($publicKeyOfB, $canonical), $commitment);
		self::assertNotSame(Sas::commitment($publicKeyOfB, Canonical::encode($content)), $commitment);
	}

	public function testKeyNotMatchingTheCommitmentCancels(): void {
		$keyA = Base64::encode(Keys::ed25519KeyPair()['public']);
		$keyB = Base64::encode(Keys::ed25519KeyPair()['public']);
		[$a] = self::exchangeKeys($keyA, $keyB, static fn (): string => $keyB, static fn (array $content): array => ['key' => Base64::encode(Keys::curve25519KeyPair()['public'])] + $content);

		self::assertSame(SasVerification::STATE_CANCELLED, $a->state);
		self::assertSame('m.mismatched_commitment', $a->takeOutgoing()[0]['content']['code']);
	}

	public function testOtherDeviceWithDifferentKeyCancels(): void {
		$keyA = Base64::encode(Keys::ed25519KeyPair()['public']);
		$keyB = Base64::encode(Keys::ed25519KeyPair()['public']);
		// The homeserver published another key for the device than the one it verifies with
		[$a, $b] = self::exchangeKeys($keyA, $keyB, static fn (): string => Base64::encode(Keys::ed25519KeyPair()['public']));
		$b->confirm();

		$a->handle('m.key.verification.mac', $b->takeOutgoing()[0]['content'], static fn (): ?string => null);

		self::assertSame(SasVerification::STATE_CANCELLED, $a->state);
	}

	public function testMismatchingEmojiCancels(): void {
		$keyA = Base64::encode(Keys::ed25519KeyPair()['public']);
		$keyB = Base64::encode(Keys::ed25519KeyPair()['public']);
		[$a] = self::exchangeKeys($keyA, $keyB, static fn (): string => $keyB);

		$a->reject();

		self::assertSame(SasVerification::STATE_CANCELLED, $a->state);
		self::assertSame('m.mismatched_sas', $a->takeOutgoing()[0]['content']['code']);
		self::assertSame(SasVerification::STATE_CANCELLED, SasVerification::unpickle($a->pickle())->state);
	}
}
