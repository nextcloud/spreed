<?php

/**
 * SPDX-FileCopyrightText: 2027 Nextcloud GmbH and Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OC {
	abstract class Image implements \OCP\IImage {
		public function __construct() {
		}

		public function valid(): bool {
		}

		public function mimeType(): ?string {
		}

		public function width(): int {
		}

		public function height(): int {
		}

		public function data(): ?string {
		}

		public function fixOrientation(): bool {
		}

		public function loadFromData(string $str): \GdImage|false {
		}

		public function readExif(string $data): void {
		}
	}

	class NotSquareException extends \Exception {
	}
}
