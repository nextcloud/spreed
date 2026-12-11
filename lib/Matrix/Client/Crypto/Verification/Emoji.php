<?php

declare(strict_types=1);
/**
 * SPDX-FileCopyrightText: 2026 Nextcloud GmbH and Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\Talk\Matrix\Client\Crypto\Verification;

/**
 * The 64 SAS emoji with their translated names, from the file of the
 * specification (data-definitions/sas-emoji.json of matrix-spec v1.17)
 * Source: https://raw.githubusercontent.com/matrix-org/matrix-spec/refs/heads/release/v1.17/data-definitions/sas-emoji.json
 */
final class Emoji {
	/** Some Nextcloud language codes differ from Matrix language codes */
	private const LANGUAGE_CODE_TRANSLATIONS = [
		'nb' => 'nb_NO',
		'pt_PT' => 'pt',
		'zh_CN' => 'zh_Hans',
		'zh_HK' => 'zh_Hant',
		'zh_TW' => 'zh_Hant',
	];

	/**
	 * Seven emoji from the first 42 bits of the SAS bytes, with their English names
	 *
	 * @return list<array{number: int, emoji: string, name: string}>
	 */
	public static function fromSasBytes(string $bytes): array {
		if (strlen($bytes) < 6) {
			throw new \InvalidArgumentException('Need at least 6 SAS bytes');
		}
		$bits = '';
		for ($i = 0; $i < 6; $i++) {
			$bits .= str_pad(decbin(ord($bytes[$i])), 8, '0', STR_PAD_LEFT);
		}
		$table = self::table();
		$out = [];
		for ($i = 0; $i < 7; $i++) {
			$entry = $table[(int)bindec(substr($bits, $i * 6, 6))];
			$out[] = ['number' => $entry['number'], 'emoji' => $entry['emoji'], 'name' => $entry['description']];
		}
		return $out;
	}

	/**
	 * Names of the emoji in the language, English where the specification has no translation
	 *
	 * @param list<array{number: int, emoji: string, name: string}> $emoji As returned by {@see self::fromSasBytes()}
	 * @param string $language Nextcloud language code, like de, de_DE or pt_BR
	 * @return list<array{emoji: string, name: string}>
	 */
	public static function translate(array $emoji, string $language): array {
		$table = self::table();
		$codes = array_filter([$language, self::LANGUAGE_CODE_TRANSLATIONS[$language] ?? null, explode('_', $language)[0]], static fn (?string $code): bool => $code !== null && $code !== '');
		return array_map(static function (array $item) use ($table, $codes): array {
			$entry = $table[$item['number']] ?? throw new \InvalidArgumentException('Unknown SAS emoji ' . $item['number']);
			$name = $entry['description'];
			foreach ($codes as $code) {
				$translation = $entry['translated_descriptions'][$code] ?? null;
				if (is_string($translation) && $translation !== '') {
					$name = $translation;
					break;
				}
			}
			return ['emoji' => $item['emoji'], 'name' => $name];
		}, $emoji);
	}

	/**
	 * @return list<array{number: int, emoji: string, description: string, translated_descriptions?: array<string, ?string>}>
	 */
	public static function table(): array {
		/** @var list<array{number: int, emoji: string, description: string, translated_descriptions?: array<string, ?string>}> $table */
		$table = json_decode((string)file_get_contents(__DIR__ . '/sas-emoji.json'), true, 512, JSON_THROW_ON_ERROR);
		return $table;
	}
}
