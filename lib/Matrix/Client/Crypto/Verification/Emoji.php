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
 * Source: https://github.com/matrix-org/matrix-spec/blob/release/v1.17/data-definitions/sas-emoji.json
 * see REUSE.toml
 */
final class Emoji {
	/** Some Nextcloud language codes differ from Matrix language codes */
	private const array LANGUAGE_CODE_TRANSLATIONS = [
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
	 * Names of the emoji in the given user language. If there is no translation
	 * for the user language, the instance language is tried. English is used as
	 * fallback if there is also no translation available.
	 *
	 * @param list<array{number: int, emoji: string, name: string}> $emoji As returned by {@see self::fromSasBytes()}
	 * @param string $userLanguage Nextcloud language code, like de, de_DE or pt_BR
	 * @param string $instanceLanguage Nextcloud language code like de, fr, to try when there is no emoji translation for $userLanguage
	 * @return list<array{emoji: string, name: string}>
	 */
	public static function translate(array $emoji, string $userLanguage, string $instanceLanguage): array {
		$table = self::table();
		$targetLanguageCode = null;
		// order: first the user language codes are tried, at the end the instance language code
		foreach ([$userLanguage, $instanceLanguage] as $language) {
			$base = explode('_', $language)[0];
			if ($base === 'en') { // en is the hardcoded default in the matrix spec
				break;
			}
			// order: if neither user nor instance language matches, the default english name will be used (can be mixed)
			foreach ([$language, self::LANGUAGE_CODE_TRANSLATIONS[$language] ?? null, $base] as $code) {
				if ($code !== null && $code !== '' && array_key_exists($code, $table[0]['translated_descriptions'] ?? [])) {
					$targetLanguageCode = $code;
					break 2;
				}
			}
		}

		return array_map(static function (array $item) use ($table, $targetLanguageCode): array {
			$entry = $table[$item['number']] ?? throw new \InvalidArgumentException('Unknown SAS emoji ' . $item['number']);
			$translation = $targetLanguageCode !== null ? ($entry['translated_descriptions'][$targetLanguageCode] ?? '') : '';
			return ['emoji' => $item['emoji'],
				'name' => $translation !== '' ? $translation : $entry['description']];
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
