<?php

declare(strict_types=1);
/**
 * SPDX-FileCopyrightText: 2026 Nextcloud GmbH and Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\Talk\Matrix\Sync;

use OCA\Talk\Chat\ChatManager;
use OCA\Talk\Events\AAttendeeRemovedEvent;
use OCA\Talk\Exceptions\ParticipantNotFoundException;
use OCA\Talk\Exceptions\RoomNotFoundException;
use OCA\Talk\Manager;
use OCA\Talk\Matrix\BackgroundJob\MatrixRoomHistoryImport;
use OCA\Talk\Matrix\Client\Client;
use OCA\Talk\Matrix\Client\Exception\MatrixException;
use OCA\Talk\Matrix\Client\Exception\RateLimitedException;
use OCA\Talk\Matrix\Client\Exception\UnknownTokenException;
use OCA\Talk\Matrix\Client\Model\Event;
use OCA\Talk\Matrix\Client\Model\JoinedRoom;
use OCA\Talk\Matrix\Client\Model\Member;
use OCA\Talk\Matrix\Client\Model\PowerLevels;
use OCA\Talk\Matrix\Client\Model\RoomState;
use OCA\Talk\Matrix\Client\Model\SyncBatch;
use OCA\Talk\Matrix\Client\Room\NameCalculator;
use OCA\Talk\Matrix\Model\Account;
use OCA\Talk\Matrix\Model\EventMap;
use OCA\Talk\Matrix\Model\EventMapMapper;
use OCA\Talk\Matrix\Model\HistoryEvent;
use OCA\Talk\Matrix\Model\HistoryEventMapper;
use OCA\Talk\Matrix\Model\MatrixMember;
use OCA\Talk\Matrix\Model\MatrixMemberMapper;
use OCA\Talk\Matrix\Model\MatrixRoom;
use OCA\Talk\Matrix\Model\MatrixRoomMapper;
use OCA\Talk\Matrix\Service\CryptoService;
use OCA\Talk\Model\Attendee;
use OCA\Talk\Model\AttendeeMapper;
use OCA\Talk\Participant;
use OCA\Talk\Room;
use OCA\Talk\Service\AvatarService;
use OCA\Talk\Service\ParticipantService;
use OCA\Talk\Service\RoomService;
use OCP\AppFramework\Db\DoesNotExistException;
use OCP\AppFramework\Utility\ITimeFactory;
use OCP\BackgroundJob\IJobList;
use OCP\DB\Exception;
use OCP\IL10N;
use OCP\Lock\LockedException;
use OCP\Notification\IManager as INotificationManager;
use OCP\Notification\INotification;
use Psr\Log\LoggerInterface;

/**
 * Mirrors the joined Matrix rooms of each linked account as its own
 * conversations: name, description, the joined members as attendees and the
 * timeline as chat messages. Only the account itself is added as user,
 * everyone else as Matrix actor, also users of this instance, so nobody can
 * join a conversation of another account.
 */
class RoomSyncService {
	/** Chat and reactions are mirrored, calls are not supported */
	public const DEFAULT_PERMISSIONS = Attendee::PERMISSIONS_CUSTOM | Attendee::PERMISSIONS_CHAT | Attendee::PERMISSIONS_REACT;
	/** Pixels of the avatar thumbnails */
	public const AVATAR_SIZE = 512;
	/** Seconds between two attempts to fetch the full member list of a room */
	public const MEMBERS_RETRY_FETCH_COOLDOWN = 300;
	/** Seconds before a room that failed to sync is synced again, doubled with every failed retry */
	public const FAILED_ROOM_RETRY_DELAY = 60;
	/** Seconds between two retries of a failed room at most */
	public const FAILED_ROOM_MAX_RETRY_DELAY = 86400;
	/** Failed retries after which events that can not be mirrored are skipped, so one event does not block the room */
	public const FAILED_ROOM_SKIP_EVENTS_AFTER = 3;
	/** Failed rooms synced again in one run at most */
	public const FAILED_ROOMS_PER_RUN = 5;
	/** Events loaded with one request while loading the history */
	public const HISTORY_PAGE_SIZE = 100;
	/**
	 * Times the history import is retried when it fails or when the history ends before the creation of the room.
	 * Afterwards a failed import stops until it is restarted by hand, see {@see SyncService::restartHistoryImports()}
	 */
	public const HISTORY_RETRIES = 4;
	/** Seconds between two retries of the history import */
	public const HISTORY_RETRY_DELAY = 120;
	/** History states loaded by the history import job: the start search and the import of new conversations */
	public const IMPORT_STATES = [MatrixRoom::HISTORY_SEEK, MatrixRoom::HISTORY_IMPORT];
	/** History states loaded by the sync, under its lock, as it skips the timeline of these rooms */
	public const GAP_STATES = [MatrixRoom::HISTORY_GAP];
	/** Rooms whose history is loaded in one run at most */
	public const HISTORY_ROOMS_PER_RUN = 10;
	/** Seconds a gap is loaded right away, so small gaps don't lock the conversation */
	public const GAP_LOAD_SECONDS = 5;

	public function __construct(
		private readonly Manager $manager,
		private readonly RoomService $roomService,
		private readonly ParticipantService $participantService,
		private readonly MatrixRoomMapper $roomMapper,
		private readonly MatrixMemberMapper $memberMapper,
		private readonly AttendeeMapper $attendeeMapper,
		private readonly EventMapMapper $eventMapMapper,
		private readonly HistoryEventMapper $historyEventMapper,
		private readonly MessageSyncService $messageSyncService,
		private readonly ChatManager $chatManager,
		private readonly CryptoService $cryptoService,
		private readonly AvatarService $avatarService,
		private readonly INotificationManager $notificationManager,
		private readonly IJobList $jobList,
		private readonly ITimeFactory $timeFactory,
		private readonly IL10N $l,
		private readonly LoggerInterface $logger,
	) {
	}

	/**
	 * @param bool $initial Whether the batch is from an initial sync, so the messages are history
	 * @return array{rooms: int, messages: int, failed: int}
	 */
	public function process(Account $account, Client $client, SyncBatch $batch, bool $initial): array {
		$stats = ['rooms' => 0, 'messages' => 0, 'failed' => 0];
		// Room keys first, so the messages of the batch can be decrypted
		$roomKeys = $this->cryptoService->processSync($account, $client, $batch);
		$stats['failed'] += $this->applyWithheld($account, $this->cryptoService->takeReceivedWithheld($account));
		if ($this->cryptoService->takeKeysToRequestAgain($account)) {
			$roomKeys = [...$roomKeys, ...$this->requestWaitingKeysAgain($account, $client)];
		}

		$since = $initial ? null : $account->getNextBatch();
		foreach ($batch->joined as $roomId => $joined) {
			try {
				$stats['messages'] += $this->applyJoinedRoom($account, $client, $joined, $initial, $batch->nextBatch, $since);
				$stats['rooms']++;
			} catch (\Throwable $e) {
				$stats['failed']++;
				$this->logger->error('Matrix room ' . $roomId . ' could not be synced for ' . $account->getMxid(), ['exception' => $e]);
				$this->recordFailedRoom($account, (string)$roomId);
			}
		}

		$stats['failed'] += $this->decryptWaitingEvents($account, $client, $roomKeys);

		if (isset($batch->accountData['m.push_rules'])) {
			try {
				$this->applyPushRules($account, $batch->accountData['m.push_rules']);
			} catch (\Throwable $e) {
				$stats['failed']++;
				$this->logger->error('Push rules could not be applied for ' . $account->getMxid(), ['exception' => $e]);
			}
		}

		foreach ($batch->invited as $roomId => $strippedState) {
			try {
				$this->applyInvite($account, $roomId, $strippedState);
			} catch (\Throwable $e) {
				$stats['failed']++;
				$this->logger->error('Matrix invite to ' . $roomId . ' could not be handled for ' . $account->getMxid(), ['exception' => $e]);
				$this->recordFailedRoom($account, (string)$roomId);
			}
		}

		foreach ($batch->left as $roomId) {
			try {
				$this->leaveRoom($account, $roomId);
			} catch (\Throwable $e) {
				$stats['failed']++;
				$this->logger->error('Leaving Matrix room ' . $roomId . ' failed for ' . $account->getMxid(), ['exception' => $e]);
			}
		}
		return $stats;
	}

	/**
	 * Sync the rooms that failed before on their own, with the full state
	 * and the latest events, so changes they missed are applied. The
	 * messages they missed are loaded after the last mirrored event.
	 *
	 * @param int $deadline Time after which no further room is started, one
	 *                      due room is always synced so a sync that used up
	 *                      its budget, like a long poll, still retries
	 * @return array{rooms: int, messages: int, failed: int}
	 * @throws UnknownTokenException
	 */
	public function retryFailedRooms(Account $account, Client $client, int $deadline): array {
		$stats = ['rooms' => 0, 'messages' => 0, 'failed' => 0];
		$failedRooms = $account->getFailedRoomsArray();
		$now = $this->timeFactory->getTime();
		$due = array_slice(array_filter($failedRooms, static fn (array $room): bool => $room['retryAt'] <= $now), 0, self::FAILED_ROOMS_PER_RUN, true);
		foreach ($due as $roomId => $room) {
			if ($stats['rooms'] + $stats['failed'] > 0 && $this->timeFactory->getTime() >= $deadline) {
				break;
			}
			$roomId = (string)$roomId;
			try {
				$batch = $this->syncAlone($client, $roomId);
				$stats['messages'] += $this->resyncRoom($account, $client, $roomId, $batch, $room['attempts'] >= self::FAILED_ROOM_SKIP_EVENTS_AFTER);
				$stats['rooms']++;
				unset($failedRooms[$roomId]);
			} catch (UnknownTokenException $e) {
				throw $e;
			} catch (\Throwable $e) {
				$stats['failed']++;
				if (self::isHomeserverUnavailable($e)) {
					// Not the room's fault, so it doesn't bring skipping its events closer,
					// and the other rooms would fail the same way
					$this->logger->warning('Matrix room ' . $roomId . ' could not be synced again for ' . $account->getMxid() . ', the homeserver is unavailable', ['exception' => $e]);
					$failedRooms[$roomId]['retryAt'] = $now + self::getRetryDelay($room['attempts']);
					break;
				}
				$this->logger->error('Matrix room ' . $roomId . ' could not be synced again for ' . $account->getMxid(), ['exception' => $e]);
				$attempts = $room['attempts'] + 1;
				$failedRooms[$roomId] = ['attempts' => $attempts, 'retryAt' => $now + self::getRetryDelay($attempts)];
			}
		}
		$account->setFailedRoomsArray($failedRooms);
		return $stats;
	}

	/**
	 * Initial sync of only this room, with the full state and the latest events
	 * @throws \JsonException
	 */
	private function syncAlone(Client $client, string $roomId): SyncBatch {
		$filter = SyncService::FILTER;
		$filter['room']['rooms'] = [$roomId];
		return $client->sync('', json_encode($filter, JSON_THROW_ON_ERROR));
	}

	/**
	 * @param SyncBatch $batch Initial sync of only this room
	 * @param bool $skipFailingEvents Whether events that can not be mirrored are skipped
	 * @return int Number of new messages
	 */
	protected function resyncRoom(Account $account, Client $client, string $roomId, SyncBatch $batch, bool $skipFailingEvents): int {
		if (isset($batch->joined[$roomId])) {
			// The member list may have missed changes as well
			$this->markMembersOutdated($account, $roomId);
			return $this->applyJoinedRoom($account, $client, $batch->joined[$roomId], false, $batch->nextBatch, null, $skipFailingEvents);
		}
		if (isset($batch->invited[$roomId])) {
			$this->applyInvite($account, $roomId, $batch->invited[$roomId]);
			return 0;
		}
		// Not joined or invited anymore, the leave arrives with the regular sync
		$this->logger->debug('Matrix room ' . $roomId . ' is not synced again for ' . $account->getMxid() . ', the account is not in it anymore');
		return 0;
	}

	/**
	 * Whether the device was verified while encrypted rooms are held back
	 * @throws Exception
	 */
	public function canReleaseHeldRooms(Account $account, Client $client): bool {
		return $this->roomMapper->getHeldBack((string)$account->getId()) !== []
			&& !$this->cryptoService->holdsBackEncryptedRooms($account, $client);
	}

	/**
	 * Sync the held back encrypted rooms again on their own once the device
	 * is verified, which mirrors them and loads their history. A room that
	 * fails continues as a failed room, so it doesn't hold up the others.
	 *
	 * @param int $deadline Time after which no further room is started, one room is always synced
	 * @return array{rooms: int, messages: int, failed: int, next: ?int} next: time to continue at, null when no room is left to release
	 * @throws UnknownTokenException
	 */
	public function releaseHeldRooms(Account $account, Client $client, int $deadline): array {
		$stats = ['rooms' => 0, 'messages' => 0, 'failed' => 0, 'next' => null];
		$heldRooms = $this->roomMapper->getHeldBack((string)$account->getId());
		if ($heldRooms === [] || $this->cryptoService->holdsBackEncryptedRooms($account, $client)) {
			return $stats;
		}
		foreach ($heldRooms as $matrixRoom) {
			if ($stats['rooms'] + $stats['failed'] > 0 && $this->timeFactory->getTime() >= $deadline) {
				$stats['next'] = $this->timeFactory->getTime();
				break;
			}
			$roomId = $matrixRoom->getMatrixRoomId();
			try {
				$batch = $this->syncAlone($client, $roomId);
				// Mirroring the room ends the hold-back
				$stats['messages'] += $this->resyncRoom($account, $client, $roomId, $batch, false);
				$stats['rooms']++;
				if (!isset($batch->joined[$roomId])) {
					// Not joined anymore, nothing to release
					$matrixRoom->setHeldBack(false);
					$this->roomMapper->update($matrixRoom);
				}
			} catch (UnknownTokenException $e) {
				throw $e;
			} catch (\Throwable $e) {
				$stats['failed']++;
				if (self::isHomeserverUnavailable($e)) {
					// The other rooms would fail the same way, they wait for the next turn
					$this->logger->warning('Held back Matrix room ' . $roomId . ' could not be synced for ' . $account->getMxid() . ', the homeserver is unavailable', ['exception' => $e]);
					$stats['next'] = $this->timeFactory->getTime() + self::FAILED_ROOM_RETRY_DELAY;
					break;
				}
				$this->logger->error('Held back Matrix room ' . $roomId . ' could not be synced for ' . $account->getMxid(), ['exception' => $e]);
				$matrixRoom->setHeldBack(false);
				$this->roomMapper->update($matrixRoom);
				$this->recordFailedRoom($account, $roomId);
			}
		}
		return $stats;
	}

	/**
	 * Ask the other devices again for the room keys of all messages that wait
	 * for them, after the device was verified or the user got a new device
	 *
	 * @return list<array{0: string, 1: string}> Matrix room id and session id of room keys found in the key backup
	 * @throws UnknownTokenException
	 */
	protected function requestWaitingKeysAgain(Account $account, Client $client): array {
		$roomKeys = [];
		foreach ($this->roomMapper->getForAccount((string)$account->getId()) as $matrixRoom) {
			if ($matrixRoom->getRoomId() === 0) {
				continue;
			}
			$events = array_map(static fn (EventMap $eventMap): Event => self::waitingEvent($eventMap), $this->eventMapMapper->findWaitingForKey((string)$matrixRoom->getId()));
			if ($events === []) {
				continue;
			}
			try {
				$roomKeys = [...$roomKeys, ...$this->cryptoService->requestRoomKeys($account, $client, $matrixRoom->getMatrixRoomId(), $events, true)];
			} catch (UnknownTokenException $e) {
				throw $e;
			} catch (MatrixException $e) {
				$this->logger->info('Room keys of Matrix room ' . $matrixRoom->getMatrixRoomId() . ' could not be requested again', ['exception' => $e]);
			}
		}
		return $roomKeys;
	}

	/**
	 * Show why the senders withheld the room keys of messages that wait for them
	 *
	 * @param list<array{roomId: string, sessionId: string, sender: string, code: string}> $withheld
	 * @return int Rooms that failed
	 */
	protected function applyWithheld(Account $account, array $withheld): int {
		$failed = 0;
		foreach ($withheld as $entry) {
			try {
				$matrixRoom = $this->findMatrixRoom($account, $entry['roomId']);
				if ($matrixRoom === null) {
					continue;
				}
				foreach ($this->eventMapMapper->findWaitingForKey((string)$matrixRoom->getId()) as $eventMap) {
					if ($eventMap->getMegolmSession() === $entry['sessionId'] && $eventMap->getSender() === $entry['sender']) {
						$this->messageSyncService->updatePlaceholder($eventMap, $entry['code']);
					}
				}
			} catch (\Throwable $e) {
				$failed++;
				$this->logger->error('Withheld room key of Matrix room ' . $entry['roomId'] . ' could not be shown for ' . $account->getMxid(), ['exception' => $e]);
			}
		}
		return $failed;
	}

	/**
	 * Encrypted event as received, from the event map of the message that waits for its key
	 */
	protected static function waitingEvent(EventMap $eventMap): Event {
		return new Event($eventMap->getEventId(), 'm.room.encrypted', $eventMap->getSender(), json_decode((string)$eventMap->getCiphertext(), true) ?: [], originServerTs: $eventMap->getOriginServerTs());
	}

	/**
	 * Remember a room to sync it again on its own, a room that already
	 * failed keeps its retry time
	 */
	protected function recordFailedRoom(Account $account, string $matrixRoomId): void {
		$failedRooms = $account->getFailedRoomsArray();
		if (!isset($failedRooms[$matrixRoomId])) {
			$failedRooms[$matrixRoomId] = ['attempts' => 0, 'retryAt' => $this->timeFactory->getTime() + self::FAILED_ROOM_RETRY_DELAY];
			$account->setFailedRoomsArray($failedRooms);
		}
	}

	private static function isHomeserverUnavailable(\Throwable $e): bool {
		return $e instanceof RateLimitedException
			|| ($e instanceof MatrixException && ($e->getHttpStatus() === 0 || ($e->getHttpStatus() >= 500 && $e->getHttpStatus() < 600)));
	}

	/**
	 * @param int $attempts Failed retries so far
	 */
	public static function getRetryDelay(int $attempts): int {
		return min(self::FAILED_ROOM_RETRY_DELAY << min(max($attempts, 0), 20), self::FAILED_ROOM_MAX_RETRY_DELAY);
	}

	/**
	 * Delete the mirrored rooms and invites of the account
	 */
	public function removeAccount(Account $account): void {
		foreach ($this->roomMapper->getForAccount((string)$account->getId()) as $matrixRoom) {
			$this->notificationManager->markProcessed($this->getInviteNotification($account, (string)$matrixRoom->getId()));
			$this->deleteMirror($matrixRoom);
		}
	}

	/**
	 * @param string $at Sync position after the batch
	 * @param ?string $since Sync position before the batch, null for an initial sync
	 * @param bool $skipFailingEvents Whether events that can not be mirrored are skipped, otherwise the room fails at them
	 * @return int Number of new messages
	 * @throws Exception
	 * @throws \JsonException
	 */
	protected function applyJoinedRoom(Account $account, Client $client, JoinedRoom $joined, bool $initial, string $at, ?string $since = null, bool $skipFailingEvents = false): int {
		$matrixRoom = $this->findMatrixRoom($account, $joined->roomId);
		$state = new RoomState($joined->roomId);
		$members = [];
		if ($matrixRoom !== null) {
			$members = $this->memberMapper->getForRoom((string)$matrixRoom->getId());
			$this->seedState($state, $matrixRoom, $members);
		}
		$state->applyAll($joined->stateEvents);

		if (!$state->isConversation()) {
			$this->rememberSkippedRoom($account, $joined->roomId, $matrixRoom, $state);
			return 0;
		}

		if ($matrixRoom === null) {
			$matrixRoom = new MatrixRoom();
			$matrixRoom->setAccountId((string)$account->getId());
			$matrixRoom->setMatrixRoomId($joined->roomId);
			$matrixRoom = $this->roomMapper->insert($matrixRoom);
		}
		// Incremental syncs only contain the summary when it changed
		if ($joined->heroes !== null) {
			$matrixRoom->setHeroes(json_encode($joined->heroes, JSON_THROW_ON_ERROR));
		}
		if ($joined->joinedMemberCount !== null) {
			$matrixRoom->setJoinedMemberCount($joined->joinedMemberCount);
		}
		if ($joined->invitedMemberCount !== null) {
			$matrixRoom->setInvitedMemberCount($joined->invitedMemberCount);
		}
		$matrixRoom->setName($state->name !== null ? mb_substr($state->name, 0, 255) : null);
		$matrixRoom->setTopic($state->topic);
		$matrixRoom->setCanonicalAlias($state->canonicalAlias !== null ? mb_substr($state->canonicalAlias, 0, 255) : null);
		$matrixRoom->setCreator($state->creator !== '' ? mb_substr($state->creator, 0, 255) : null);
		$matrixRoom->setCreators($state->creators !== [] ? json_encode($state->creators, JSON_THROW_ON_ERROR) : null);
		$matrixRoom->setEncrypted($state->encrypted);
		$matrixRoom->setEncryptionAlgorithm($state->encrypted ? $state->encryptionAlgorithm : null);
		$matrixRoom->setRotationPeriodMs($state->rotationPeriodMs);
		$matrixRoom->setRotationPeriodMsgs($state->rotationPeriodMsgs);
		$matrixRoom->setPowerLevels($state->powerLevels !== [] ? json_encode($state->powerLevels, JSON_THROW_ON_ERROR) : null);

		// The lazy-loading sync only brings the members it needs and none of the changes in a gap
		$joinedCount = count(array_filter($state->getMembers(), static fn (Member $member): bool => $member->isJoined()));
		if ($initial || $joined->limited || ($joined->joinedMemberCount !== null && $joined->joinedMemberCount !== $joinedCount)) {
			$matrixRoom->setMembersOutdated(true);
		}
		$now = $this->timeFactory->getTime();
		if ($matrixRoom->getMembersOutdated() && $now - $matrixRoom->getMembersFetchedAt() >= self::MEMBERS_RETRY_FETCH_COOLDOWN) {
			$matrixRoom->setMembersFetchedAt($now);
			try {
				$memberEvents = $client->getMemberEvents($joined->roomId, $at);
				$current = [];
				foreach ($memberEvents as $event) {
					$current[(string)$event->stateKey] = true;
				}
				foreach ($state->getMembers() as $mxid => $member) {
					if (!isset($current[$mxid]) && ($member->isJoined() || $member->isInvited())) {
						$memberEvents[] = new Event('', 'm.room.member', '', ['membership' => Member::LEAVE], (string)$mxid);
					}
				}
				$state->applyAll($memberEvents);
				$matrixRoom->setMembersOutdated(false);
			} catch (MatrixException $e) {
				$this->logger->info('Members of Matrix room ' . $joined->roomId . ' could not be loaded', ['exception' => $e]);
			}
		}

		$wasInvited = ($members[$account->getMxid()] ?? null)?->getMembership() === Member::INVITE;
		$members = $this->updateMembers($account, $matrixRoom, $state, $members);
		if ($wasInvited) {
			$this->notificationManager->markProcessed($this->getInviteNotification($account, (string)$matrixRoom->getId()));
		}
		$accounts = [$account->getMxid() => $account];

		$room = $this->findTalkRoom($matrixRoom);
		if ($room === null && $state->encrypted && $this->cryptoService->holdsBackEncryptedRooms($account, $client)) {
			// Other devices may not share room keys with an unverified device. The room is
			// synced again once the device is verified, then its history is loaded.
			$matrixRoom->setHeldBack(true);
			$this->roomMapper->update($matrixRoom);
			return 0;
		}
		$matrixRoom->setHeldBack(false);

		$name = $this->getName($state, $matrixRoom, $account);
		$description = mb_substr($state->topic ?? '', 0, Room::DESCRIPTION_MAXIMUM_LENGTH);
		if ($room === null) {
			// Messages are ordered by their id, so the history is loaded oldest first before new events are mirrored
			$matrixRoom->setHistoryState(MatrixRoom::HISTORY_PENDING);
			$matrixRoom->setHistoryToken(null);
			$matrixRoom->setHistoryResumeToken(null);
			$matrixRoom->setHistoryAttempts(0);
			$matrixRoom->setHistoryRetryAt(0);
		}
		$readOnly = $this->getReadOnly($matrixRoom);
		if ($room === null) {
			$room = $this->roomService->createConversation(
				Room::TYPE_GROUP,
				$name,
				objectType: Room::OBJECT_TYPE_MATRIX,
				objectId: (string)$matrixRoom->getId(),
				readOnly: $readOnly,
				permissions: self::DEFAULT_PERMISSIONS,
				description: $description,
			);
			$matrixRoom->setRoomId($room->getId());
			$this->postConversationCreated($room, $state, $account);
		} else {
			$this->roomService->setName($room, $name);
			$this->roomService->setDescription($room, $description);
			$this->roomService->setReadOnly($room, $readOnly);
			if ($room->getDefaultPermissions() !== self::DEFAULT_PERMISSIONS) {
				$this->roomService->setDefaultPermissions($room, self::DEFAULT_PERMISSIONS);
			}
		}
		$this->roomMapper->update($matrixRoom);

		$powerLevels = $state->getPowerLevels();
		$this->updateAttendees($room, $members, $accounts, $powerLevels);
		$this->updateRoles($room, $powerLevels, $accounts);
		if ($matrixRoom->getHistoryState() === MatrixRoom::HISTORY_PENDING && !$matrixRoom->getMembersOutdated()) {
			// All members are participants now, the history import job may start. With an
			// incomplete member list a later sync tries again after fetching it.
			$matrixRoom->setHistoryState(MatrixRoom::HISTORY_SEEK);
			$this->roomMapper->update($matrixRoom);
			$this->jobList->add(MatrixRoomHistoryImport::class, MatrixRoomHistoryImport::argument((string)$matrixRoom->getId()));
		}
		$this->updateAvatar($client, $room, $matrixRoom, $state, $account);

		$messages = 0;
		$gapStarted = $joined->limited && $matrixRoom->getHistoryState() === MatrixRoom::HISTORY_COMPLETE && $this->startGap($client, $matrixRoom, $since);
		if ($gapStarted) {
			try {
				$messages = $this->loadHistoryOfRoom($account, $client, $matrixRoom, $this->timeFactory->getTime() + self::GAP_LOAD_SECONDS);
			} catch (UnknownTokenException $e) {
				throw $e;
			} catch (\Throwable $e) {
				$this->logger->info('Gap of Matrix room ' . $joined->roomId . ' could not be loaded right away for ' . $account->getMxid(), ['exception' => $e]);
			}
			if ($matrixRoom->getHistoryState() !== MatrixRoom::HISTORY_COMPLETE) {
				$this->roomService->setReadOnly($room, $this->getReadOnly($matrixRoom));
			}
		}
		if ($matrixRoom->getHistoryState() !== MatrixRoom::HISTORY_COMPLETE) {
			if (in_array($matrixRoom->getHistoryState(), self::IMPORT_STATES, true)) {
				$this->pruneFoundHistory($matrixRoom, $joined->timeline);
			}
			return $messages;
		}

		if (!$gapStarted) {
			// Otherwise loading the gap reached the events of the timeline
			$messages += $this->applyTimeline($account, $client, $room, $matrixRoom, $joined->timeline, $members, $accounts, $initial, $skipFailingEvents);
		}
		$this->applyReadReceipts($room, $matrixRoom, $joined->readReceipts, $accounts);
		return $messages;
	}

	/**
	 * Load the events the sync skipped like the history, from the position
	 * before the batch or after the last mirrored event
	 *
	 * @return bool Whether there is a position to load the gap from, otherwise the
	 *              events in the gap are missing and the timeline is mirrored
	 * @throws MatrixException
	 */
	protected function startGap(Client $client, MatrixRoom $matrixRoom, ?string $since): bool {
		$token = $since;
		if ($token === null) {
			$newest = $this->eventMapMapper->findNewest((string)$matrixRoom->getId());
			if ($newest === null) {
				return false;
			}
			try {
				$token = $client->getTokenAfter($matrixRoom->getMatrixRoomId(), $newest->getEventId());
			} catch (MatrixException $e) {
				if ($e->getHttpStatus() !== 404) {
					throw $e;
				}
				// Purged or not visible anymore, the room would fail at it on every sync
				$this->logger->warning('Gap of Matrix room ' . $matrixRoom->getMatrixRoomId() . ' is not loaded, the last mirrored event ' . $newest->getEventId() . ' is not available anymore', ['exception' => $e]);
				return false;
			}
			if ($token === null) {
				$this->logger->warning('Gap of Matrix room ' . $matrixRoom->getMatrixRoomId() . ' is not loaded, the homeserver gave no position after the last mirrored event ' . $newest->getEventId());
				return false;
			}
		}
		$matrixRoom->setHistoryState(MatrixRoom::HISTORY_GAP);
		$matrixRoom->setHistoryToken($token);
		$matrixRoom->setHistoryAttempts(0);
		$matrixRoom->setHistoryRetryAt(0);
		$this->roomMapper->update($matrixRoom);
		return true;
	}

	/**
	 * Decrypt and mirror events and ask for the room keys that are missing
	 *
	 * @param list<Event> $timeline
	 * @param array<string, MatrixMember> $members
	 * @param array<string, Account> $accounts
	 * @return int Number of new messages
	 */
	protected function applyTimeline(Account $account, Client $client, Room $room, MatrixRoom $matrixRoom, array $timeline, array $members, array $accounts, bool $silent, bool $skipFailingEvents): int {
		$matrixRoomId = $matrixRoom->getMatrixRoomId();
		$timeline = array_map(fn (Event $event): Event => $event->type === 'm.room.encrypted'
			? $this->cryptoService->decryptRoomEvent($account, $client, $matrixRoomId, $event) ?? $event
			: $event, $timeline);
		$messages = $this->messageSyncService->apply($room, $matrixRoom, $timeline, $members, $accounts, $silent, $skipFailingEvents);
		$fromBackup = $this->cryptoService->requestRoomKeys($account, $client, $matrixRoomId, array_values(array_filter($timeline, static fn (Event $event): bool => $event->type === 'm.room.encrypted')));
		$this->decryptWaitingEvents($account, $client, $fromBackup);
		return $messages;
	}

	/**
	 * Dated when the Matrix room was created, before all of its events, so the
	 * history loaded afterwards is ordered after it by time as well as by id.
	 * The conversation is never empty, clients start polling from this message.
	 */
	protected function postConversationCreated(Room $room, RoomState $state, Account $account): void {
		[$actorType, $actorId] = match ($state->creator) {
			'' => [Attendee::ACTOR_GUESTS, Attendee::ACTOR_ID_CLI],
			$account->getMxid() => [Attendee::ACTOR_USERS, $account->getUserId()],
			default => [Attendee::ACTOR_MATRIX, $state->creator],
		};
		$this->chatManager->addSystemMessage(
			$room,
			null,
			$actorType,
			$actorId,
			json_encode(['message' => 'conversation_created', 'parameters' => []], JSON_THROW_ON_ERROR),
			$this->timeFactory->getDateTime('@' . intdiv($state->createdAt, 1000)),
			false,
			silent: true,
		);
	}

	/**
	 * Messages to encrypted rooms need the sodium extension, and messages
	 * sent while the history is loaded would be ordered before it
	 */
	protected function getReadOnly(MatrixRoom $matrixRoom): int {
		$encryptedWithoutSodium = $matrixRoom->getEncrypted() && !$this->cryptoService->isAvailable();
		return $encryptedWithoutSodium || $matrixRoom->getHistoryState() !== MatrixRoom::HISTORY_COMPLETE ? Room::READ_ONLY : Room::READ_WRITE;
	}

	/**
	 * Whether rooms of the account are due to load events of their history
	 *
	 * @param list<int> $states {@see self::IMPORT_STATES} or {@see self::GAP_STATES}
	 */
	public function hasHistoryToLoad(Account $account, array $states): bool {
		return $this->roomMapper->getLoadingHistory((string)$account->getId(), $states, $this->timeFactory->getTime(), 1) !== [];
	}

	/**
	 * Load the history of rooms oldest first, page by page, until the
	 * newest event is reached or the deadline passed. The start of the
	 * history of a new conversation is searched backwards first, the events
	 * found on the way are stored and mirrored from there. The position is
	 * kept after every page, so a later run continues there.
	 *
	 * @param list<int> $states {@see self::IMPORT_STATES} or {@see self::GAP_STATES}
	 * @return array{rooms: int, messages: int, failed: int}
	 * @throws UnknownTokenException
	 */
	public function loadHistory(Account $account, Client $client, int $deadline, array $states): array {
		$stats = ['rooms' => 0, 'messages' => 0, 'failed' => 0];
		$matrixRooms = $this->roomMapper->getLoadingHistory((string)$account->getId(), $states, $this->timeFactory->getTime(), self::HISTORY_ROOMS_PER_RUN);
		foreach ($matrixRooms as $matrixRoom) {
			if ($this->timeFactory->getTime() >= $deadline) {
				break;
			}
			$result = $this->loadRoomHistory($account, $client, $matrixRoom, $deadline);
			$stats['messages'] += $result['messages'];
			$stats['rooms'] += $result['loaded'] ? 1 : 0;
			$stats['failed'] += $result['failed'] ? 1 : 0;
			if ($result['unavailable']) {
				break;
			}
		}
		return $stats;
	}

	/**
	 * Load the history of one room until the deadline, failures are retried later.
	 * An import that failed more than {@see self::HISTORY_RETRIES} times in a row is
	 * not retried anymore. Gaps are, the conversation was in use before.
	 *
	 * Unavailable means the homeserver is unavailable, the other rooms wait as well.
	 *
	 * @return array{messages: int, loaded: bool, failed: bool, unavailable: bool}
	 * @throws UnknownTokenException
	 */
	public function loadRoomHistory(Account $account, Client $client, MatrixRoom $matrixRoom, int $deadline): array {
		$result = ['messages' => 0, 'loaded' => false, 'failed' => false, 'unavailable' => false];
		$now = $this->timeFactory->getTime();
		try {
			$result['messages'] = $this->loadHistoryOfRoom($account, $client, $matrixRoom, $deadline);
			$result['loaded'] = true;
		} catch (UnknownTokenException $e) {
			throw $e;
		} catch (LockedException $e) {
			// The sync uses the keys of the account at the same time, no failure of the room
			$this->logger->info('History of Matrix room ' . $matrixRoom->getMatrixRoomId() . ' is loaded later for ' . $account->getMxid() . ', the keys of the account are in use', ['exception' => $e]);
			$matrixRoom->setHistoryRetryAt($now + self::FAILED_ROOM_RETRY_DELAY);
			$this->roomMapper->update($matrixRoom);
		} catch (\Throwable $e) {
			$result['failed'] = true;
			$result['unavailable'] = self::isHomeserverUnavailable($e);
			$import = in_array($matrixRoom->getHistoryState(), self::IMPORT_STATES, true);
			$attempts = $matrixRoom->getHistoryAttempts();
			// Rate limits are expected while importing, and an unavailable homeserver is no failure of the events in a gap
			if (!$result['unavailable'] || ($import && !$e instanceof RateLimitedException)) {
				$attempts = min($attempts + 1, 1000);
			}
			$message = 'History of Matrix room ' . $matrixRoom->getMatrixRoomId() . ' could not be loaded for ' . $account->getMxid() . ($result['unavailable'] ? ', the homeserver is unavailable' : '');
			if ($import && $attempts > self::HISTORY_RETRIES) {
				$this->logger->error($message . '. The import stops, restart it with "occ talk:matrix-account:sync ' . $account->getUserId() . '" or leave and join the room again', ['exception' => $e]);
			} elseif ($result['unavailable']) {
				$this->logger->warning($message, ['exception' => $e]);
			} else {
				$this->logger->error($message, ['exception' => $e]);
			}
			$matrixRoom->setHistoryAttempts($attempts);
			$matrixRoom->setHistoryRetryAt($now + ($import ? self::HISTORY_RETRY_DELAY : self::getRetryDelay($attempts)));
			$this->roomMapper->update($matrixRoom);
		}
		return $result;
	}

	/**
	 * @return int Number of new messages
	 * @throws \Throwable
	 */
	protected function loadHistoryOfRoom(Account $account, Client $client, MatrixRoom $matrixRoom, int $deadline): int {
		$room = $this->findTalkRoom($matrixRoom);
		if ($room === null) {
			$this->finishHistory($matrixRoom, null, $account);
			return 0;
		}
		$members = $this->memberMapper->getForRoom((string)$matrixRoom->getId());
		$accounts = [$account->getMxid() => $account];
		$messageCount = 0;
		do {
			if ($matrixRoom->getHistoryState() === MatrixRoom::HISTORY_SEEK) {
				if (!$this->seekHistoryStart($account, $client, $matrixRoom)) {
					return $messageCount;
				}
				continue;
			}
			$import = $matrixRoom->getHistoryState() === MatrixRoom::HISTORY_IMPORT;
			// The search resets the attempts, waiting for the homeserver is no failure of the events
			$skipFailingEvents = $matrixRoom->getHistoryAttempts() >= self::FAILED_ROOM_SKIP_EVENTS_AFTER;
			if ($import) {
				$staged = $this->applyFoundHistory($account, $client, $room, $matrixRoom, $members, $accounts, $skipFailingEvents);
				if ($staged !== null) {
					$messageCount += $staged;
					continue;
				}
			}
			$page = $client->getMessages($matrixRoom->getMatrixRoomId(), $matrixRoom->getHistoryToken(), self::HISTORY_PAGE_SIZE, true);
			$this->logger->debug('History page of Matrix room ' . $matrixRoom->getMatrixRoomId() . ' for ' . $account->getMxid() . ' from ' . ($matrixRoom->getHistoryToken() ?? 'the start')
				. ': ' . count($page['events']) . ' events, last ' . ($page['events'] === [] ? 'none' : $page['events'][count($page['events']) - 1]->eventId) . ', end ' . ($page['end'] ?? 'none'));
			$messageCount += $this->applyTimeline($account, $client, $room, $matrixRoom, $page['events'], $members, $accounts, $import, $skipFailingEvents);
			if ($import) {
				$this->markRead($room, $account);
			}
			// Pages can be empty when the homeserver hides their events from the user, only a missing end is the end.
			// The same token again means the homeserver does not move on.
			if ($page['end'] === null || $page['end'] === $matrixRoom->getHistoryToken()) {
				if ($import) {
					$this->handOverToSync($matrixRoom, $account);
				} else {
					$this->finishHistory($matrixRoom, $room, $account);
				}
				return $messageCount;
			}
			$matrixRoom->setHistoryToken($page['end']);
			$matrixRoom->setHistoryAttempts(0);
			$this->roomMapper->update($matrixRoom);
		} while ($this->timeFactory->getTime() < $deadline);
		return $messageCount;
	}

	/**
	 * Go back one page from the newest event. The events are only stored so the
	 * homeserver fetches the ones it does not have yet from other servers, they
	 * are mirrored oldest first afterwards. Paginating forwards from the start
	 * of the room instead only returns the events the homeserver already has.
	 *
	 * Only the creation of the room is certainly the start: homeservers also
	 * return no further page when they could not fetch older events from other
	 * servers, so they are asked again later. When the history is only visible
	 * since joining or being invited, it ends before the creation anyway.
	 *
	 * @return bool Whether the search goes on, false when the homeserver is asked again later
	 * @throws MatrixException
	 * @throws \JsonException
	 */
	protected function seekHistoryStart(Account $account, Client $client, MatrixRoom $matrixRoom): bool {
		$token = $matrixRoom->getHistoryToken();
		$page = $client->getMessages($matrixRoom->getMatrixRoomId(), $token, self::HISTORY_PAGE_SIZE);
		$this->logger->debug('History search of Matrix room ' . $matrixRoom->getMatrixRoomId() . ' for ' . $account->getMxid() . ' from ' . ($token ?? 'the newest event')
			. ': ' . count($page['events']) . ' events, oldest ' . ($page['events'] === [] ? 'none' : $page['events'][count($page['events']) - 1]->eventId) . ', end ' . ($page['end'] ?? 'none'));
		if ($token === null) {
			// The sync skips the timeline until the import is done, the import continues
			// here after the found events with the ones that arrived meanwhile
			$matrixRoom->setHistoryResumeToken($page['start']);
		}
		$created = array_filter($page['events'], static fn (Event $event): bool => $event->type === 'm.room.create' && $event->stateKey === '') !== [];
		if (!$created && $page['end'] !== null && $page['end'] !== $token) {
			$this->historyEventMapper->add((string)$matrixRoom->getId(), $page['events']);
			$matrixRoom->setHistoryToken($page['end']);
			$matrixRoom->setHistoryAttempts(0);
			$this->roomMapper->update($matrixRoom);
			return true;
		}

		$attempts = $matrixRoom->getHistoryAttempts();
		if (!$created && $attempts < self::HISTORY_RETRIES
			&& !in_array($client->getHistoryVisibility($matrixRoom->getMatrixRoomId()), ['invited', 'joined'], true)) {
			// The same page is loaded again then, it is stored once the search goes on
			$matrixRoom->setHistoryAttempts($attempts + 1);
			$matrixRoom->setHistoryRetryAt($this->timeFactory->getTime() + self::HISTORY_RETRY_DELAY);
			$this->roomMapper->update($matrixRoom);
			$this->logger->debug('History of Matrix room ' . $matrixRoom->getMatrixRoomId() . ' ends before its creation for ' . $account->getMxid() . ', the homeserver is asked again later');
			return false;
		}

		$this->historyEventMapper->add((string)$matrixRoom->getId(), $page['events']);
		$matrixRoom->setHistoryState(MatrixRoom::HISTORY_IMPORT);
		$matrixRoom->setHistoryToken($matrixRoom->getHistoryResumeToken());
		$matrixRoom->setHistoryResumeToken(null);
		$matrixRoom->setHistoryAttempts(0);
		$matrixRoom->setHistoryRetryAt(0);
		$this->roomMapper->update($matrixRoom);
		$this->logger->debug('Start of the history of Matrix room ' . $matrixRoom->getMatrixRoomId() . ' is found for ' . $account->getMxid()
			. ($created ? ' at its creation' : ' without its creation') . ', the found events are mirrored, then the import continues from ' . ($matrixRoom->getHistoryToken() ?? 'the start'));
		return true;
	}

	/**
	 * Mirror the next events found by the search of the history, oldest first
	 *
	 * @param array<string, MatrixMember> $members
	 * @param array<string, Account> $accounts
	 * @return ?int Number of new messages, null when all found events are mirrored
	 * @throws \JsonException
	 */
	protected function applyFoundHistory(Account $account, Client $client, Room $room, MatrixRoom $matrixRoom, array $members, array $accounts, bool $skipFailingEvents): ?int {
		$historyEvents = $this->historyEventMapper->getOldest((string)$matrixRoom->getId(), self::HISTORY_PAGE_SIZE);
		if ($historyEvents === []) {
			return null;
		}
		$events = array_map(static fn (HistoryEvent $historyEvent): Event => Event::fromArray((array)json_decode($historyEvent->getEvent(), true, 512, JSON_THROW_ON_ERROR)), $historyEvents);
		$messages = $this->applyTimeline($account, $client, $room, $matrixRoom, $events, $members, $accounts, true, $skipFailingEvents);
		$this->markRead($room, $account);
		$this->historyEventMapper->deleteUpTo((string)$matrixRoom->getId(), $historyEvents[count($historyEvents) - 1]);
		if ($matrixRoom->getHistoryAttempts() !== 0) {
			$matrixRoom->setHistoryAttempts(0);
			$this->roomMapper->update($matrixRoom);
		}
		$this->logger->debug('Found history of Matrix room ' . $matrixRoom->getMatrixRoomId() . ' for ' . $account->getMxid() . ': ' . count($events) . ' events mirrored up to ' . $events[count($events) - 1]->eventId);
		return $messages;
	}

	/**
	 * The redactions in the skipped timeline remove the content of the events the
	 * search found, before the import mirrors them. The import only reaches the
	 * redactions themselves after all found events.
	 *
	 * @param list<Event> $timeline
	 * @throws \JsonException
	 */
	protected function pruneFoundHistory(MatrixRoom $matrixRoom, array $timeline): void {
		$redactedBy = [];
		foreach ($timeline as $event) {
			if ($event->type === 'm.room.redaction' && $event->redacts !== null) {
				$redactedBy[$event->redacts][] = $event->sender;
			}
		}
		if ($redactedBy === []) {
			return;
		}

		$historyEvents = $this->historyEventMapper->getByEventIds((string)$matrixRoom->getId(), array_keys($redactedBy));
		foreach ($historyEvents as $historyEvent) {
			$event = Event::fromArray((array)json_decode($historyEvent->getEvent(), true, 512, JSON_THROW_ON_ERROR));
			if ($event->content === [] || ($event->isState() && !in_array($event->type, RoomStateMessages::EVENT_TYPES, true))) {
				continue;
			}
			$allowed = array_filter($redactedBy[$event->eventId] ?? [], static fn (string $userId): bool => $matrixRoom->canRedact($userId, $event->sender));
			if ($allowed === []) {
				continue;
			}
			// Like the homeserver returns a redacted event, encrypted ones lose their ciphertext
			$pruned = new Event($event->eventId, $event->type, $event->sender, [], $event->stateKey, $event->originServerTs, $event->redacts, redacted: true);
			$historyEvent->setEvent(json_encode($pruned->toArray(), JSON_THROW_ON_ERROR));
			$this->historyEventMapper->update($historyEvent);
		}
	}

	/**
	 * The import reached the newest event. The sync skipped the timeline of the room
	 * meanwhile, it loads the events since the last page as a gap under its lock, so
	 * none is lost between the import and the sync. Events of the last page that are
	 * loaded again are already mirrored.
	 */
	protected function handOverToSync(MatrixRoom $matrixRoom, Account $account): void {
		$matrixRoom->setHistoryState(MatrixRoom::HISTORY_GAP);
		$matrixRoom->setHistoryAttempts(0);
		$matrixRoom->setHistoryRetryAt(0);
		$this->roomMapper->update($matrixRoom);
		$this->logger->debug('History of Matrix room ' . $matrixRoom->getMatrixRoomId() . ' is imported for ' . $account->getMxid() . ', the sync loads the events since then');
	}

	/**
	 * The newest event was reached, the sync mirrors the events from now on
	 */
	protected function finishHistory(MatrixRoom $matrixRoom, ?Room $room, Account $account): void {
		$matrixRoom->setHistoryState(MatrixRoom::HISTORY_COMPLETE);
		$matrixRoom->setHistoryToken(null);
		$matrixRoom->setHistoryAttempts(0);
		$matrixRoom->setHistoryRetryAt(0);
		$this->roomMapper->update($matrixRoom);
		if ($room !== null) {
			$this->roomService->setReadOnly($room, $this->getReadOnly($matrixRoom));
		}
		$this->logger->debug('History of Matrix room ' . $matrixRoom->getMatrixRoomId() . ' is loaded for ' . $account->getMxid());
	}

	/**
	 * Move the read marker of the user of the account to the newest message
	 */
	protected function markRead(Room $room, Account $account): void {
		try {
			$participant = $this->participantService->getParticipantByActor($room, Attendee::ACTOR_USERS, $account->getUserId());
		} catch (ParticipantNotFoundException) {
			return;
		}
		if ($participant->getAttendee()->getLastReadMessage() < $room->getLastMessageId()) {
			$this->participantService->updateLastReadMessage($participant, $room->getLastMessageId());
		}
	}

	/**
	 * Replace the placeholders of messages that were encrypted with room keys that arrived now
	 *
	 * @param list<array{0: string, 1: string}> $roomKeys Matrix room id and session id of the new room keys
	 * @return int Rooms that failed
	 */
	public function decryptWaitingEvents(Account $account, Client $client, array $roomKeys): int {
		$sessionsByRoom = [];
		foreach ($roomKeys as [$roomId, $sessionId]) {
			$sessionsByRoom[$roomId][$sessionId] = true;
		}

		$failed = 0;
		foreach ($sessionsByRoom as $roomId => $sessions) {
			try {
				$this->decryptWaitingEventsOfRoom($account, $client, (string)$roomId, $sessions);
			} catch (\Throwable $e) {
				$failed++;
				$this->logger->error('Waiting events of Matrix room ' . $roomId . ' could not be decrypted for ' . $account->getMxid(), ['exception' => $e]);
			}
		}
		return $failed;
	}

	/**
	 * @param array<string, true> $sessions Session ids of the new room keys
	 */
	protected function decryptWaitingEventsOfRoom(Account $account, Client $client, string $matrixRoomId, array $sessions): void {
		$matrixRoom = $this->findMatrixRoom($account, $matrixRoomId);
		$room = $matrixRoom !== null ? $this->findTalkRoom($matrixRoom) : null;
		if ($matrixRoom === null || $room === null) {
			return;
		}
		foreach (array_keys($sessions) as $sessionId) {
			// The device that created the session may have sent it after messages were decrypted with a copy
			foreach ($this->cryptoService->getAuthenticatedSenders($account, $matrixRoomId, (string)$sessionId) as $senderKey => $sender) {
				$this->eventMapMapper->markAuthenticated((string)$matrixRoom->getId(), (string)$sessionId, (string)$senderKey, $sender);
			}
		}
		$eventMaps = array_filter(
			$this->eventMapMapper->findWaitingForKey((string)$matrixRoom->getId()),
			static fn (EventMap $eventMap): bool => isset($sessions[(string)$eventMap->getMegolmSession()]),
		);
		if ($eventMaps === []) {
			return;
		}

		$members = $this->memberMapper->getForRoom((string)$matrixRoom->getId());
		$accounts = [$account->getMxid() => $account];
		foreach ($eventMaps as $eventMap) {
			$encrypted = self::waitingEvent($eventMap);
			$event = $this->cryptoService->decryptRoomEvent($account, $client, $matrixRoomId, $encrypted);
			if ($event !== null) {
				$this->messageSyncService->applyDecrypted($room, $matrixRoom, $eventMap, $event, $members, $accounts);
			}
		}
	}

	/**
	 * Move the read marker of members forward to the event they read
	 *
	 * @param array<string, list<string>> $readReceipts Matrix user ids indexed by event id
	 * @param array<string, Account> $accounts Linked accounts of the members, indexed by Matrix user id
	 */
	protected function applyReadReceipts(Room $room, MatrixRoom $matrixRoom, array $readReceipts, array $accounts): void {
		foreach ($readReceipts as $eventId => $userIds) {
			$commentId = $this->eventMapMapper->findByEventId((string)$matrixRoom->getId(), $eventId)?->getCommentId();
			if ($commentId === null) {
				continue;
			}
			foreach ($userIds as $userId) {
				[$actorType, $actorId] = isset($accounts[$userId])
					? [Attendee::ACTOR_USERS, $accounts[$userId]->getUserId()]
					: [Attendee::ACTOR_MATRIX, $userId];
				try {
					$participant = $this->participantService->getParticipantByActor($room, $actorType, $actorId);
				} catch (ParticipantNotFoundException) {
					continue;
				}
				if ($participant->getAttendee()->getLastReadMessage() < $commentId) {
					$this->participantService->updateLastReadMessage($participant, $commentId);
				}
			}
		}
	}

	/**
	 * Mirror the notification settings of the Matrix rooms to the conversations of the user
	 *
	 * @param array<string, mixed> $pushRules
	 */
	protected function applyPushRules(Account $account, array $pushRules): void {
		foreach ($this->memberMapper->getForAccount((string)$account->getId()) as $member) {
			if ($member->getMembership() !== Member::JOIN) {
				continue;
			}
			$matrixRoom = $this->roomMapper->getById($member->getMatrixRoomId());
			$room = $this->findTalkRoom($matrixRoom);
			if ($room === null) {
				continue;
			}
			try {
				$attendee = $this->participantService->getParticipantByActor($room, Attendee::ACTOR_USERS, $account->getUserId())->getAttendee();
			} catch (ParticipantNotFoundException) {
				continue;
			}
			$level = self::getNotificationLevel($pushRules, $matrixRoom->getMatrixRoomId());
			if ($attendee->getNotificationLevel() !== $level) {
				// Not through the participant service, which does not allow going back to the default
				$attendee->setNotificationLevel($level);
				$this->attendeeMapper->update($attendee);
			}
		}
	}

	/**
	 * Muted rooms have an override rule, rooms with all or only mentions a
	 * room rule that notifies or not. The rules are named after the room.
	 *
	 * @param array<string, mixed> $pushRules
	 * @return Participant::NOTIFY_*
	 */
	public static function getNotificationLevel(array $pushRules, string $roomId): int {
		foreach (['override', 'room'] as $kind) {
			foreach (is_array($pushRules['global'][$kind] ?? null) ? $pushRules['global'][$kind] : [] as $rule) {
				if (!is_array($rule) || ($rule['rule_id'] ?? null) !== $roomId || ($rule['enabled'] ?? true) === false) {
					continue;
				}
				$notifies = in_array('notify', is_array($rule['actions'] ?? null) ? $rule['actions'] : [], true);
				if ($kind === 'room') {
					return $notifies ? Participant::NOTIFY_ALWAYS : Participant::NOTIFY_MENTION;
				}
				if (!$notifies) {
					return Participant::NOTIFY_NEVER;
				}
			}
		}
		return Participant::NOTIFY_DEFAULT;
	}

	/**
	 * The account left the room, was removed or declined the invite
	 */
	public function leaveRoom(Account $account, string $matrixRoomId): void {
		$matrixRoom = $this->findMatrixRoom($account, $matrixRoomId);
		if ($matrixRoom === null) {
			return;
		}

		$this->notificationManager->markProcessed($this->getInviteNotification($account, (string)$matrixRoom->getId()));
		$this->deleteMirror($matrixRoom);
	}

	/**
	 * Remember the invite and notify the user, the conversation is created once they joined
	 *
	 * @param list<Event> $strippedState
	 */
	protected function applyInvite(Account $account, string $matrixRoomId, array $strippedState): void {
		$state = new RoomState($matrixRoomId);
		$state->applyAll($strippedState);
		$invite = $state->getMembers()[$account->getMxid()] ?? null;
		if (!$state->isConversation() || $invite === null || !$invite->isInvited()) {
			return;
		}

		$matrixRoom = $this->findMatrixRoom($account, $matrixRoomId);
		if ($matrixRoom === null) {
			$matrixRoom = new MatrixRoom();
			$matrixRoom->setAccountId((string)$account->getId());
			$matrixRoom->setMatrixRoomId($matrixRoomId);
			$matrixRoom->setName($state->name !== null ? mb_substr($state->name, 0, 255) : null);
			$matrixRoom->setCanonicalAlias($state->canonicalAlias !== null ? mb_substr($state->canonicalAlias, 0, 255) : null);
			$matrixRoom = $this->roomMapper->insert($matrixRoom);
		}

		$member = $this->memberMapper->getForRoom((string)$matrixRoom->getId())[$account->getMxid()] ?? null;
		if ($member?->getMembership() === Member::INVITE || $member?->getMembership() === Member::JOIN) {
			return;
		}
		if ($member === null) {
			$member = new MatrixMember();
			$member->setMatrixRoomId((string)$matrixRoom->getId());
			$member->setMxid($account->getMxid());
		}
		$member->setMembership(Member::INVITE);
		$member->setAccountId((string)$account->getId());
		$member->getId() === null ? $this->memberMapper->insert($member) : $this->memberMapper->update($member);

		$inviter = '';
		foreach ($strippedState as $event) {
			if ($event->type === 'm.room.member' && $event->stateKey === $account->getMxid()) {
				$inviter = $event->sender;
			}
		}
		$inviterName = ($state->getMembers()[$inviter] ?? null)?->getName() ?? $inviter;

		$notification = $this->getInviteNotification($account, (string)$matrixRoom->getId());
		$notification->setDateTime($this->timeFactory->getDateTime())
			->setSubject('matrix_invite', [
				'inviter' => $inviter,
				'inviterName' => $inviterName,
				'roomName' => $state->name ?? $state->canonicalAlias ?? $inviterName,
			]);
		$this->notificationManager->notify($notification);
	}

	/**
	 * @param string $matrixRoomId Id of the MatrixRoom entity
	 */
	protected function getInviteNotification(Account $account, string $matrixRoomId): INotification {
		return $this->notificationManager->createNotification()
			->setApp('spreed')
			->setUser($account->getUserId())
			->setObject('matrix_invite', $matrixRoomId);
	}

	/**
	 * Keep the type of a room that is not mirrored, incremental syncs do not
	 * contain m.room.create again. An invite from before the type was known
	 * is dropped.
	 * @throws Exception
	 */
	protected function rememberSkippedRoom(Account $account, string $matrixRoomId, ?MatrixRoom $matrixRoom, RoomState $state): void {
		if ($matrixRoom === null) {
			$matrixRoom = new MatrixRoom();
			$matrixRoom->setAccountId((string)$account->getId());
			$matrixRoom->setMatrixRoomId($matrixRoomId);
			$matrixRoom->setRoomType(mb_substr((string)$state->roomType, 0, 255));
			$this->roomMapper->insert($matrixRoom);
			return;
		}
		if ($matrixRoom->getRoomType() === null) {
			$this->notificationManager->markProcessed($this->getInviteNotification($account, (string)$matrixRoom->getId()));
			$this->memberMapper->deleteForRoom((string)$matrixRoom->getId());
			$matrixRoom->setRoomType(mb_substr((string)$state->roomType, 0, 255));
			$this->roomMapper->update($matrixRoom);
		}
	}

	/**
	 * The conversation only belongs to the account, so it is deleted with the mirror
	 * @throws Exception
	 */
	protected function deleteMirror(MatrixRoom $matrixRoom): void {
		$room = $this->findTalkRoom($matrixRoom);
		$this->deleteMirrorData($matrixRoom);
		if ($room !== null) {
			$this->roomService->deleteRoom($room);
		}
	}

	/**
	 * @throws Exception
	 * @throws \JsonException
	 */
	public function forgetMirror(Account $account, MatrixRoom $matrixRoom): void {
		$this->deleteMirrorData($matrixRoom);
		$failedRooms = $account->getFailedRoomsArray();
		$failedRooms[$matrixRoom->getMatrixRoomId()] = ['attempts' => 0, 'retryAt' => 0];
		$account->setFailedRoomsArray($failedRooms);
	}

	/**
	 * @throws Exception
	 */
	protected function deleteMirrorData(MatrixRoom $matrixRoom): void {
		$this->memberMapper->deleteForRoom((string)$matrixRoom->getId());
		$this->eventMapMapper->deleteForRoom((string)$matrixRoom->getId());
		$this->historyEventMapper->deleteForRoom((string)$matrixRoom->getId());
		$this->jobList->remove(MatrixRoomHistoryImport::class, MatrixRoomHistoryImport::argument((string)$matrixRoom->getId()));
		$this->roomMapper->delete($matrixRoom);
	}

	/**
	 * Restore the state known from earlier syncs, incremental syncs only
	 * contain the changes
	 *
	 * @param array<string, MatrixMember> $members
	 */
	protected function seedState(RoomState $state, MatrixRoom $matrixRoom, array $members): void {
		$events = [];
		if ($matrixRoom->getName() !== null) {
			$events[] = new Event('', 'm.room.name', '', ['name' => $matrixRoom->getName()], '');
		}
		if ($matrixRoom->getTopic() !== null) {
			$events[] = new Event('', 'm.room.topic', '', ['topic' => $matrixRoom->getTopic()], '');
		}
		if ($matrixRoom->getCanonicalAlias() !== null) {
			$events[] = new Event('', 'm.room.canonical_alias', '', ['alias' => $matrixRoom->getCanonicalAlias()], '');
		}
		if ($matrixRoom->getCreator() !== null || $matrixRoom->getRoomType() !== null) {
			$creators = $matrixRoom->getCreatorsArray();
			$content = $creators !== []
				? ['room_version' => '12', 'additional_creators' => array_slice($creators, 1)]
				: ['creator' => (string)$matrixRoom->getCreator()];
			if ($matrixRoom->getRoomType() !== null) {
				$content['type'] = $matrixRoom->getRoomType();
			}
			$events[] = new Event('', 'm.room.create', $creators[0] ?? (string)$matrixRoom->getCreator(), $content, '');
		}
		if ($matrixRoom->getEncrypted()) {
			$events[] = new Event('', 'm.room.encryption', '', array_filter([
				'algorithm' => $matrixRoom->getEncryptionAlgorithm(),
				'rotation_period_ms' => $matrixRoom->getRotationPeriodMs(),
				'rotation_period_msgs' => $matrixRoom->getRotationPeriodMsgs(),
			], static fn (string|int|null $value): bool => $value !== null), '');
		}
		if ($matrixRoom->getPowerLevels() !== null) {
			$events[] = new Event('', 'm.room.power_levels', '', $matrixRoom->getPowerLevelsArray(), '');
		}
		if ($matrixRoom->getAvatarUrl() !== null) {
			$events[] = new Event('', 'm.room.avatar', '', ['url' => $matrixRoom->getAvatarUrl()], '');
		}
		foreach ($members as $member) {
			$events[] = new Event('', 'm.room.member', '', array_filter([
				'membership' => $member->getMembership(),
				'displayname' => $member->getDisplayName(),
				'avatar_url' => $member->getAvatarUrl(),
			], static fn (?string $value): bool => $value !== null), $member->getMxid());
		}
		$state->applyAll($events);
	}

	/**
	 * @param array<string, MatrixMember> $members
	 * @return array<string, MatrixMember>
	 */
	protected function updateMembers(Account $account, MatrixRoom $matrixRoom, RoomState $state, array $members): array {
		foreach ($state->getMembers() as $mxid => $stateMember) {
			$mxid = (string)$mxid;
			$member = $members[$mxid] ?? null;
			if ($member === null) {
				$member = new MatrixMember();
				$member->setMatrixRoomId((string)$matrixRoom->getId());
				$member->setMxid($mxid);
			}
			$member->setMembership($stateMember->membership);
			$member->setDisplayName($stateMember->displayName !== null ? mb_substr($stateMember->displayName, 0, 255) : null);
			$member->setAvatarUrl($stateMember->avatarUrl !== null ? mb_substr($stateMember->avatarUrl, 0, 255) : null);
			$member->setAccountId($mxid === $account->getMxid() ? (string)$account->getId() : null);

			if ($member->getId() === null) {
				$members[$mxid] = $this->memberMapper->insert($member);
			} elseif ($member->getUpdatedFields() !== []) {
				$this->memberMapper->update($member);
			}
		}
		return $members;
	}

	/**
	 * Unnamed rooms are named after their members as seen by the account
	 */
	protected function getName(RoomState $state, MatrixRoom $matrixRoom, Account $account): string {
		$name = NameCalculator::calculate(
			$state,
			$account->getMxid(),
			$matrixRoom->getHeroesArray(),
			$matrixRoom->getJoinedMemberCount(),
			$matrixRoom->getInvitedMemberCount(),
			fn (string $text): string => match ($text) {
				'Empty room' => $this->l->t('Empty room'),
				// TRANSLATORS %s is the list of former members of a Matrix room
				'Empty room (was %s)' => $this->l->t('Empty room (was %s)'),
				// TRANSLATORS %1$s is a list of names, %2$d the number of further members of a Matrix room
				'%1$s and %2$d others' => $this->l->t('%1$s and %2$d others'),
				// TRANSLATORS Separator before the last name of a list, e.g. "Alice, Bob and Carol"
				' and ' => $this->l->t(' and '),
				default => $text,
			},
		);
		return mb_substr($name, 0, 255);
	}

	/**
	 * @param array<string, MatrixMember> $members
	 * @param array<string, Account> $accounts
	 */
	protected function updateAttendees(Room $room, array $members, array $accounts, PowerLevels $powerLevels): void {
		$expected = [];
		foreach ($members as $mxid => $member) {
			if ($member->getMembership() !== Member::JOIN) {
				continue;
			}
			$account = $accounts[$mxid] ?? null;
			if ($account !== null) {
				$expected[Attendee::ACTOR_USERS . '/' . $account->getUserId()] = [Attendee::ACTOR_USERS, $account->getUserId(), $member];
			} else {
				$expected[Attendee::ACTOR_MATRIX . '/' . $mxid] = [Attendee::ACTOR_MATRIX, (string)$mxid, $member];
			}
		}

		foreach ($this->participantService->getParticipantsForRoom($room) as $participant) {
			$attendee = $participant->getAttendee();
			$key = $attendee->getActorType() . '/' . $attendee->getActorId();
			if (isset($expected[$key])) {
				$this->updateDisplayName($attendee, $expected[$key][2]);
				unset($expected[$key]);
			} elseif (in_array($attendee->getActorType(), [Attendee::ACTOR_USERS, Attendee::ACTOR_MATRIX], true)) {
				$this->participantService->removeAttendee($room, $participant, AAttendeeRemovedEvent::REASON_REMOVED);
			}
		}

		$this->participantService->addUsers($room, array_values(array_map(static fn (array $entry): array => [
			'actorType' => $entry[0],
			'actorId' => $entry[1],
			'displayName' => self::getMemberName($entry[2]),
			'participantType' => self::getParticipantType($powerLevels->getUserLevel($entry[2]->getMxid())),
		], $expected)));
	}

	/**
	 * Administrators become owners and Matrix moderators become moderators. Users
	 * who may not send messages or reactions in the Matrix room lose the
	 * permission in the conversation.
	 *
	 * @param array<string, Account> $accounts
	 */
	protected function updateRoles(Room $room, PowerLevels $powerLevels, array $accounts): void {
		$mxids = [];
		foreach ($accounts as $mxid => $account) {
			$mxids[$account->getUserId()] = (string)$mxid;
		}

		foreach ($this->participantService->getParticipantsForRoom($room) as $participant) {
			$attendee = $participant->getAttendee();
			$mxid = match ($attendee->getActorType()) {
				Attendee::ACTOR_USERS => $mxids[$attendee->getActorId()] ?? null,
				Attendee::ACTOR_MATRIX => $attendee->getActorId(),
				default => null,
			};
			if ($mxid === null) {
				continue;
			}

			$participantType = self::getParticipantType($powerLevels->getUserLevel($mxid));
			if ($attendee->getParticipantType() !== $participantType) {
				$this->participantService->updateParticipantType($room, $participant, $participantType);
			}
			if ($attendee->getActorType() !== Attendee::ACTOR_USERS || $participantType !== Participant::USER) {
				// Moderators always have all permissions in conversations
				continue;
			}

			$permissions = Attendee::PERMISSIONS_CUSTOM;
			if ($powerLevels->canSendEvent($mxid, 'm.room.message')) {
				$permissions |= Attendee::PERMISSIONS_CHAT;
			}
			if ($powerLevels->canSendEvent($mxid, 'm.reaction')) {
				$permissions |= Attendee::PERMISSIONS_REACT;
			}
			if ($permissions === self::DEFAULT_PERMISSIONS) {
				$permissions = Attendee::PERMISSIONS_DEFAULT;
			}

			if ($attendee->getPermissions() !== $permissions) {
				$this->participantService->updatePermissions($room, $participant, Attendee::PERMISSIONS_MODIFY_SET, $permissions);
			}
		}
	}

	public static function getParticipantType(int $powerLevel): int {
		return match (true) {
			$powerLevel >= PowerLevels::LEVEL_ADMIN => Participant::OWNER,
			$powerLevel >= PowerLevels::LEVEL_MODERATOR => Participant::MODERATOR,
			default => Participant::USER,
		};
	}

	/**
	 * Apply the room avatar, direct chats without one show the avatar of the other member
	 */
	protected function updateAvatar(Client $client, Room $room, MatrixRoom $matrixRoom, RoomState $state, Account $account): void {
		$avatarUrl = $state->avatarUrl;
		if ($avatarUrl === null) {
			$others = array_filter($state->getMembers(), static fn (Member $member): bool => $member->userId !== $account->getMxid() && ($member->isJoined() || $member->isInvited()));
			$avatarUrl = count($others) === 1 ? reset($others)->avatarUrl : null;
		}
		if ($avatarUrl === $matrixRoom->getAvatarUrl()) {
			return;
		}

		try {
			if ($avatarUrl === null) {
				$this->avatarService->deleteAvatar($room);
			} else {
				$this->avatarService->setAvatarFromData($room, (string)$client->downloadThumbnail($avatarUrl, self::AVATAR_SIZE)->getBody());
			}
		} catch (\Exception $e) {
			$this->logger->info('Avatar of Matrix room ' . $matrixRoom->getMatrixRoomId() . ' could not be applied', ['exception' => $e]);
			return;
		}
		$matrixRoom->setAvatarUrl($avatarUrl !== null ? mb_substr($avatarUrl, 0, 255) : null);
		$this->roomMapper->update($matrixRoom);
	}

	protected function updateDisplayName(Attendee $attendee, MatrixMember $member): void {
		$name = self::getMemberName($member);
		if ($attendee->getActorType() === Attendee::ACTOR_MATRIX && $attendee->getDisplayName() !== $name) {
			// Display names are set per Matrix room, so only that room is updated
			$attendee->setDisplayName($name);
			$this->attendeeMapper->update($attendee);
		}
	}

	protected static function getMemberName(MatrixMember $member): string {
		$name = trim((string)$member->getDisplayName());
		return $name !== '' ? $name : $member->getMxid();
	}

	/**
	 * Membership changes of a failed batch are lost, so the members are fetched again
	 */
	protected function markMembersOutdated(Account $account, string $matrixRoomId): void {
		try {
			$matrixRoom = $this->findMatrixRoom($account, $matrixRoomId);
			if ($matrixRoom !== null && !$matrixRoom->getMembersOutdated()) {
				$matrixRoom->setMembersOutdated(true);
				$this->roomMapper->update($matrixRoom);
			}
		} catch (\Throwable $e) {
			// The other rooms of the batch are still synced
			$this->logger->error('Members of Matrix room ' . $matrixRoomId . ' could not be marked as outdated', ['exception' => $e]);
		}
	}

	protected function findMatrixRoom(Account $account, string $matrixRoomId): ?MatrixRoom {
		try {
			return $this->roomMapper->getByMatrixRoomId((string)$account->getId(), $matrixRoomId);
		} catch (DoesNotExistException) {
			return null;
		}
	}

	protected function findTalkRoom(MatrixRoom $matrixRoom): ?Room {
		if ($matrixRoom->getRoomId() === 0) {
			return null;
		}
		try {
			return $this->manager->getRoomById($matrixRoom->getRoomId());
		} catch (RoomNotFoundException) {
			return null;
		}
	}
}
