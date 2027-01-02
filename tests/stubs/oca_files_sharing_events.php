<?php

/**
 * SPDX-FileCopyrightText: 2026 Nextcloud GmbH and Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\Files_Sharing {

	use OCP\Files\Mount\IMountPoint;
	use OCP\Files\Storage\ISharedStorage;
	use OCP\IUser;
	use OCP\Share\IShare;

	abstract class SharedStorage implements ISharedStorage {
	}

	abstract class SharedMount implements IMountPoint {
		public function getShare(): IShare {
		}

		public function getUser(): IUser {
		}

		/**
		 * @return IShare[]
		 */
		public function getGroupedShares(): array {
		}
	}
}

namespace OCA\Files_Sharing\Event {

	use OCA\Files_Sharing\SharedMount;
	use OCP\EventDispatcher\Event;
	use OCP\IUser;
	use OCP\Share\IShare;

	class BeforeTemplateRenderedEvent extends Event {
		public const SCOPE_PUBLIC_SHARE_AUTH = 'publicShareAuth';

		public function getShare(): IShare {
		}

		public function getScope(): ?string {
		}
	}

	class UserShareAccessUpdatedEvent extends Event {
		/**
		 * @param IUser|list<IUser> $users
		 */
		public function __construct(IUser|array $users) {
		}
	}

	class ShareMountedEvent extends Event {
		public function getMount(): SharedMount {
		}
	}
}
