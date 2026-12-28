<?php

/**
 * SPDX-FileCopyrightText: 2026 Nextcloud GmbH and Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace GuzzleHttp\Psr7;

use Psr\Http\Message\UriInterface;

class Uri implements UriInterface {
	/** @throws \InvalidArgumentException */
	public function __construct(string $uri = '') {
	}
}
