<?php

/**
 * SPDX-FileCopyrightText: 2027 Nextcloud GmbH and Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OC\Authentication\Token {

	use OCP\Authentication\Token\IToken;

	interface IProvider {
		public function generateToken(string $token,
			string $uid,
			string $loginName,
			?string $password,
			string $name,
			int $type = IToken::TEMPORARY_TOKEN,
			int $remember = IToken::DO_NOT_REMEMBER,
			?array $scope = null,
			?int $expires = null,
		): IToken;

		public function invalidateTokenById(string $uid, int $id);

		/**
		 * @return IToken[]
		 */
		public function getTokenByUser(string $uid): array;
	}
}
