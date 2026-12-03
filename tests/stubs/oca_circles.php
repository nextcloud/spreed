<?php

/**
 * SPDX-FileCopyrightText: 2023 Nextcloud GmbH and Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\Circles\Events {

	use OCA\Circles\Model\Circle;
	use OCA\Circles\Model\Member;
	use OCP\EventDispatcher\Event;

	class AddingCircleMemberEvent extends Event {
		public function getCircle(): Circle {
		}
		public function getMember(): Member {
		}
	}

	class CircleGenericEvent extends Event {
		public const LEVEL = 6;
	}

	class EditingCircleMemberEvent extends CircleGenericEvent {
		public function getCircle(): Circle {
		}
		public function getMember(): Member {
		}
		public function getType(): int {
		}
		public function getLevel(): int {
		}
	}

	class ChangingCircleOwnerEvent extends CircleGenericEvent {
		public function getCircle(): Circle {
		}
		public function getPreviousOwner(): Member {
		}
		public function getNewOwner(): Member {
		}
	}

	class CircleDestroyedEvent extends Event {
		public function getCircle(): Circle {
		}
	}

	class RemovingCircleMemberEvent extends Event {
		public function getCircle(): Circle {
		}
		public function getMember(): Member {
		}
	}
}
