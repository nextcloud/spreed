<?php

declare(strict_types=1);
/**
 * SPDX-FileCopyrightText: 2026 Nextcloud GmbH and Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\Talk\Matrix\Sync;

use OCA\Talk\Chat\ChatManager;
use OCA\Talk\Chat\CommentsManager;
use OCA\Talk\Chat\ReactionManager;
use OCA\Talk\Exceptions\ParticipantNotFoundException;
use OCA\Talk\Exceptions\ReactionAlreadyExistsException;
use OCA\Talk\Matrix\Client\Crypto\Attachment;
use OCA\Talk\Matrix\Client\Crypto\CryptoException;
use OCA\Talk\Matrix\Client\Html\HtmlToMarkdown;
use OCA\Talk\Matrix\Client\Model\Event;
use OCA\Talk\Matrix\Model\Account;
use OCA\Talk\Matrix\Model\EventMap;
use OCA\Talk\Matrix\Model\EventMapMapper;
use OCA\Talk\Matrix\Model\MatrixMember;
use OCA\Talk\Matrix\Model\MatrixRoom;
use OCA\Talk\Matrix\Service\CryptoService;
use OCA\Talk\Matrix\Service\MediaService;
use OCA\Talk\Model\Attendee;
use OCA\Talk\Model\Message;
use OCA\Talk\Model\Thread;
use OCA\Talk\Participant;
use OCA\Talk\Room;
use OCA\Talk\Service\AttachmentService;
use OCA\Talk\Service\ParticipantService;
use OCA\Talk\Service\ThreadService;
use OCP\AppFramework\Utility\ITimeFactory;
use OCP\Comments\IComment;
use OCP\Comments\NotFoundException;
use OCP\DB\Exception;
use OCP\Files\File;
use OCP\IEmojiHelper;
use OCP\IL10N;
use Psr\Log\LoggerInterface;

/**
 * Mirrors the timeline events of a Matrix room into the chat: messages,
 * replies, edits, reactions and redactions
 */
class MessageSyncService {
	/** Matrix user IDs the mention parser of the server accepts in `@"matrix/…"` (see `\OC\Comments\Comment::getMentions()`) */
	private const MENTIONABLE_MATRIX_ID = '/^@[a-z0-9_\-.=\/+]+:[a-z0-9\-.:\[\]]+$/i';
	private const MAX_TEXT_REACTION_LENGTH = 255;

	public function __construct(
		private readonly ChatManager $chatManager,
		private readonly ReactionManager $reactionManager,
		private readonly CommentsManager $commentsManager,
		private readonly ParticipantService $participantService,
		private readonly ThreadService $threadService,
		private readonly MediaService $mediaService,
		private readonly AttachmentService $attachmentService,
		private readonly EventMapMapper $eventMapMapper,
		private readonly CryptoService $cryptoService,
		private readonly ITimeFactory $timeFactory,
		private readonly IEmojiHelper $emojiHelper,
		private readonly IL10N $l,
		private readonly LoggerInterface $logger,
	) {
	}

	/**
	 * @param list<Event> $timeline
	 * @param array<string, MatrixMember> $members indexed by Matrix user id
	 * @param array<string, Account> $accounts Linked accounts of the members, indexed by Matrix user id
	 * @param bool $silent Whether the messages are history that should not notify anyone
	 * @param bool $skipFailingEvents Whether an event that can not be mirrored is skipped, otherwise the room stops there and it's synced again
	 * @return int Number of new messages
	 * @throws \Throwable when an event can't be mirrored and is not skipped
	 */
	public function apply(Room $room, MatrixRoom $matrixRoom, array $timeline, array $members, array $accounts, bool $silent, bool $skipFailingEvents = false): int {
		$messages = 0;
		foreach ($timeline as $event) {
			$isStateChange = $event->isState() && in_array($event->type, RoomStateMessages::EVENT_TYPES, true);
			if (!$isStateChange && !in_array($event->type, ['m.room.message', 'm.sticker', 'm.room.encrypted', 'm.reaction', 'm.room.redaction'], true)) {
				continue;
			}
			$stateMessages = $isStateChange ? RoomStateMessages::fromEvent($event, $matrixRoom, $accounts) : [];
			if ($isStateChange && $stateMessages === []) {
				continue;
			}

			$isEncrypted = $event->type === 'm.room.encrypted';
			// Redaction removes the ciphertext, so it can never be decrypted
			$isRedacted = $isEncrypted && !isset($event->content['ciphertext']);
			if ($this->isReplay($matrixRoom, $event)) {
				continue;
			}

			$eventMap = new EventMap();
			$eventMap->setMatrixRoomId((string)$matrixRoom->getId());
			$eventMap->setEventId($event->eventId);
			$eventMap->setEventType($event->type);
			$eventMap->setSender($event->sender);
			$eventMap->setOriginServerTs(max(0, $event->originServerTs));
			if ($isEncrypted && !$isRedacted) {
				// Kept to replace the placeholder once the key arrives
				$sessionId = $event->content['session_id'] ?? null;
				$eventMap->setMegolmSession(is_string($sessionId) ? mb_substr($sessionId, 0, 64) : null);
				$eventMap->setCiphertext(json_encode($event->content, JSON_THROW_ON_ERROR));
			} elseif (!$isEncrypted) {
				$eventMap->setMegolmSession($event->megolmSession);
				$eventMap->setMegolmIndex($event->megolmIndex);
				$eventMap->setMegolmSenderKey($event->megolmSenderKey);
				$eventMap->setAuthenticated($event->authenticated);
				$eventMap->setMediaKeys($isStateChange ? null : $this->getMediaKeys($event));
			}
			if (!$this->eventMapMapper->insertIfNew($eventMap)) {
				continue;
			}
			if ($isRedacted) {
				// Like a redacted message that is not encrypted
				continue;
			}
			if ($isEncrypted && in_array($event->getRelationType(), ['m.annotation', 'm.replace', 'm.reference'], true)) {
				// Reactions and edits get no placeholder, they are applied once the key arrives,
				// references like poll responses are not shown at all
				continue;
			}

			[$actorType, $actorId] = isset($accounts[$event->sender])
				? [Attendee::ACTOR_USERS, $accounts[$event->sender]->getUserId()]
				: [Attendee::ACTOR_MATRIX, $event->sender];
			try {
				$comment = match (true) {
					$isStateChange => $this->postStateMessages($room, $matrixRoom, $event, $stateMessages, $actorType, $actorId),
					$event->type === 'm.reaction' => $this->applyReaction($room, $matrixRoom, $event, $members, $actorType, $actorId),
					$event->type === 'm.room.redaction' => $this->applyRedaction($room, $matrixRoom, $event, $members, $actorType, $actorId),
					$event->getRelationType() === 'm.replace' => $this->applyEdit($room, $matrixRoom, $event, $actorType, $actorId),
					default => $this->postMessage($room, $matrixRoom, $event, $members, $accounts, $actorType, $actorId, $silent),
				};
			} catch (\Throwable $e) {
				if (!$skipFailingEvents) {
					// Not claimed, so syncing the room again mirrors it and the later events in order
					$this->eventMapMapper->delete($eventMap);
					throw $e;
				}
				$this->logger->warning('Matrix event ' . $event->eventId . ' could not be mirrored and is skipped', ['exception' => $e]);
				continue;
			}

			if ($comment !== null) {
				$eventMap->setCommentId((int)$comment->getId());
				$this->eventMapMapper->update($eventMap);
				if (in_array($comment->getVerb(), [ChatManager::VERB_MESSAGE, ChatManager::VERB_OBJECT_SHARED], true)) {
					$messages++;
				}
			}
		}
		return $messages;
	}

	/**
	 * @param array<string, MatrixMember> $members
	 * @param array<string, Account> $accounts
	 */
	protected function postMessage(Room $room, MatrixRoom $matrixRoom, Event $event, array $members, array $accounts, string $actorType, string $actorId, bool $silent): ?IComment {
		$threadId = $event->getRelationType() === 'm.thread' ? $this->getThreadId($room, $matrixRoom, $event) : Thread::THREAD_NONE;
		$replyTo = null;
		$parentEventId = $event->getInReplyTo();
		// Messages in threads reply to the latest message of the thread for clients without thread support
		$isFallback = $threadId !== Thread::THREAD_NONE && ($event->content['m.relates_to']['is_falling_back'] ?? false) === true;
		if ($parentEventId !== null && !$isFallback) {
			$replyTo = $this->getComment($this->getEventMap($matrixRoom, $parentEventId));
		}

		$sharedObject = $this->getSharedObject($room, $matrixRoom, $event, !$silent);
		// Only decrypted messages, plaintext and placeholders can't be authenticated
		$metaData = $event->megolmSession !== null ? [Message::METADATA_MATRIX_AUTHENTICATED => $this->isAuthenticated($event)] : [];

		if ($sharedObject !== null) {
			return $this->chatManager->addSystemMessage(
				$room,
				null,
				$actorType,
				$actorId,
				$sharedObject,
				$this->getDateTime($event),
				!$silent,
				replyTo: $replyTo,
				silent: $silent,
				threadId: $threadId,
				extraMetaData: $metaData,
			);
		}

		if ($event->type === 'm.room.encrypted') {
			$sessionId = $event->content['session_id'] ?? null;
			$message = $this->getPlaceholder(is_string($sessionId)
				? $this->cryptoService->getWithheldCode($matrixRoom->getAccountId(), $matrixRoom->getMatrixRoomId(), $sessionId, $event->sender)
				: null);
		} else {
			$message = $this->convertMessage($event, $members, $accounts);
		}
		if (mb_trim($message) === '') {
			return null;
		}
		if (mb_strlen($message) > ChatManager::MAX_CHAT_LENGTH) {
			$message = mb_substr($message, 0, ChatManager::MAX_CHAT_LENGTH - 1) . '…';
		}

		return $this->chatManager->sendMessage(
			$room,
			null,
			$actorType,
			$actorId,
			$message,
			$this->getDateTime($event),
			$replyTo,
			silent: $silent,
			rateLimitGuestMentions: false,
			threadId: $threadId,
			extraMetaData: $metaData,
		);
	}

	/**
	 * Text for an encrypted message that waits for its key
	 *
	 * @param ?string $withheldCode Why the sender withheld the key, if they told
	 */
	protected function getPlaceholder(?string $withheldCode): string {
		return match ($withheldCode) {
			'm.unauthorised' => $this->l->t('Encrypted message from before you joined, it can\'t be decrypted'),
			'm.unverified' => $this->l->t('Encrypted message, the sender only shares keys with verified devices'),
			'm.blacklisted' => $this->l->t('Encrypted message, the sender blocked this device'),
			default => $this->l->t('Encrypted message, waiting for the key to decrypt it'),
		};
	}

	/**
	 * Show why the sender withheld the key in the placeholder of a message that
	 * waits for it. Open chats show it after reloading, the key may still arrive.
	 */
	public function updatePlaceholder(EventMap $eventMap, string $withheldCode): void {
		$comment = $this->getComment($eventMap);
		if ($comment === null || $comment->getVerb() !== ChatManager::VERB_MESSAGE
			|| isset(($comment->getMetaData() ?? [])[Message::METADATA_LAST_EDITED_TIME])) {
			// No placeholder, or an edit replaced it already
			return;
		}
		$comment->setMessage($this->getPlaceholder($withheldCode));
		$this->commentsManager->save($comment);
	}

	/**
	 * Replace the placeholder of an encrypted message once it was decrypted
	 *
	 * @param array<string, MatrixMember> $members indexed by Matrix user id
	 * @param array<string, Account> $accounts Linked accounts of the members, indexed by Matrix user id
	 */
	public function applyDecrypted(Room $room, MatrixRoom $matrixRoom, EventMap $eventMap, Event $event, array $members, array $accounts): void {
		if ($this->isReplay($matrixRoom, $event)) {
			return;
		}
		$eventMap->setEventType($event->type);
		$eventMap->setMegolmIndex($event->megolmIndex);
		$eventMap->setMegolmSenderKey($event->megolmSenderKey);
		$eventMap->setAuthenticated($event->authenticated);
		$eventMap->setCiphertext(null);
		$eventMap->setMediaKeys($this->getMediaKeys($event));
		$this->eventMapMapper->update($eventMap);

		if ($eventMap->getCommentId() === null) {
			$this->applyDecryptedRelation($room, $matrixRoom, $eventMap, $event, $members, $accounts);
			return;
		}

		$comment = $this->getComment($eventMap);
		if ($comment === null || $comment->getVerb() !== ChatManager::VERB_MESSAGE) {
			return;
		}
		if (!in_array($event->type, ['m.room.message', 'm.sticker'], true)) {
			// Polls, calls and other events that are not mirrored must not leave the placeholder behind
			$this->removePlaceholder($room, $matrixRoom, $comment, $event, $accounts);
			return;
		}

		$sharedObject = $this->getSharedObject($room, $matrixRoom, $event, false);
		if ($sharedObject !== null) {
			$comment->setVerb(ChatManager::VERB_OBJECT_SHARED);
			$comment->setMessage($sharedObject);
			// Replaces the status of an edit that was decrypted first, its text is replaced as well
			$comment->setMetaData(array_merge($comment->getMetaData() ?? [], [Message::METADATA_MATRIX_AUTHENTICATED => $this->isAuthenticated($event)]));
			$this->commentsManager->save($comment);
			$data = json_decode($sharedObject, true, flags: JSON_THROW_ON_ERROR);
			$this->attachmentService->createAttachmentEntry($room, $comment, $data['message'], $data['parameters']);
			return;
		}

		if (isset(($comment->getMetaData() ?? [])[Message::METADATA_LAST_EDITED_TIME])) {
			// An edit was decrypted first and already replaced the placeholder with newer text
			return;
		}
		$message = mb_substr($this->convertMessage($event, $members, $accounts), 0, ChatManager::MAX_CHAT_LENGTH);
		if (trim($message) === '') {
			return;
		}
		[$actorType, $actorId] = isset($accounts[$event->sender])
			? [Attendee::ACTOR_USERS, $accounts[$event->sender]->getUserId()]
			: [Attendee::ACTOR_MATRIX, $event->sender];
		$participant = $this->getParticipant($room, $actorType, $actorId);
		if ($participant === null) {
			$comment->setMessage($message);
			$this->commentsManager->save($comment);
			return;
		}
		// An edit, so open chats update the message and mentions notify. Dated like the
		// message itself, so any real edit of it is newer and still applied.
		$systemMessage = $this->chatManager->editMessage($room, $comment, $participant, $this->getDateTime($event), $message);
		$this->dateLikeEvent($matrixRoom, $event, $systemMessage);
	}

	/**
	 * @param array<string, Account> $accounts
	 */
	protected function removePlaceholder(Room $room, MatrixRoom $matrixRoom, IComment $comment, Event $event, array $accounts): void {
		[$actorType, $actorId] = isset($accounts[$event->sender])
			? [Attendee::ACTOR_USERS, $accounts[$event->sender]->getUserId()]
			: [Attendee::ACTOR_MATRIX, $event->sender];
		$participant = $this->getParticipant($room, $actorType, $actorId);
		if ($participant === null) {
			$this->commentsManager->delete((string)$comment->getId());
			return;
		}
		// Deleted like a message, so open chats remove it
		$systemMessage = $this->chatManager->deleteMessage($room, $comment, $participant, $this->getDateTime($event));
		$this->dateLikeEvent($matrixRoom, $event, $systemMessage);
	}

	/**
	 * Apply a reaction or edit that had no placeholder while it waited for its key
	 *
	 * @param array<string, MatrixMember> $members
	 * @param array<string, Account> $accounts
	 */
	protected function applyDecryptedRelation(Room $room, MatrixRoom $matrixRoom, EventMap $eventMap, Event $event, array $members, array $accounts): void {
		[$actorType, $actorId] = isset($accounts[$event->sender])
			? [Attendee::ACTOR_USERS, $accounts[$event->sender]->getUserId()]
			: [Attendee::ACTOR_MATRIX, $event->sender];
		try {
			$comment = match (true) {
				$event->type === 'm.reaction' => $this->applyReaction($room, $matrixRoom, $event, $members, $actorType, $actorId),
				$event->type === 'm.room.message' && $event->getRelationType() === 'm.replace' => $this->applyEdit($room, $matrixRoom, $event, $actorType, $actorId),
				default => null,
			};
		} catch (\Throwable $e) {
			$this->logger->warning('Matrix event ' . $event->eventId . ' could not be mirrored', ['exception' => $e]);
			return;
		}
		if ($comment !== null) {
			// Kept so a later redaction can remove the reaction
			$eventMap->setCommentId((int)$comment->getId());
			$this->eventMapMapper->update($eventMap);
		}
	}

	/**
	 * Whether another event of the room used the same Megolm message index
	 */
	protected function isReplay(MatrixRoom $matrixRoom, Event $event): bool {
		// Each stored copy of a session is bound to one user, so a second copy of the same user cannot replay the index
		if ($event->megolmSession === null || $event->megolmIndex === null
			|| !$this->eventMapMapper->isMegolmIndexUsed((string)$matrixRoom->getId(), $event->eventId, $event->sender, $event->megolmSession, $event->megolmIndex)) {
			return false;
		}
		$this->logger->warning('Matrix event ' . $event->eventId . ' reuses a Megolm message index and was ignored');
		return true;
	}

	/**
	 * Locations become a location object. Attachments are saved decrypted in the
	 * attachment folder of the linked user and shared like a file uploaded in
	 * Talk. Without a file the message has its name instead, until a client
	 * loads the message, see {@see \OCA\Talk\Matrix\Service\AttachmentLoader}.
	 *
	 * @param bool $download Whether to save an attachment now
	 * @return string|null The system message about the shared object, null for other events
	 * @throws \JsonException
	 */
	protected function getSharedObject(Room $room, MatrixRoom $matrixRoom, Event $event, bool $download): ?string {
		$msgtype = $event->type === 'm.sticker' ? 'm.image' : ($event->content['msgtype'] ?? null);
		$body = mb_trim($event->getBody());

		if ($msgtype === 'm.location') {
			$geoUri = is_string($event->content['geo_uri'] ?? null) ? $event->content['geo_uri'] : '';
			if (!preg_match(ChatManager::GEO_LOCATION_VALIDATOR, $geoUri) || !preg_match('/^geo:(-?[\d.]+),(-?[\d.]+)/i', $geoUri, $matches)) {
				return null;
			}
			$object = [
				'type' => 'geo-location',
				'id' => $geoUri,
				'name' => $body !== '' ? mb_substr($body, 0, 255) : $this->l->t('Location'),
				'latitude' => $matches[1],
				'longitude' => $matches[2],
			];
			return json_encode(['message' => 'object_shared', 'parameters' => ['objectType' => $object['type'], 'objectId' => $object['id'], 'metaData' => $object]], JSON_THROW_ON_ERROR);
		}

		$media = $this->getMedia($event);
		if ($media === null) {
			return null;
		}

		$fileName = is_string($event->content['filename'] ?? null) ? mb_trim($event->content['filename']) : '';
		$caption = $this->getCaption($event);
		$name = $fileName !== '' ? $fileName : $body;
		$name = $name !== '' ? mb_substr($name, 0, 127) : $this->l->t('Attachment');

		$metaData = $caption !== '' ? ['caption' => mb_substr($caption, 0, ChatManager::MAX_CHAT_LENGTH)] : [];
		$node = $download ? $this->mediaService->store($room, $matrixRoom, $media['mxc'], $media['keys'], $name) : null;
		if (!$node instanceof File) {
			return json_encode(['message' => 'file_shared', 'parameters' => ['name' => $name, 'metaData' => $metaData]], JSON_THROW_ON_ERROR);
		}

		$metaData = ['mimeType' => $node->getMimeType(), ...$metaData];
		return json_encode(['message' => 'file_shared', 'parameters' => ['fileId' => (string)$node->getId(), 'metaData' => $metaData]], JSON_THROW_ON_ERROR);
	}

	/**
	 * @return array{mxc: string, keys: array{key: string, iv: string, sha256: string}|null}|null Content URI and keys of the attachment, null when there is none
	 */
	protected function getMedia(Event $event): ?array {
		$msgtype = $event->type === 'm.sticker' ? 'm.image' : ($event->content['msgtype'] ?? null);
		// Attachments of encrypted rooms are encrypted with their own key
		$file = is_array($event->content['file'] ?? null) ? $event->content['file'] : null;
		$mxc = $file !== null ? ($file['url'] ?? null) : ($event->content['url'] ?? null);
		if (!in_array($msgtype, ['m.image', 'm.file', 'm.video', 'm.audio'], true) || !is_string($mxc) || !str_starts_with($mxc, 'mxc://')) {
			return null;
		}
		try {
			return ['mxc' => $mxc, 'keys' => $file !== null ? Attachment::getKeys($file) : null];
		} catch (CryptoException) {
			return null;
		}
	}

	/**
	 * The homeserver can replace a file that is not encrypted itself, also when the message is
	 */
	protected function isAuthenticated(Event $event): bool {
		$media = $this->getMedia($event);
		return $event->authenticated && ($media === null || $media['keys'] !== null);
	}

	/**
	 * What is needed to download the attachment later on
	 */
	protected function getMediaKeys(Event $event): ?string {
		// Edits only change the caption
		$media = $event->getRelationType() !== 'm.replace' ? $this->getMedia($event) : null;
		return $media !== null ? $this->mediaService->encryptKeys($media['mxc'], $media['keys']) : null;
	}

	/**
	 * With a file name the body of an attachment is the caption
	 */
	protected function getCaption(Event $event): string {
		$body = mb_trim($event->getBody());
		$fileName = is_string($event->content['filename'] ?? null) ? mb_trim($event->content['filename']) : '';
		return $fileName !== '' && $fileName !== $body ? $body : '';
	}

	protected function applyEdit(Room $room, MatrixRoom $matrixRoom, Event $event, string $actorType, string $actorId): ?IComment {
		$target = $this->getEventMap($matrixRoom, $event->getRelatedEventId());
		$newContent = is_array($event->content['m.new_content'] ?? null) ? $event->content['m.new_content'] : null;
		if ($target === null || $newContent === null || $target->getSender() !== $event->sender) {
			// Only the sender can edit their messages
			return null;
		}

		$comment = $this->getComment($target);
		if ($comment === null || !in_array($comment->getVerb(), [ChatManager::VERB_MESSAGE, ChatManager::VERB_OBJECT_SHARED], true)) {
			return null;
		}
		$participant = $this->getActor($room, $actorType, $actorId);
		$metaData = $comment->getMetaData() ?? [];
		$authenticated = $metaData[Message::METADATA_MATRIX_AUTHENTICATED] ?? null;
		$lastEdited = $metaData[Message::METADATA_LAST_EDITED_TIME] ?? null;
		if (is_int($lastEdited) && $lastEdited > $this->getDateTime($event)->getTimestamp()) {
			// An edit whose key arrived late must not overwrite a newer edit
			return null;
		}

		$replacement = new Event($event->eventId, 'm.room.message', $event->sender, $newContent);
		if ($comment->getVerb() === ChatManager::VERB_OBJECT_SHARED) {
			// Only the caption of a shared file can be edited, removing it is not supported in Talk
			$message = $this->getCaption($replacement);
			$shared = json_decode($comment->getMessage(), true);
			if ($message === '' || !is_array($shared) || ($shared['message'] ?? null) !== 'file_shared') {
				return null;
			}
			if ($authenticated !== null) {
				// The file is still the one of the original message
				$authenticated = $authenticated && $event->authenticated;
			}
		} else {
			$message = $this->convertMessage($replacement, [], []);
			if (trim($message) === '') {
				return null;
			}
			if ($authenticated !== null || $event->megolmSession !== null || $target->getMegolmSession() !== null) {
				// The whole text is from the edit, also when the original message still waits for its key
				$authenticated = $event->authenticated;
			}
		}
		if ($authenticated !== null) {
			$metaData[Message::METADATA_MATRIX_AUTHENTICATED] = $authenticated;
			$comment->setMetaData($metaData);
		}
		$systemMessage = $this->chatManager->editMessage($room, $comment, $participant, $this->getDateTime($event), mb_substr($message, 0, ChatManager::MAX_CHAT_LENGTH));
		return $this->dateLikeEvent($matrixRoom, $event, $systemMessage);
	}

	/**
	 * @param array<string, MatrixMember> $members
	 */
	protected function applyReaction(Room $room, MatrixRoom $matrixRoom, Event $event, array $members, string $actorType, string $actorId): ?IComment {
		$relation = $event->getRelation();
		$reaction = is_string($relation['key'] ?? null) ? $relation['key'] : '';
		$target = $this->getEventMap($matrixRoom, $event->getRelatedEventId());
		if ($reaction === '' || ($relation['rel_type'] ?? null) !== 'm.annotation' || $target?->getCommentId() === null) {
			return null;
		}
		if (!$this->emojiHelper->isValidSingleEmoji($reaction)) {
			return $this->postTextReaction(
				$room,
				$matrixRoom,
				$event,
				$target,
				$reaction,
				$actorType,
				$actorId);
		}

		try {
			$comment = $this->reactionManager->addReactionMessage(
				$room,
				$actorType,
				$actorId,
				$this->getDisplayName(
					$room,
					$actorType,
					$actorId,
					$members[$event->sender] ?? null,
				),
				$target->getCommentId(),
				$reaction,
			);
		} catch (ReactionAlreadyExistsException) {
			return null;
		}
		return $this->dateLikeEvent($matrixRoom, $event, $comment);
	}

	/**
	 * Matrix allows any text as reaction, Talk only a single emoji. Other reactions
	 * become a system message that quotes the message. Like an emoji reaction it is
	 * not unread and does not become the last message of the conversation.
	 * @throws \JsonException
	 */
	protected function postTextReaction(Room $room, MatrixRoom $matrixRoom, Event $event, EventMap $target, string $reaction, string $actorType, string $actorId): ?IComment {
		$reaction = mb_substr(mb_trim((string)preg_replace('/\s+/u', ' ', $reaction)), 0, self::MAX_TEXT_REACTION_LENGTH);
		$parent = $this->getComment($target);
		// Custom emojis are the address of an image, that is no text to show
		if ($reaction === '' || str_starts_with($reaction, 'mxc://')
			|| $parent === null || !$this->isMessage($parent)) {
			return null;
		}

		return $this->chatManager->addSystemMessage(
			$room,
			null,
			$actorType,
			$actorId,
			json_encode(['message' => 'text_reaction', 'parameters' => ['reaction' => $reaction]], JSON_THROW_ON_ERROR),
			$this->getReactionTime($matrixRoom, $event),
			false,
			replyTo: $parent,
			shouldSkipLastMessageUpdate: true,
			// The text is part of the relation, which is not encrypted and could be replaced by the homeserver
			extraMetaData: $event->megolmSession !== null ? [Message::METADATA_MATRIX_AUTHENTICATED => false] : [],
		);

	}

	/**
	 * Joins and other changes of the room are not unread and do not become the
	 * last message of the conversation, public rooms have many of them.
	 *
	 * @param non-empty-list<array{message: string, parameters: array<string, string>, quote?: string}> $messages
	 * @return IComment The last of the messages
	 * @throws \JsonException
	 */
	protected function postStateMessages(Room $room, MatrixRoom $matrixRoom, Event $event, array $messages, string $actorType, string $actorId): IComment {
		$time = $this->getReactionTime($matrixRoom, $event);
		foreach ($messages as $message) {
			$quote = $this->getComment($this->getEventMap($matrixRoom, $message['quote'] ?? null));
			unset($message['quote']);
			$comment = $this->chatManager->addSystemMessage(
				$room,
				null,
				$actorType,
				$actorId,
				json_encode($message, JSON_THROW_ON_ERROR),
				$time,
				false,
				replyTo: $quote !== null && $this->isMessage($quote) ? $quote : null,
				shouldSkipLastMessageUpdate: true,
			);
		}
		return $comment;
	}

	/**
	 * Hide a system message of a removed Matrix event, also in open chats
	 *
	 * @throws NotFoundException
	 * @throws \DateMalformedIntervalStringException
	 * @throws Exception
	 * @throws \JsonException
	 */
	protected function removeSystemMessage(Room $room, MatrixRoom $matrixRoom, Event $event, IComment $comment, string $actorType, string $actorId): void {
		$time = $this->getReactionTime($matrixRoom, $event);
		$comment->setVerb(ChatManager::VERB_REACTION_DELETED);
		$comment->setMessage(json_encode([
			'deleted_by_type' => $actorType,
			'deleted_by_id' => $actorId,
			'deleted_on' => $time->getTimestamp(),
		], JSON_THROW_ON_ERROR));
		$this->commentsManager->save($comment);
		$this->chatManager->addSystemMessage(
			$room,
			null,
			$actorType,
			$actorId,
			json_encode(['message' => 'message_deleted', 'parameters' => ['message' => $comment->getId()]], JSON_THROW_ON_ERROR),
			$time,
			false,
			replyTo: $comment,
			shouldSkipLastMessageUpdate: true,
		);
	}

	/**
	 * @throws \JsonException
	 */
	protected function isTextReaction(IComment $comment): bool {
		if ($comment->getVerb() !== ChatManager::VERB_SYSTEM) {
			return false;
		}
		$message = json_decode($comment->getMessage(), true, 512, JSON_THROW_ON_ERROR);
		return ($message['message'] ?? null) === 'text_reaction';
	}

	/** Same rule as in {@see self::dateLikeEvent()} */
	protected function getReactionTime(MatrixRoom $matrixRoom, Event $event): \DateTime {
		return $matrixRoom->getHistoryState() === MatrixRoom::HISTORY_COMPLETE ? $this->timeFactory->getDateTime() : $this->getDateTime($event);
	}

	/**
	 * @param array<string, MatrixMember> $members
	 */
	protected function applyRedaction(Room $room, MatrixRoom $matrixRoom, Event $event, array $members, string $actorType, string $actorId): ?IComment {
		$target = $this->getEventMap($matrixRoom, $event->redacts);
		if ($target === null) {
			return null;
		}
		if (!$matrixRoom->canRedact($event->sender, $target->getSender())) {
			return null;
		}
		if ($target->getCiphertext() !== null || $target->getMediaKeys() !== null) {
			// A key that arrives later must not bring the deleted message back, neither its attachment
			$target->setCiphertext(null);
			$target->setMediaKeys(null);
			$this->eventMapMapper->update($target);
		}
		$comment = $this->getComment($target);
		if ($comment === null) {
			return null;
		}

		if ($comment->getVerb() === ChatManager::VERB_REACTION) {
			$this->reactionManager->deleteReactionMessage(
				$room,
				$comment->getActorType(),
				$comment->getActorId(),
				$this->getDisplayName($room, $comment->getActorType(), $comment->getActorId(), $members[$target->getSender()] ?? null),
				(int)$comment->getParentId(),
				$comment->getMessage(),
				$actorType,
				$actorId,
				$matrixRoom->getHistoryState() === MatrixRoom::HISTORY_COMPLETE ? null : $this->getDateTime($event),
			);
			return null;
		}

		// The other changes of the room contain no text of a user, they stay
		if ($this->isTextReaction($comment) || in_array($target->getEventType(), RoomStateMessages::EVENT_TYPES_WITH_TEXT, true)) {
			$this->removeSystemMessage($room, $matrixRoom, $event, $comment, $actorType, $actorId);
			return null;
		}

		if (!$this->isMessage($comment)) {
			return null;
		}
		$systemMessage = $this->chatManager->deleteMessage($room, $comment, $this->getActor($room, $actorType, $actorId), $this->getDateTime($event));
		return $this->dateLikeEvent($matrixRoom, $event, $systemMessage);
	}

	/**
	 * Matrix text to Markdown, pills of linked users become mentions
	 *
	 * @param array<string, MatrixMember> $members
	 * @param array<string, Account> $accounts
	 */
	protected function convertMessage(Event $event, array $members, array $accounts): string {
		$html = $event->getFormattedBody();
		$message = '';
		if ($html !== null) {
			$converter = new HtmlToMarkdown();
			$converter->setPillResolver(static fn (string $mxid): ?string => match (true) {
				isset($accounts[$mxid]) => '@"' . $accounts[$mxid]->getUserId() . '"',
				// Users who are not in the room can be mentioned as well, the server only parses IDs of this form
				(bool)preg_match(self::MENTIONABLE_MATRIX_ID, $mxid) => '@"' . Attendee::ACTOR_MATRIX . '/' . $mxid . '"',
				default => null,
			});
			$message = $converter->convert($html);
		}
		if ($message === '') {
			$message = self::stripReplyFallback($event->getBody());
		}

		if (($event->content['msgtype'] ?? null) === 'm.emote') {
			$name = trim((string)($members[$event->sender] ?? null)?->getDisplayName());
			$message = '* ' . ($name !== '' ? $name : $event->sender) . ' ' . $message;
		}

		if (($event->content['m.mentions']['room'] ?? false) === true) {
			$message = str_replace('@room', '@all', $message);
		}
		return $message;
	}

	/**
	 * Remove the quote of the replied message that older clients add to the body
	 */
	protected static function stripReplyFallback(string $body): string {
		if (!str_starts_with($body, '> ')) {
			return $body;
		}
		$lines = explode("\n", $body);
		$quoted = 0;
		while ($quoted < count($lines) && str_starts_with($lines[$quoted], '> ')) {
			$quoted++;
		}
		if ($quoted < count($lines) && trim($lines[$quoted]) === '') {
			return implode("\n", array_slice($lines, $quoted + 1));
		}
		return $body;
	}

	/**
	 * Matrix threads have no title and start with the first message in them,
	 * so the conversation thread is created then
	 *
	 * @return int The id of the thread, 0 when the root message is not mirrored or a reply itself
	 */
	protected function getThreadId(Room $room, MatrixRoom $matrixRoom, Event $event): int {
		$root = $this->getComment($this->getEventMap($matrixRoom, $event->getRelatedEventId()));
		if ($root === null || $root->getTopmostParentId() !== '0') {
			return Thread::THREAD_NONE;
		}

		$rootId = (int)$root->getId();
		if (!$this->threadService->validateThread($room->getId(), $rootId)) {
			$title = $root->getVerb() === ChatManager::VERB_MESSAGE ? $root->getMessage() : $this->l->t('Thread');
			try {
				$this->threadService->createThread($room, $rootId, $title);
			} catch (Exception $e) {
				// Created by the sync of another account in the meantime
				if ($e->getReason() !== Exception::REASON_UNIQUE_CONSTRAINT_VIOLATION) {
					throw $e;
				}
			}
		}
		return $rootId;
	}

	protected function getEventMap(MatrixRoom $matrixRoom, ?string $eventId): ?EventMap {
		return $eventId !== null ? $this->eventMapMapper->findByEventId((string)$matrixRoom->getId(), $eventId) : null;
	}

	protected function getComment(?EventMap $eventMap): ?IComment {
		$commentId = $eventMap?->getCommentId();
		if ($commentId === null) {
			return null;
		}
		try {
			return $this->commentsManager->get((string)$commentId);
		} catch (NotFoundException) {
			return null;
		}
	}

	protected function isMessage(IComment $comment): bool {
		return in_array($comment->getVerb(), [ChatManager::VERB_MESSAGE, ChatManager::VERB_OBJECT_SHARED], true);
	}

	protected function getParticipant(Room $room, string $actorType, string $actorId): ?Participant {
		try {
			return $this->participantService->getParticipantByActor($room, $actorType, $actorId);
		} catch (ParticipantNotFoundException) {
			return null;
		}
	}

	/**
	 * The participant, or a stand-in for members who left or are not added yet, so their
	 * edits and deletions in the history still apply. Whether they may was checked
	 * against the Matrix sender and power levels before.
	 */
	protected function getActor(Room $room, string $actorType, string $actorId): Participant {
		$participant = $this->getParticipant($room, $actorType, $actorId);
		if ($participant !== null) {
			return $participant;
		}
		$attendee = new Attendee();
		$attendee->setActorType($actorType);
		$attendee->setActorId($actorId);
		$attendee->setParticipantType(Participant::USER);
		return new Participant($room, $attendee, null);
	}

	/**
	 * @param ?MatrixMember $member Name of members who are no participant
	 */
	protected function getDisplayName(Room $room, string $actorType, string $actorId, ?MatrixMember $member): string {
		$name = $this->getParticipant($room, $actorType, $actorId)?->getAttendee()->getDisplayName() ?? '';
		if ($name === '') {
			$name = trim((string)$member?->getDisplayName());
		}
		return $name !== '' ? $name : $actorId;
	}

	/**
	 * Reactions and the system messages of edits and deletions are dated now, as open
	 * chats only get messages newer than the ones they have. While the history is
	 * loaded they are dated like the event instead, paging through the chat goes by
	 * time and would stop at a message newer than the ones after it.
	 */
	protected function dateLikeEvent(MatrixRoom $matrixRoom, Event $event, IComment $comment): IComment {
		if ($matrixRoom->getHistoryState() !== MatrixRoom::HISTORY_COMPLETE) {
			$comment->setCreationDateTime($this->getDateTime($event));
			$this->commentsManager->save($comment);
		}
		return $comment;
	}

	protected function getDateTime(Event $event): \DateTime {
		return $this->timeFactory->getDateTime('@' . intdiv(max(0, $event->originServerTs), 1000));
	}
}
