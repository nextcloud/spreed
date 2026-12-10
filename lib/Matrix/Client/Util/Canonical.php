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
	/** Stands in for NUL characters while JSON is decoded as objects, random so others cannot send it */
	private static ?string $nul = null;

	/**
	 * @throws \JsonException
	 */
	public static function encode(mixed $value): string {
		return self::restoreNul(json_encode(self::sort($value), JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_LINE_TERMINATORS | JSON_PRESERVE_ZERO_FRACTION | JSON_THROW_ON_ERROR));
	}

	/**
	 * Decode JSON with objects kept as objects
	 *
	 * PHP rejects properties whose name starts with a NUL character, which
	 * arrays accept. Then NUL characters are decoded as a marker, which
	 * {@see self::encode()}, {@see self::toArray()} and {@see self::objects()}
	 * turn back into NUL, so signatures over such content stay valid.
	 *
	 * @throws \JsonException
	 */
	public static function decodeObjects(string $json): mixed {
		try {
			return json_decode($json, false, 512, JSON_THROW_ON_ERROR);
		} catch (\JsonException $e) {
			self::$nul ??= 'nul' . bin2hex(random_bytes(16));
			$replaced = preg_replace('/(?<!\\\\)((?:\\\\\\\\)*)\\\\u0000/', '$1' . self::$nul, $json);
			if ($replaced === null || $replaced === $json) {
				throw $e;
			}
			return json_decode($replaced, false, 512, JSON_THROW_ON_ERROR);
		}
	}

	/**
	 * Fields of a JSON object as an array, for reading
	 *
	 * @return array<array-key, mixed>
	 * @throws \JsonException
	 */
	public static function toArray(array|\stdClass $value): array {
		if (is_array($value)) {
			return $value;
		}
		$decoded = json_decode(self::restoreNul(json_encode($value, JSON_THROW_ON_ERROR)), true, 512, JSON_THROW_ON_ERROR);
		return is_array($decoded) ? $decoded : [];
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
					$objects[self::restoreNul((string)$name, "\0")] = $field;
				}
			}
		}
		return $objects;
	}

	/**
	 * @param string $nul NUL as it should appear, escaped in JSON by default
	 */
	private static function restoreNul(string $value, string $nul = '\u0000'): string {
		return self::$nul !== null ? str_replace(self::$nul, $nul, $value) : $value;
	}

	/**
	 * @param bool $decodedAsObject Whether the value is part of JSON decoded as objects, then arrays are lists
	 */
	private static function sort(mixed $value, bool $decodedAsObject = false): mixed {
		if ($value instanceof \JsonSerializable) {
			$value = $value->jsonSerialize();
		}
		if ($value instanceof \stdClass) {
			// Numeric keys would make the properties a list
			$properties = get_object_vars($value);
			uksort($properties, static fn (int|string $a, int|string $b): int => strcmp(self::restoreNul((string)$a, "\0"), self::restoreNul((string)$b, "\0")));
			$map = new \stdClass();
			foreach ($properties as $k => $v) {
				$map->{$k} = self::sort($v, true);
			}
			return $map;
		}
		if ($decodedAsObject && is_array($value)) {
			return array_map(static fn (mixed $item): mixed => self::sort($item, true), array_values($value));
		}
		if (!is_array($value)) {
			if (is_float($value) && floor($value) === $value && abs($value) < PHP_INT_MAX) {
				// Matrix canonical JSON forbids floats in signed content; integral floats are emitted as ints
				return (int)$value;
			}
			return $value;
		}
		if ($value === []) {
			// PHP cannot tell an empty list from an empty map; empty maps dominate in signed content
			return new \stdClass();
		}
		if (array_is_list($value)) {
			return array_map(self::sort(...), $value);
		}
		ksort($value, SORT_STRING);
		foreach ($value as $k => $v) {
			$value[$k] = self::sort($v);
		}
		return $value;
	}
}
