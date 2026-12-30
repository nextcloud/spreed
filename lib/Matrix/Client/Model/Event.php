<?php

declare(strict_types=1);
/**
 * SPDX-FileCopyrightText: 2026 Nextcloud GmbH and Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\Talk\Matrix\Client\Model;

/**
 * A room event (timeline or state)
 */
final class Event {
	/**
	 * @param array<string, mixed> $content
	 */
	public function __construct(
		public readonly string $eventId,
		public readonly string $type,
		public readonly string $sender,
		public readonly array $content,
		public readonly ?string $stateKey = null,
		public readonly int $originServerTs = 0,
		/** Event removed by a redaction event */
		public readonly ?string $redacts = null,
		/** Megolm session and message index of a decrypted event */
		public readonly ?string $megolmSession = null,
		public readonly ?int $megolmIndex = null,
		/** Identity key of the device of the Megolm session */
		public readonly ?string $megolmSenderKey = null,
		/** Whether the Megolm session was sent by that device itself */
		public readonly bool $authenticated = false,
		/** Canonical JSON of the content as sent, for hashes over it to guarantee signature validation */
		public readonly ?string $canonicalContent = null,
		/** @var ?array<string, mixed> Content of the state event this one replaced, null when there was none or the homeserver does not tell */
		public readonly ?array $prevContent = null,
		/** Whether the content was removed by a redaction */
		public readonly bool $redacted = false,
	) {
	}

	/**
	 * The event with the type and content of its encrypted payload
	 *
	 * @param array<string, mixed> $content
	 */
	public function withDecryptedContent(string $type, array $content, string $megolmSession, int $megolmIndex, string $megolmSenderKey, bool $authenticated): self {
		// The relation stays unencrypted so servers can aggregate it, a relation inside the encrypted payload is ignored
		unset($content['m.relates_to']);
		if (isset($this->content['m.relates_to'])) {
			$content['m.relates_to'] = $this->content['m.relates_to'];
		}
		return new self($this->eventId, $type, $this->sender, $content, $this->stateKey, $this->originServerTs, $this->redacts, $megolmSession, $megolmIndex, $megolmSenderKey, $authenticated);
	}

	/**
	 * @param array<string, mixed> $raw
	 * @param ?string $canonicalContent Canonical JSON of the content, decoded as object to guarantee signature validation
	 */
	public static function fromArray(array $raw, ?string $canonicalContent = null): self {
		return new self(
			(string)($raw['event_id'] ?? ''),
			(string)($raw['type'] ?? ''),
			(string)($raw['sender'] ?? ''),
			is_array($raw['content'] ?? null) ? $raw['content'] : [],
			array_key_exists('state_key', $raw) ? (string)$raw['state_key'] : null,
			(int)($raw['origin_server_ts'] ?? 0),
			// Since room version 11 the redacted event is in the content instead of the top level
			is_string($raw['redacts'] ?? null) ? $raw['redacts'] : (is_string($raw['content']['redacts'] ?? null) ? $raw['content']['redacts'] : null),
			canonicalContent: $canonicalContent,
			prevContent: is_array($raw['unsigned']['prev_content'] ?? null) ? $raw['unsigned']['prev_content'] : null,
			redacted: isset($raw['unsigned']['redacted_because']),
		);
	}

	/**
	 * The fields {@see self::fromArray()} reads, for an event that is not decrypted
	 *
	 * @return array<string, mixed>
	 */
	public function toArray(): array {
		$raw = [
			'event_id' => $this->eventId,
			'type' => $this->type,
			'sender' => $this->sender,
			'content' => $this->content,
			'origin_server_ts' => $this->originServerTs,
		];
		if ($this->stateKey !== null) {
			$raw['state_key'] = $this->stateKey;
		}
		if ($this->redacts !== null) {
			$raw['redacts'] = $this->redacts;
		}
		if ($this->prevContent !== null) {
			$raw['unsigned']['prev_content'] = $this->prevContent;
		}
		if ($this->redacted) {
			$raw['unsigned']['redacted_because'] = [];
		}
		return $raw;
	}

	public function isState(): bool {
		return $this->stateKey !== null;
	}

	/** @return array<string, mixed> */
	public function getRelation(): array {
		return is_array($this->content['m.relates_to'] ?? null) ? $this->content['m.relates_to'] : [];
	}

	public function getRelationType(): ?string {
		return is_string($this->getRelation()['rel_type'] ?? null) ? $this->getRelation()['rel_type'] : null;
	}

	public function getRelatedEventId(): ?string {
		return is_string($this->getRelation()['event_id'] ?? null) ? $this->getRelation()['event_id'] : null;
	}

	public function getInReplyTo(): ?string {
		$relation = $this->getRelation();
		return is_string($relation['m.in_reply_to']['event_id'] ?? null) ? $relation['m.in_reply_to']['event_id'] : null;
	}

	public function getBody(): string {
		return is_string($this->content['body'] ?? null) ? $this->content['body'] : '';
	}

	public function getFormattedBody(): ?string {
		if (($this->content['format'] ?? null) !== 'org.matrix.custom.html') {
			return null;
		}
		return is_string($this->content['formatted_body'] ?? null) ? $this->content['formatted_body'] : null;
	}
}
