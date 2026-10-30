<?php

declare(strict_types=1);
/**
 * SPDX-FileCopyrightText: 2026 Nextcloud GmbH and Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\Talk\Import;

use OCA\Talk\Participant;

/**
 * A participant the importer manages. Unset state fields (null) keep Talk's
 * defaults for a new participant and the current value for an existing one.
 * Archived, muted and favorite are applied again only when their value differs
 * from the last call, so changes the person made in Talk stay.
 */
final class ImportParticipant {
	public readonly ?\DateTimeImmutable $historySince;

	/**
	 * @param Participant::OWNER|Participant::MODERATOR|Participant::USER|int $participantType validated by the importer
	 * @param ?\DateTimeImmutable $historySince first message time the person may read, null or a time before 1970 for the whole history
	 * @param ?bool $archived the conversation is archived (hidden) for the person
	 * @param ?bool $muted notifications of the conversation are off ({@see Participant::NOTIFY_NEVER})
	 * @param ?bool $favorite the conversation is a favorite (pinned)
	 * @param ?\DateTimeImmutable $lastRead messages up to this time count as read, unless the person has read further in Talk; null: everything imported is read
	 */
	public function __construct(
		public readonly string $userId,
		public readonly int $participantType = Participant::USER,
		?\DateTimeImmutable $historySince = null,
		public readonly ?bool $archived = null,
		public readonly ?bool $muted = null,
		public readonly ?bool $favorite = null,
		public readonly ?\DateTimeImmutable $lastRead = null,
	) {
		$this->historySince = $historySince?->getTimestamp() > 0 ? $historySince : null;
	}
}
