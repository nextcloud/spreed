<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 Nextcloud GmbH and Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\Talk\Service;

use OCA\Talk\Chat\ChatManager;
use OCA\Talk\Chat\HistoryVisibility;
use OCA\Talk\Chat\MessageParser;
use OCA\Talk\Exceptions\ParticipantNotFoundException;
use OCA\Talk\Exceptions\RoomNotFoundException;
use OCA\Talk\Manager;
use OCA\Talk\Model\Attendee;
use OCA\Talk\Model\Thread;
use OCA\Talk\Participant;
use OCA\Talk\Room;
use OCA\Talk\Webinary;
use OCP\Comments\IComment;
use OCP\Comments\NotFoundException;
use OCP\IL10N;

class PrivateReplyService {
	public function __construct(
		private readonly Manager $manager,
		private readonly ChatManager $chatManager,
		private readonly ParticipantService $participantService,
		private readonly MessageParser $messageParser,
	) {
	}

	/**
	 * Stores a hidden copy of message $replyTo of conversation $replyToToken
	 * in the one-to-one conversation $room, to be used as parent of the reply.
	 *
	 * @throws \InvalidArgumentException When a 400 should be thrown
	 * @throws \DomainException When a 403 should be thrown
	 */
	public function createParent(Room $room, ?Participant $participant, int $replyTo, string $replyToToken, string $actorType, string $actorId, \DateTime $creationDateTime, IL10N $l): IComment {
		if ($room->getType() !== Room::TYPE_ONE_TO_ONE
			|| $actorType !== Attendee::ACTOR_USERS) {
			throw new \InvalidArgumentException('reply-to');
		}

		// Conversations and messages the actor can not read all fail the same
		// way, so the response does not reveal whether they exist.
		try {
			$sourceRoom = $this->manager->getRoomByToken($replyToToken);
			$sourceParticipant = $this->participantService->getParticipantByActor($sourceRoom, $actorType, $actorId);
			if ($sourceRoom->getLobbyState() !== Webinary::LOBBY_NONE
				&& !($sourceParticipant->getPermissions() & Attendee::PERMISSIONS_LOBBY_IGNORE)) {
				throw new \InvalidArgumentException('reply-to');
			}
			$parent = $this->chatManager->getParentComment($sourceRoom, (string)$replyTo);
			if (!HistoryVisibility::isVisible($sourceParticipant, $parent)) {
				throw new \InvalidArgumentException('reply-to');
			}
		} catch (RoomNotFoundException|ParticipantNotFoundException|NotFoundException) {
			throw new \InvalidArgumentException('reply-to');
		}

		if ($sourceRoom->isClassified()) {
			// Messages of classified conversations can not be replied to privately
			throw new \DomainException('reply-to');
		}

		$parentActorId = $parent->getActorId();
		$parentActorType = $parent->getActorType();
		if ($parentActorType !== Attendee::ACTOR_USERS) {
			throw new \InvalidArgumentException('reply-to');
		}

		if ($parentActorId === $actorId) {
			// Don't allow reply-private on own messages
			throw new \InvalidArgumentException('reply-to');
		}

		$users = [$actorId, $parentActorId];
		sort($users);
		if (json_encode($users) !== $room->getName()) {
			// Target conversation is not the one-to-one between both users (actor and parent actor).
			throw new \DomainException('reply-to');
		}

		try {
			$this->participantService->getParticipantByActor($sourceRoom, $parentActorType, $parentActorId);
		} catch (ParticipantNotFoundException) {
			throw new \DomainException('reply-to');
		}

		$originalParentMessage = $this->messageParser->createMessage($sourceRoom, $participant, $parent, $l);
		$this->messageParser->parseMessage($originalParentMessage);

		if (!$originalParentMessage->isReplyable()) {
			throw new \InvalidArgumentException('reply-to');
		}

		$originalMessageData = $originalParentMessage->toArray('json', null);
		$originalMessageData['threadId'] = Thread::THREAD_NONE;
		$originalMessageData['reactions'] = new \stdClass();
		$originalMessageData['messageType'] = $originalParentMessage->getMessageType();
		$originalMessageData['metaData'] = array_merge($originalMessageData['metaData'] ?? [], [
			'replyToMessageId' => $replyTo,
			'replyToConversationToken' => $replyToToken,
			'replyToConversationName' => $sourceRoom->getName(),
			'replyToActorDisplayName' => $originalParentMessage->getActorDisplayName(),
		]);

		return $this->chatManager->sendMessage(
			$room,
			$participant,
			$parentActorType,
			$parentActorId,
			ChatManager::VERB_PRIVATE_REPLY,
			$creationDateTime,
			null,
			'',
			true,
			verb: ChatManager::VERB_PRIVATE_REPLY,
			extraMetaData: [
				'originalMessage' => $originalMessageData,
			],
		);
	}
}
