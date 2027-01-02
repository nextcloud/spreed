<?php

declare(strict_types=1);
/**
 * SPDX-FileCopyrightText: 2026 Nextcloud GmbH and Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\Talk\Matrix\Client\Util;

/**
 * Canonical JSON as defined in the Matrix specification appendices:
 * keys sorted lexicographically by code point, no insignificant whitespace,
 * shortest float representation, no escaping of non-ASCII characters.
 *
 * Arrays lose whether an empty value or one with the keys 0..n was a list or
 * a map: they are encoded as a map when empty and as a list otherwise, which
 * fits the JSON Talk signs itself. Signed JSON of others is decoded as
 * objects, a \stdClass is always encoded as a map and the arrays within it
 * as lists, as json_decode() returns them for lists only. Its fields are
 * read through {@see self::toArray()} and {@see self::objects()}.
 * Handling it the same way as Matrix does is important to guarantee signature
 * validations.
 */
final class Canonical {
	private const JSON_FLAGS = JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_LINE_TERMINATORS | JSON_PRESERVE_ZERO_FRACTION | JSON_THROW_ON_ERROR;

	/**
	 * Put in front of property names starting with NUL, which PHP objects
	 * cannot have, and of those starting with itself, so it can be removed
	 * again without guessing
	 */
	private const string BYTE_STUFFING_PREFIX = "\x01";

	/**
	 * @throws \JsonException
	 */
	public static function encode(mixed $value): string {
		return self::write($value, false);
	}

	/**
	 * Decode JSON with objects kept as objects
	 *
	 * Property names starting with NUL or {@see self::BYTE_STUFFING_PREFIX} get the
	 * byte stuffing prefix in front; {@see self::encode()}, {@see self::toArray()},
	 * and {@see self::objects()} remove it, so signatures over such content stay
	 * valid. Read properties of the decoded objects only through them.
	 *
	 * @throws \JsonException
	 */
	public static function decodeObjects(string $json): mixed {
		// Both can only appear escaped, JSON does not allow raw control characters
		if (str_contains($json, '"\u0000') || str_contains($json, '"\u0001')) {
			// Every string is matched in order, so a quote inside a string never starts one
			// Regex: group all quoted strings from starting to closing " symbol: "(?:...")
			// Regex: ignore all quotes and backslashes inside the quotes: [^"\\\\]
			// Regex: match escaped values: \\\\. - double backslashes are necessary for PHP -> PCRE
			// Regex: check if a colon follows: the : before )?/s
			// JSON key / values are separated by colons. If a colon follows, the string
			// inside the "" quotes is a field name and needs to be checked whether it has
			// NULL values at the beginning, as these would be invalid PHP object fields.
			// Values starting with NULL get byte stuffing in front, JSON methods would already fail
			$json = preg_replace_callback('/"(?:[^"\\\\]|\\\\.)*+"(\s*:)?/s', static function (array $match): string {
				$isName = ($match[1] ?? '') !== '';
				$startsWithPrefixed = str_starts_with($match[0], '"\u0000') || str_starts_with($match[0], '"\u0001');
				return $isName && $startsWithPrefixed ? '"\u0001' . mb_substr($match[0], 1) : $match[0];
			}, $json) ?? throw new \JsonException('Property names could not be prepared: ' . preg_last_error_msg());
		}
		return json_decode($json, false, 512, JSON_THROW_ON_ERROR);
	}

	/**
	 * Fields of a JSON object as an array, for reading
	 *
	 * @return array<array-key, mixed>
	 */
	public static function toArray(array|\stdClass $value): array {
		if (is_array($value)) {
			return $value;
		}
		$array = [];
		$objects = get_object_vars($value);
		foreach ($objects as $name => $field) {
			$array[self::name($name)] = self::fieldToArray($field);
		}
		return $array;
	}

	/**
	 * Fields of a JSON object that are objects themselves, indexed by field name
	 *
	 * @return array<string, \stdClass>
	 */
	public static function objects(mixed $value): array {
		$objects = [];
		if ($value instanceof \stdClass) {
			$values = get_object_vars($value);
			foreach ($values as $name => $field) {
				if ($field instanceof \stdClass) {
					$objects[self::name($name)] = $field;
				}
			}
		}
		return $objects;
	}

	/** Property name as sent, without the prefix of {@see self::decodeObjects()} */
	private static function name(int|string $name): string {
		$name = (string)$name;
		return str_starts_with($name, self::BYTE_STUFFING_PREFIX) ? mb_substr($name, mb_strlen(self::BYTE_STUFFING_PREFIX)) : $name;
	}

	private static function fieldToArray(mixed $field): mixed {
		if ($field instanceof \stdClass) {
			return self::toArray($field);
		}
		if (is_array($field)) {
			return array_map(self::fieldToArray(...), $field);
		}
		return $field;
	}

	/**
	 * @param bool $decodedAsObject Whether the value is part of JSON decoded as objects, then arrays are lists
	 * @throws \JsonException
	 */
	private static function write(mixed $value, bool $decodedAsObject): string {
		if ($value instanceof \JsonSerializable) {
			$value = $value->jsonSerialize();
		}
		if ($value instanceof \stdClass) {
			$properties = [];
			$values = get_object_vars($value);
			foreach ($values as $name => $field) {
				$properties[self::name($name)] = $field;
			}
			return self::writeMap($properties, true);
		}
		if ($decodedAsObject && is_array($value)) {
			return '['
				. implode(',', array_map(static fn (mixed $item): string => self::write($item, true), array_values($value)))
				. ']';
		}
		if (is_array($value)) {
			if ($value === []) {
				// PHP cannot tell an empty list from an empty map; empty maps dominate in signed content
				return '{}';
			}
			if (array_is_list($value)) {
				return '['
					. implode(',', array_map(static fn (mixed $item): string => self::write($item, false), $value))
					. ']';
			}
			return self::writeMap($value, false);
		}
		if (is_float($value) && floor($value) === $value && abs($value) < PHP_INT_MAX) {
			// Matrix canonical JSON forbids floats in signed content; integral floats are emitted as ints
			$value = (int)$value;
		}
		return json_encode($value, self::JSON_FLAGS);
	}

	/**
	 * @param array<array-key, mixed> $map
	 * @throws \JsonException
	 */
	private static function writeMap(array $map, bool $decodedAsObject): string {
		ksort($map, SORT_STRING);
		$members = [];
		foreach ($map as $name => $field) {
			$members[] = json_encode((string)$name, self::JSON_FLAGS)
				. ':'
				. self::write($field, $decodedAsObject);
		}
		return '{'
			. implode(',', $members)
			. '}';
	}
}
