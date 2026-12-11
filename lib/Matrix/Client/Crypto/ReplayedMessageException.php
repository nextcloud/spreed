<?php

declare(strict_types=1);
/**
 * SPDX-FileCopyrightText: 2026 Nextcloud GmbH and Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\Talk\Matrix\Client\Crypto;

/**
 * The Olm message was decrypted before, for example when a sync batch is delivered again
 */
class ReplayedMessageException extends CryptoException {
}
