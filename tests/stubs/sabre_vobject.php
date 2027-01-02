<?php

/**
 * SPDX-FileCopyrightText: 2027 Nextcloud GmbH and Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace Sabre\VObject {
	class ParseException extends \Exception {
	}

	class Reader {
		/**
		 * @param string|resource $data
		 * @param int $options
		 * @param string $charset
		 */
		public static function read($data, $options = 0, $charset = 'UTF-8') {
		}
	}
}

namespace Sabre\VObject\Property\ICalendar {
	class DateTime {
		/**
		 * @return \DateTimeImmutable
		 */
		public function getDateTime(?\DateTimeZone $timeZone = null) {
		}
	}

	class Date extends DateTime {
	}
}
