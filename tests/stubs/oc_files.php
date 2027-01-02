<?php

/**
 * SPDX-FileCopyrightText: 2027 Nextcloud GmbH and Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OC\Files {
	class Filesystem {
		/**
		 * @param string $path
		 * @param bool $stripTrailingSlash
		 * @param bool $isAbsolutePath
		 * @param bool $keepUnicode
		 * @psalm-taint-escape file
		 * @return string
		 */
		public static function normalizePath($path, $stripTrailingSlash = true, $isAbsolutePath = false, $keepUnicode = false) {
		}
	}
}

namespace OC\Files\Cache {

	use OCP\Files\Cache\ICacheEntry;
	use OCP\Files\IMimeTypeLoader;

	class Cache {
		public static function cacheEntryFromData(array $data, IMimeTypeLoader $mimetypeLoader): ICacheEntry {
		}
	}
}
