<?php

declare(strict_types=1);
/**
 * SPDX-FileCopyrightText: 2019 Nextcloud GmbH and Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\Talk\Signaling;

use OCA\Talk\AppInfo\Application;
use OCA\Talk\Chat\ChatManager;
use OCA\Talk\Chat\CommentsManager;
use OCA\Talk\Chat\MessageParser;
use OCA\Talk\Config;
use OCA\Talk\Events\AMessageSentEvent;
use OCA\Talk\Events\AParticipantModifiedEvent;
use OCA\Talk\Events\AReactionEvent;
use OCA\Talk\Events\ARoomEvent;
use OCA\Talk\Events\ARoomModifiedEvent;
use OCA\Talk\Events\ASystemMessageSentEvent;
use OCA\Talk\Events\AttendeeRemovedEvent;
use OCA\Talk\Events\AttendeesAddedEvent;
use OCA\Talk\Events\AttendeesRemovedEvent;
use OCA\Talk\Events\BeforeAttendeeRemovedEvent;
use OCA\Talk\Events\BeforeRoomDeletedEvent;
use OCA\Talk\Events\BeforeRoomSyncedEvent;
use OCA\Talk\Events\BeforeSessionLeftRoomEvent;
use OCA\Talk\Events\CallEndedForEveryoneEvent;
use OCA\Talk\Events\ChatMessageSentEvent;
use OCA\Talk\Events\GuestJoinedRoomEvent;
use OCA\Talk\Events\GuestsCleanedUpEvent;
use OCA\Talk\Events\LobbyModifiedEvent;
use OCA\Talk\Events\ParticipantModifiedEvent;
use OCA\Talk\Events\ReactionAddedEvent;
use OCA\Talk\Events\ReactionRemovedEvent;
use OCA\Talk\Events\RoomExtendedEvent;
use OCA\Talk\Events\RoomModifiedEvent;
use OCA\Talk\Events\RoomSyncedEvent;
use OCA\Talk\Events\SessionLeftRoomEvent;
use OCA\Talk\Events\SystemMessageSentEvent;
use OCA\Talk\Events\SystemMessagesMultipleSentEvent;
use OCA\Talk\Events\UserJoinedRoomEvent;
use OCA\Talk\Manager;
use OCA\Talk\Model\BreakoutRoom;
use OCA\Talk\Model\Message;
use OCA\Talk\Model\Poll;
use OCA\Talk\Model\Session;
use OCA\Talk\Model\Thread;
use OCA\Talk\Participant;
use OCA\Talk\Room;
use OCA\Talk\Service\ParticipantService;
use OCA\Talk\Service\PollService;
use OCA\Talk\Service\SessionService;
use OCA\Talk\Service\ThreadService;
use OCA\Talk\Webinary;
use OCP\AppFramework\Db\DoesNotExistException;
use OCP\AppFramework\Utility\ITimeFactory;
use OCP\Comments\IComment;
use OCP\EventDispatcher\Event;
use OCP\EventDispatcher\IEventListener;
use OCP\L10N\IFactory;
use OCP\Server;

/**
 * @template-implements IEventListener<Event>
 */
class Listener implements IEventListener {
	public const EXTERNAL_SIGNALING_PROPERTIES = [
		ARoomModifiedEvent::PROPERTY_BREAKOUT_ROOM_MODE,
		ARoomModifiedEvent::PROPERTY_BREAKOUT_ROOM_STATUS,
		ARoomModifiedEvent::PROPERTY_CALL_RECORDING,
		ARoomModifiedEvent::PROPERTY_DEFAULT_PERMISSIONS,
		ARoomModifiedEvent::PROPERTY_DESCRIPTION,
		ARoomModifiedEvent::PROPERTY_LISTABLE,
		ARoomModifiedEvent::PROPERTY_LOBBY,
		ARoomModifiedEvent::PROPERTY_NAME,
		ARoomModifiedEvent::PROPERTY_PASSWORD,
		ARoomModifiedEvent::PROPERTY_READ_ONLY,
		ARoomModifiedEvent::PROPERTY_SIP_ENABLED,
		ARoomModifiedEvent::PROPERTY_TYPE,
	];

	public const SYSTEM_MESSAGE_TYPE_RELAY = [
		'call_started',
		'call_joined',
		'call_left',
		'call_ended',
		'call_ended_everyone',
		'thread_created',
		'thread_renamed',
		'message_deleted',
		'message_edited',
		'owner_promoted',
		'owner_demoted',
		'moderator_promoted',
		'moderator_demoted',
		'guest_moderator_promoted',
		'guest_moderator_demoted',
		'file_shared',
		'object_shared',
		'history_cleared',
		'poll_voted',
		'poll_closed',
		'recording_started',
		'recording_stopped',
	];

	protected bool $pauseRoomModifiedListener = false;

	public function __construct(
		private readonly Config $talkConfig,
		private readonly Messages $internalSignaling,
		private readonly BackendNotifier $externalSignaling,
		private readonly Manager $manager,
		private readonly ParticipantService $participantService,
		private readonly SessionService $sessionService,
		private readonly ITimeFactory $timeFactory,
		private readonly MessageParser $messageParser,
		private readonly ThreadService $threadService,
		private readonly IFactory $l10nFactory,
		private readonly PollService $pollService,
		private readonly CommentsManager $commentsManager,
	) {
	}

	#[\Override]
	public function handle(Event $event): void {
		if ($this->talkConfig->getSignalingMode() === Config::SIGNALING_INTERNAL) {
			$this->handleInternalSignaling($event);
		} else {
			$this->handleExternalSignaling($event);
		}
	}

	protected function handleInternalSignaling(Event $event): void {
		match ($event::class) {
			BeforeSessionLeftRoomEvent::class,
			BeforeAttendeeRemovedEvent::class,
			GuestJoinedRoomEvent::class,
			BeforeRoomDeletedEvent::class,
			UserJoinedRoomEvent::class => $this->refreshParticipantList($event->getRoom()),
			ParticipantModifiedEvent::class => $this->refreshParticipantListParticipantModified($event), // in_call, name, permissions
			RoomModifiedEvent::class => $this->refreshParticipantListRoomModified($event), // *_permissions
			default => null, // Ignoring events subscribed by the external signaling
		};
	}

	protected function refreshParticipantList(Room $room): void {
		$this->internalSignaling->addMessageForAllParticipants($room, 'refresh-participant-list');
	}

	protected function refreshParticipantListParticipantModified(ParticipantModifiedEvent $event): void {
		if (!in_array($event->getProperty(), [
			AParticipantModifiedEvent::PROPERTY_IN_CALL,
			AParticipantModifiedEvent::PROPERTY_NAME,
			AParticipantModifiedEvent::PROPERTY_PERMISSIONS,
		], true)) {
			return;
		}

		$this->refreshParticipantList($event->getRoom());
	}

	protected function refreshParticipantListRoomModified(RoomModifiedEvent $event): void {
		if (!in_array($event->getProperty(), [
			ARoomModifiedEvent::PROPERTY_DEFAULT_PERMISSIONS,
		], true)) {
			return;
		}

		$this->refreshParticipantList($event->getRoom());
	}

	protected function handleExternalSignaling(Event $event): void {
		match ($event::class) {
			RoomModifiedEvent::class,
			LobbyModifiedEvent::class => $this->notifyRoomModified($event),
			RoomExtendedEvent::class => $this->notifyRoomExtended($event),
			BeforeRoomSyncedEvent::class => $this->pauseRoomModifiedListener(),
			RoomSyncedEvent::class => $this->notifyRoomSynced($event),
			BeforeRoomDeletedEvent::class => $this->notifyBeforeRoomDeleted($event),
			CallEndedForEveryoneEvent::class => $this->notifyCallEndedForEveryone($event),
			GuestsCleanedUpEvent::class => $this->notifyGuestsCleanedUp($event),
			AttendeesAddedEvent::class => $this->notifyAttendeesAdded($event),
			AttendeeRemovedEvent::class => $this->notifyAttendeeRemoved($event),
			AttendeesRemovedEvent::class => $this->notifyAttendeesRemoved($event),
			ParticipantModifiedEvent::class => $this->notifyParticipantModified($event),
			SessionLeftRoomEvent::class => $this->notifySessionLeftRoom($event),
			ChatMessageSentEvent::class => $this->notifyMessageSent($event),
			SystemMessageSentEvent::class,
			SystemMessagesMultipleSentEvent::class => $this->notifySystemMessageSent($event),
			ReactionAddedEvent::class,
			ReactionRemovedEvent::class => $this->notifyReactionSent($event),
			default => null, // Ignoring events subscribed by the internal signaling
		};
	}

	protected function pauseRoomModifiedListener(): void {
		$this->pauseRoomModifiedListener = true;
	}

	protected function notifyRoomModified(ARoomModifiedEvent $event): void {
		if (!in_array($event->getProperty(), self::EXTERNAL_SIGNALING_PROPERTIES, true)) {
			return;
		}

		if ($event->getProperty() === ARoomModifiedEvent::PROPERTY_DEFAULT_PERMISSIONS) {
			$this->notifyRoomPermissionsModified($event);
			// The room permission itself does not need a signaling message anymore
			return;
		}

		if ($event->getProperty() === ARoomModifiedEvent::PROPERTY_CALL_RECORDING) {
			$this->notifyRoomRecordingModified($event);
		}
		if ($event->getProperty() === ARoomModifiedEvent::PROPERTY_BREAKOUT_ROOM_STATUS) {
			$this->notifyBreakoutRoomStatusModified($event);
		}
		$this->externalSignaling->roomModified($event->getRoom());
	}

	protected function notifyRoomSynced(RoomSyncedEvent $event): void {
		$this->pauseRoomModifiedListener = false;
		if (empty(array_intersect($event->getProperties(), self::EXTERNAL_SIGNALING_PROPERTIES))) {
			return;
		}

		if (in_array(ARoomModifiedEvent::PROPERTY_DEFAULT_PERMISSIONS, $event->getProperties(), true)) {
			$this->notifyRoomPermissionsModified($event);
		}

		if (in_array(ARoomModifiedEvent::PROPERTY_CALL_RECORDING, $event->getProperties(), true)) {
			$this->notifyRoomRecordingModified($event);
		}

		if (in_array(ARoomModifiedEvent::PROPERTY_BREAKOUT_ROOM_STATUS, $event->getProperties(), true)) {
			$this->notifyBreakoutRoomStatusModified($event);
		}

		$this->externalSignaling->roomModified($event->getRoom());
	}

	protected function notifyRoomRecordingModified(ARoomEvent $event): void {
		$room = $event->getRoom();
		$message = [
			'type' => 'recording',
			'recording' => [
				'status' => $room->getCallRecording(),
			],
		];

		$this->externalSignaling->sendRoomMessage($room, $message);
	}

	protected function notifyCallEndedForEveryone(CallEndedForEveryoneEvent $event): void {
		$sessionIds = $event->getSessionIds();

		if (empty($sessionIds)) {
			return;
		}

		$this->externalSignaling->roomInCallChanged(
			$event->getRoom(),
			$event->getCallFlag(),
			[],
			true
		);
	}

	protected function notifyBeforeRoomDeleted(BeforeRoomDeletedEvent $event): void {
		$room = $event->getRoom();
		$this->externalSignaling->roomDeleted($room);
	}

	protected function notifyGuestsCleanedUp(GuestsCleanedUpEvent $event): void {
		// TODO: The list of removed session ids should be passed through the event
		// so the signaling server can optimize forwarding the message.
		$sessionIds = [];
		$this->externalSignaling->participantsModified($event->getRoom(), $sessionIds);
	}

	protected function notifyParticipantModified(AParticipantModifiedEvent $event): void {
		if ($event->getProperty() === AParticipantModifiedEvent::PROPERTY_TYPE) {
			// TODO remove handler with "roomModified" in favour of handler with
			// "participantsModified" once the clients no longer expect a
			// "roomModified" message for participant type changes.
			$this->externalSignaling->roomModified($event->getRoom());
		}

		if ($event->getProperty() === AParticipantModifiedEvent::PROPERTY_NAME) {
			$this->notifyParticipantNameModified($event);
		}

		if ($event->getProperty() === AParticipantModifiedEvent::PROPERTY_IN_CALL) {
			$this->notifyParticipantInCallModified($event);
		}

		if ($event->getProperty() === AParticipantModifiedEvent::PROPERTY_TYPE
			|| $event->getProperty() === AParticipantModifiedEvent::PROPERTY_PERMISSIONS) {
			$this->notifyParticipantTypeOrPermissionsModified($event);
		}
	}

	protected function notifyParticipantNameModified(AParticipantModifiedEvent $event): void {
		$sessionIds = [];
		$sessions = $this->sessionService->getAllSessionsForAttendee($event->getParticipant()->getAttendee());
		foreach ($sessions as $session) {
			$sessionIds[] = $session->getSessionId();
		}

		if (!empty($sessionIds)) {
			$this->externalSignaling->participantsModified($event->getRoom(), $sessionIds);
		}
	}

	protected function notifyParticipantTypeOrPermissionsModified(AParticipantModifiedEvent $event): void {
		$sessionIds = [];

		$sessions = $this->sessionService->getAllSessionsForAttendee($event->getParticipant()->getAttendee());
		foreach ($sessions as $session) {
			$sessionIds[] = $session->getSessionId();
		}

		$this->externalSignaling->participantsModified($event->getRoom(), $sessionIds);
	}

	protected function notifyRoomPermissionsModified(ARoomEvent $event): void {
		$sessionIds = [];

		// Setting the room permissions resets the permissions of all
		// participants, even those with custom attendee permissions.

		// FIXME This approach does not scale, as the update message for all
		// the sessions in a conversation can exceed the allowed size of the
		// request in conversations with a large number of participants.
		// However, note that a single message with the general permissions
		// to be set on all participants can not be sent either, as the
		// general permissions could be overridden by custom attendee
		// permissions in specific participants.
		$participants = $this->participantService->getSessionsAndParticipantsForRoom($event->getRoom());
		foreach ($participants as $participant) {
			$session = $participant->getSession();
			if ($session) {
				$sessionIds[] = $session->getSessionId();
			}
		}

		$this->externalSignaling->participantsModified($event->getRoom(), $sessionIds);
	}

	protected function notifyAttendeesAdded(AttendeesAddedEvent $event): void {
		$this->externalSignaling->roomInvited($event->getRoom(), $event->getAttendees());
	}

	protected function notifyAttendeesRemoved(AttendeesRemovedEvent $event): void {
		$this->externalSignaling->roomsDisinvited($event->getRoom(), $event->getAttendees());
	}

	protected function notifyAttendeeRemoved(AttendeeRemovedEvent $event): void {
		$sessionIds = [];

		$sessions = $event->getSessions();
		foreach ($sessions as $session) {
			$sessionIds[] = $session->getSessionId();
		}

		if (!empty($sessionIds)) {
			$this->externalSignaling->roomSessionsRemoved($event->getRoom(), $sessionIds);
		}
	}

	protected function notifySessionLeftRoom(SessionLeftRoomEvent $event): void {
		$sessionIds = [];
		if ($event->getParticipant()->getSession()) {
			// If a previous duplicated session is being removed it must be
			// notified to the external signaling server. Otherwise, only for
			// guests disconnecting is "leaving" and therefor should trigger a
			// disinvite.
			$attendeeParticipantType = $event->getParticipant()->getAttendee()->getParticipantType();
			if ($event->isRejoining()
				|| $attendeeParticipantType === Participant::GUEST
				|| $attendeeParticipantType === Participant::GUEST_MODERATOR) {
				$sessionIds[] = $event->getParticipant()->getSession()->getSessionId();
				$this->externalSignaling->roomSessionsRemoved($event->getRoom(), $sessionIds);
			}
		}
	}

	protected function notifyParticipantInCallModified(AParticipantModifiedEvent $event): void {
		if ($event->getDetail(AParticipantModifiedEvent::DETAIL_IN_CALL_END_FOR_EVERYONE)) {
			// If everyone is disconnected, we will not do O(n) requests.
			// Instead, the listener of CallEndedForEveryoneEvent
			// will send all sessions to the HPB with 1 request.
			return;
		}

		$sessionIds = [];
		if ($event->getParticipant()->getSession()) {
			$sessionIds[] = $event->getParticipant()->getSession()->getSessionId();
		}

		if (!empty($sessionIds)) {
			$this->externalSignaling->roomInCallChanged(
				$event->getRoom(),
				$event->getNewValue(),
				$sessionIds
			);
		}
	}

	protected function notifyBreakoutRoomStatusModified(ARoomEvent $event): void {
		$room = $event->getRoom();
		if ($room->getBreakoutRoomStatus() === BreakoutRoom::STATUS_STARTED) {
			$this->notifyBreakoutRoomStarted($room);
		} else {
			$this->notifyBreakoutRoomStopped($room);
		}
	}

	protected function notifyBreakoutRoomStarted(Room $room): void {
		$breakoutRooms = $this->manager->getMultipleRoomsByObject(BreakoutRoom::PARENT_OBJECT_TYPE, $room->getToken(), true);

		$parentRoomParticipants = $this->participantService->getSessionsAndParticipantsForRoom($room);

		foreach ($breakoutRooms as $breakoutRoom) {
			$sessionIds = [];

			$breakoutRoomParticipants = $this->participantService->getParticipantsForRoom($breakoutRoom);
			foreach ($breakoutRoomParticipants as $breakoutRoomParticipant) {
				foreach ($this->getSessionIdsForNonModeratorsMatchingParticipant($breakoutRoomParticipant, $parentRoomParticipants) as $sessionId) {
					$sessionIds[] = $sessionId;
				}
			}

			if (!empty($sessionIds)) {
				$this->externalSignaling->switchToRoom($room, $breakoutRoom->getToken(), $sessionIds);
			}
		}
	}

	protected function notifyRoomExtended(RoomExtendedEvent $event): void {
		$room = $event->getRoom();

		if ($room->getCallFlag() === Participant::FLAG_DISCONNECTED) {
			return;
		}

		$timeout = $this->timeFactory->getTime() - Session::SESSION_TIMEOUT;
		$participants = $this->participantService->getParticipantsInCall($room, $timeout);

		$sessionIds = [];
		foreach ($participants as $participant) {
			if ($participant->getSession() instanceof Session) {
				$sessionIds[] = $participant->getSession()->getSessionId();
			}
		}

		$newRoom = $event->getNewRoom();
		$this->externalSignaling->switchToRoom($room, $newRoom->getToken(), $sessionIds);
	}

	/**
	 * @param Participant $targetParticipant
	 * @param Participant[] $participants
	 * @return string[]
	 */
	protected function getSessionIdsForNonModeratorsMatchingParticipant(Participant $targetParticipant, array $participants): array {
		$sessionIds = [];

		foreach ($participants as $participant) {
			if ($participant->getAttendee()->getActorType() === $targetParticipant->getAttendee()->getActorType()
				&& $participant->getAttendee()->getActorId() === $targetParticipant->getAttendee()->getActorId()
				&& !$participant->hasModeratorPermissions()) {
				$session = $participant->getSession();
				if ($session) {
					$sessionIds[] = $session->getSessionId();
				}
			}
		}

		return $sessionIds;
	}

	protected function notifyBreakoutRoomStopped(Room $room): void {
		$breakoutRooms = $this->manager->getMultipleRoomsByObject(BreakoutRoom::PARENT_OBJECT_TYPE, $room->getToken(), true);

		foreach ($breakoutRooms as $breakoutRoom) {
			$sessionIds = [];

			$participants = $this->participantService->getSessionsAndParticipantsForRoom($breakoutRoom);
			foreach ($participants as $participant) {
				$session = $participant->getSession();
				if ($session) {
					$sessionIds[] = $session->getSessionId();
				}
			}

			if (!empty($sessionIds)) {
				$this->externalSignaling->switchToRoom($breakoutRoom, $room->getToken(), $sessionIds);
			}
		}
	}

	protected function notifyMessageSent(AMessageSentEvent $event): void {
		if ($event instanceof ASystemMessageSentEvent) {
			$this->notifySystemMessageSent($event);
			return;
		}

		$comment = $event->getComment();
		$room = $event->getRoom();
		$data = [
			'type' => 'chat',
			'chat' => [
				'refresh' => true,
			],
		];

		if ($room->getLobbyState() !== Webinary::LOBBY_NONE) {
			$this->externalSignaling->sendRoomMessage($room, $data);
			return;
		}

		$l10n = $this->l10nFactory->get(Application::APP_ID, 'en');
		$message = $this->messageParser->createMessage($event->getRoom(), null, $comment, $l10n);
		$this->messageParser->parseMessage($message);

		if ($message->getVisibility() === false) {
			$this->externalSignaling->sendRoomMessage($room, $data);
			return;
		}

		$threadId = (int)$comment->getTopmostParentId() ?: $comment->getId();
		try {
			$thread = $this->threadService->findByThreadId($room->getId(), (int)$threadId);
		} catch (DoesNotExistException) {
			$thread = null;
		}

		$parent = $event->getParent();
		if ($this->isBeforeHistoryOfSomeone($room, $parent, $thread)) {
			$this->externalSignaling->sendRoomMessage($room, $data);
			return;
		}

		$data['chat']['comment'] = $message->toArray('json', $thread);
		$data['chat']['comment']['lastCommonRead'] = $this->participantService->getLastCommonReadChatMessage($room);

		if ($parent !== null) {
			$parentMessage = $this->messageParser->createMessage($event->getRoom(), null, $parent, $l10n);
			$this->messageParser->parseMessage($parentMessage);
			if ($parent->getVerb() === ChatManager::VERB_PRIVATE_REPLY && $parent->getParentId() === '0') {
				$metaData = $parent->getMetaData() ?? [];
				$parentSnapshot = $metaData['originalMessage'];
				$parentSnapshot['id'] = (int)$parent->getId();
				unset($metaData['originalMessage']);
				$parentSnapshot['metaData'] = array_merge($metaData, $parentSnapshot['metaData'] ?? []);
				$data['chat']['comment']['parent'] = $parentSnapshot;
			} else {
				$data['chat']['comment']['parent'] = $parentMessage->toArray('json', $thread);
			}
		}

		$this->externalSignaling->sendRoomMessage($room, $data);
	}

	protected function notifySystemMessageSent(ASystemMessageSentEvent $event): void {
		$comment = $event->getComment();
		$messageDecoded = json_decode($comment->getMessage(), true);
		$params = $messageDecoded['parameters'] ?? [];
		$messageType = $messageDecoded['message'] ?? '';

		if ($event->shouldSkipLastActivityUpdate() === true
			&& !in_array($messageType, ['message_deleted', 'message_edited', 'thread_created', 'thread_renamed'], true)
		) {
			return;
		}

		$room = $event->getRoom();
		$data = [
			'type' => 'chat',
			'chat' => [
				'refresh' => true,
			],
		];

		if (!in_array($messageType, self::SYSTEM_MESSAGE_TYPE_RELAY, true)
			|| $room->getLobbyState() !== Webinary::LOBBY_NONE) {
			$this->externalSignaling->sendRoomMessage($room, $data);
			return;
		}

		$thread = null;
		if ($messageType === 'thread_created' || $messageType === 'thread_renamed') {
			$threadId = (int)$comment->getTopmostParentId() ?: $comment->getId();
			try {
				$thread = $this->threadService->findByThreadId($room->getId(), (int)$threadId);
			} catch (DoesNotExistException) {
			}
		}

		$l10n = $this->l10nFactory->get(Application::APP_ID, 'en');
		$message = $this->messageParser->createMessage($event->getRoom(), null, $comment, $l10n);
		$this->messageParser->parseMessage($message);
		if ($message->getVisibility() === false) {
			$this->externalSignaling->sendRoomMessage($room, $data);
			return;
		}

		$parent = $event->getParent();
		$isPollUpdate = $messageType === 'poll_voted' || $messageType === 'poll_closed';
		if ($this->isBeforeHistoryOfSomeone($room, $parent, $thread)
			|| ($isPollUpdate && $this->participantService->getLatestHistorySince($room) > 0)) {
			$this->externalSignaling->sendRoomMessage($room, $data);
			return;
		}

		$data['chat']['comment'] = $message->toArray('json', $thread);
		$data['chat']['comment']['lastCommonRead'] = $this->participantService->getLastCommonReadChatMessage($room);

		if ($messageType === 'call_started') {
			$metaData = $comment->getMetaData() ?? [];
			$silentCall = $metaData[Message::METADATA_SILENT] ?? false;
			$data['chat']['comment']['call']['silent'] = $silentCall;
		}

		if ($messageType === 'object_shared' && isset($params['objectType']) && $params['objectType'] === 'talk-poll') {
			try {
				$poll = $this->pollService->getPoll($room->getId(), (int)$params['objectId']);
				$data['chat']['comment']['poll'] = $this->pollService->renderPoll($poll);
			} catch (DoesNotExistException) {
				// Poll was deleted in the meantime
			}
		}

		if ($messageType === 'poll_closed' && isset($params['poll']['id'])) {
			try {
				$poll = $this->pollService->getPoll($room->getId(), (int)$params['poll']['id']);
				$data['chat']['comment']['poll'] = $this->pollService->renderPoll($poll);
			} catch (DoesNotExistException) {
				// Poll was deleted in the meantime
			}
		}

		if ($messageType === 'thread_created' || $messageType === 'thread_renamed') {
			$data['chat']['comment']['threadInfo']['thread'] = [
				'id' => $thread->getId(),
				'roomToken' => $room->getToken(),
				'title' => $thread->getName(),
				'lastMessageId' => $thread->getLastMessageId(),
				'lastActivity' => $thread->getLastActivity()?->getTimestamp() ?? 0,
				'numReplies' => $thread->getNumReplies(),
			];
			$data['chat']['comment']['threadInfo']['attendee'] = ['notificationLevel' => 0];
			$data['chat']['comment']['threadInfo']['first'] = $thread->toArray($room);
			$data['chat']['comment']['threadInfo']['last'] = null;
			$this->externalSignaling->sendRoomMessage($room, $data);
			return;
		}

		if ($parent !== null) {
			$parentMessage = $this->messageParser->createMessage($event->getRoom(), null, $parent, $l10n);
			$this->messageParser->parseMessage($parentMessage);
			$data['chat']['comment']['parent'] = $parentMessage->toArray('json', $thread);
		}

		$this->externalSignaling->sendRoomMessage($room, $data);
	}

	protected function notifyReactionSent(AReactionEvent $event): void {
		$room = $event->getRoom();
		$data = [
			'type' => 'chat',
			'chat' => [
				'refresh' => true,
			],
		];

		if ($room->getLobbyState() !== Webinary::LOBBY_NONE) {
			$this->externalSignaling->sendRoomMessage($room, $data);
			return;
		}

		$comment = $event->getMessage();
		$messageType = $event instanceof ReactionAddedEvent ? ChatManager::VERB_REACTION : 'reaction_revoked';

		$threadId = (int)$comment->getTopmostParentId() ?: $comment->getId();
		try {
			$thread = $this->threadService->findByThreadId($room->getId(), (int)$threadId);
		} catch (DoesNotExistException) {
			$thread = null;
		}

		if ($this->isBeforeHistoryOfSomeone($room, $comment, $thread)) {
			$this->externalSignaling->sendRoomMessage($room, $data);
			return;
		}

		$reactions = $comment->getReactions();
		if ($event instanceof ReactionRemovedEvent) {
			if (array_key_exists($event->getReaction(), $reactions) && $reactions[$event->getReaction()] > 1) {
				--$reactions[$event->getReaction()];
			} else {
				unset($reactions[$event->getReaction()]);
			}
		} elseif ($event instanceof ReactionAddedEvent) {
			if (array_key_exists($event->getReaction(), $reactions)) {
				++$reactions[$event->getReaction()];
			} else {
				$reactions[$event->getReaction()] = 1;
			}
		}

		$comment->setReactions($reactions);
		$l10n = $this->l10nFactory->get(Application::APP_ID, 'en');
		$message = $this->messageParser->createMessage($event->getRoom(), null, $comment, $l10n);
		$this->messageParser->parseMessage($message);
		// Build reaction message data
		$data['chat']['comment'] = [
			'id' => $event->getReactionMessage()?->getId(),
			'token' => $event->getRoom()->getToken(),
			'actorType' => $event->getActorType(),
			'actorId' => $event->getActorId(),
			'actorDisplayName' => $event->getActorDisplayName(),
			'timestamp' => $this->timeFactory->getTime(),
			'message' => $event->getReaction(),
			'messageParameters' => [],
			'systemMessage' => $messageType,
			'messageType' => ChatManager::VERB_SYSTEM,
			'isReplyable' => false,
			'referenceId' => '',
			'reactions' => [],
			'markdown' => false ,
			'expirationTimestamp' => $message->getExpirationDateTime()?->getTimestamp() ?? 0,
			'threadId' => $threadId,
			'lastCommonRead' => $this->participantService->getLastCommonReadChatMessage($room),
		];

		$data['chat']['comment']['parent'] = $message->toArray('json', $thread);
		$this->externalSignaling->sendRoomMessage($room, $data);
	}

	/**
	 * Whether the history of someone in the conversation starts after the
	 * message or after the first message of the thread, so that they can
	 * not be sent to everyone in the conversation
	 */
	protected function isBeforeHistoryOfSomeone(Room $room, ?IComment $message, ?Thread $thread): bool {
		if ($message === null && $thread === null) {
			return false;
		}

		$historySince = $this->participantService->getLatestHistorySince($room);
		if ($historySince === 0) {
			return false;
		}
		if ($message !== null && $message->getCreationDateTime()->getTimestamp() < $historySince) {
			return true;
		}
		if ($thread === null || $thread->getId() === (int)$message?->getId()) {
			return false;
		}

		$firstMessage = $this->commentsManager->getCommentsById([(string)$thread->getId()])[$thread->getId()] ?? null;
		return $firstMessage === null || $firstMessage->getCreationDateTime()->getTimestamp() < $historySince;
	}
}
