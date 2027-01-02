<?php

declare(strict_types=1);
/**
 * SPDX-FileCopyrightText: 2017 Nextcloud GmbH and Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\Talk\Signaling;

use GuzzleHttp\Exception\ConnectException;
use GuzzleHttp\Exception\ServerException;
use OC\Http\Client\Response;
use OCA\Talk\Config;
use OCA\Talk\Model\Attendee;
use OCA\Talk\Model\Session;
use OCA\Talk\Participant;
use OCA\Talk\Room;
use OCA\Talk\Service\ParticipantService;
use OCP\AppFramework\Services\IAppConfig;
use OCP\Http\Client\IClientService;
use OCP\Http\Client\IResponse;
use OCP\IURLGenerator;
use OCP\Security\ISecureRandom;
use Psr\Log\LoggerInterface;

class BackendNotifier {

	public function __construct(
		private readonly Config $config,
		private readonly IAppConfig $appConfig,
		private readonly LoggerInterface $logger,
		private readonly IClientService $clientService,
		private readonly ISecureRandom $secureRandom,
		private readonly Manager $signalingManager,
		private readonly ParticipantService $participantService,
		private readonly IURLGenerator $urlGenerator,
		private readonly RoomPropertiesHelper $roomPropertiesHelper,
	) {
	}

	/**
	 * Perform actual network request to the signaling backend.
	 * This can be overridden in tests.
	 *
	 * @param string $url
	 * @param array $params
	 * @param int $retries
	 * @return ?IResponse
	 * @throws \Exception
	 */
	protected function doRequest(string $url, array $params, int $retries = 3): ?IResponse {
		if (defined('PHPUNIT_RUN')) {
			// Don't perform network requests when running tests.
			return null;
		}

		$client = $this->clientService->newClient();
		try {
			$response = $client->post($url, $params);

			if (!$this->signalingManager->isCompatibleSignalingServer($response)) {
				throw new \RuntimeException('Signaling server needs to be updated to be compatible with this version of Talk');
			}

			if (!$this->appConfig->getAppValueBool(Manager::HAS_FEATURE_CHANGED_USERS)) {
				if ($this->signalingManager->hasFeature($response, 'changed-users')) {
					$this->appConfig->setAppValueBool(Manager::HAS_FEATURE_CHANGED_USERS, true);
				}
			}

			return $response;
		} catch (ConnectException $e) {
			if ($retries > 1) {
				$this->logger->error('Failed to send message to signaling server, ' . $retries . ' retries left!', ['exception' => $e]);
				return $this->doRequest($url, $params, $retries - 1);
			}

			$this->logger->error('Failed to send message to signaling server, giving up!', ['exception' => $e]);
			throw $e;
		} catch (ServerException $e) {
			if ($retries > 1) {
				$this->logger->error('Failed to send message to signaling server, ' . $retries . ' retries left!', ['exception' => $e]);
				return $this->doRequest($url, $params, $retries - 1);
			}

			$this->logger->error('Failed to send message to signaling server, giving up!', ['exception' => $e]);
			if ($e->hasResponse()) {
				return new Response($e->getResponse());
			}
			throw $e;
		} catch (\Exception $e) {
			$this->logger->error('Failed to send message to signaling server', ['exception' => $e]);
			throw $e;
		}
	}

	/**
	 * Perform a request to the signaling backend.
	 *
	 * @param Room $room
	 * @param array $data
	 * @return ?IResponse
	 * @throws \Exception
	 */
	private function backendRequest(Room $room, array $data): ?IResponse {
		if ($this->config->getSignalingMode() === Config::SIGNALING_INTERNAL) {
			return null;
		}

		$signalingServers = $this->config->getSignalingServers();

		if (empty($signalingServers)) {
			return null;
		}

		$signaling = $signalingServers[0];
		$signaling['server'] = rtrim((string)$signaling['server'], '/');

		$url = '/api/v1/room/' . $room->getToken();
		$url = $signaling['server'] . $url;

		if (str_starts_with($url, 'ws://')) {
			$url = 'http://' . substr($url, 5);
		} elseif (str_starts_with($url, 'wss://')) {
			$url = 'https://' . substr($url, 6);
		}

		$body = json_encode($data);
		$headers = [
			'Content-Type' => 'application/json',
		];

		$random = $this->secureRandom->generate(64);
		$hash = hash_hmac('sha256', $random . $body, $this->config->getSignalingSecret());
		$headers['Spreed-Signaling-Random'] = $random;
		$headers['Spreed-Signaling-Checksum'] = $hash;
		$headers['Spreed-Signaling-Backend'] = $this->urlGenerator->getAbsoluteURL('');

		$params = [
			'headers' => $headers,
			'body' => $body,
			'connect_timeout' => 5,
			'nextcloud' => [
				'allow_local_address' => true,
			],
		];
		if (empty($signaling['verify'])) {
			$params['verify'] = false;
		}
		return $this->doRequest($url, $params);
	}

	/**
	 * The given users are now invited to a room.
	 *
	 * @param Room $room
	 * @param Attendee[] $attendees
	 * @throws \Exception
	 */
	public function roomInvited(Room $room, array $attendees): void {
		// TODO Remove once a new HPB is required
		$supportsChangedUsers = $this->appConfig->getAppValueBool(Manager::HAS_FEATURE_CHANGED_USERS);

		$userIds = [];
		foreach ($attendees as $attendee) {
			if ($attendee->getActorType() === Attendee::ACTOR_USERS) {
				$userIds[] = $attendee->getActorId();
			}
		}

		if ($supportsChangedUsers && empty($userIds)) {
			$this->refreshParticipantListForFederatedUsers($room, $attendees);
			return;
		}

		$data = [
			'type' => 'invite',
			'invite' => [
				'userids' => $userIds,
				'properties' => $this->roomPropertiesHelper->getPropertiesForSignaling($room, '', false),
			],
		];

		if (!$supportsChangedUsers) {
			$allUserIds = $this->participantService->getParticipantUserIdsAndFederatedUserCloudIds($room);
			sort($allUserIds);
			$data['invite']['alluserids'] = $allUserIds;
		}

		$start = microtime(true);
		$this->backendRequest($room, $data);
		$duration = microtime(true) - $start;
		$this->logger->debug('Now invited to {token}: {users} ({duration})', [
			'token' => $room->getToken(),
			'users' => print_r($userIds, true),
			'duration' => sprintf('%.2f', $duration),
			'app' => 'spreed-hpb',
		]);
	}

	/**
	 * The given users are no longer invited to a room.
	 *
	 * @param Room $room
	 * @param Attendee[] $attendees
	 * @throws \Exception
	 */
	public function roomsDisinvited(Room $room, array $attendees): void {
		// TODO Remove once a new HPB is required
		$supportsChangedUsers = $this->appConfig->getAppValueBool(Manager::HAS_FEATURE_CHANGED_USERS);

		$userIds = [];
		foreach ($attendees as $attendee) {
			if ($attendee->getActorType() === Attendee::ACTOR_USERS) {
				$userIds[] = $attendee->getActorId();
			}
		}

		if ($supportsChangedUsers && empty($userIds)) {
			$this->refreshParticipantListForFederatedUsers($room, $attendees);
			return;
		}

		$data = [
			'type' => 'disinvite',
			'disinvite' => [
				'userids' => $userIds,
				'properties' => $this->roomPropertiesHelper->getPropertiesForSignaling($room, '', false),
			],
		];

		if (!$supportsChangedUsers) {
			$allUserIds = $this->participantService->getParticipantUserIdsAndFederatedUserCloudIds($room);
			sort($allUserIds);
			$data['disinvite']['alluserids'] = $allUserIds;
		}

		$start = microtime(true);
		$this->backendRequest($room, $data);
		$duration = microtime(true) - $start;
		$this->logger->debug('No longer invited to {token}: {users} ({duration})', [
			'token' => $room->getToken(),
			'users' => print_r($userIds, true),
			'duration' => sprintf('%.2f', $duration),
			'app' => 'spreed-hpb',
		]);
	}

	/**
	 * @param Room $room
	 * @param Attendee[] $attendees
	 * @throws \Exception
	 */
	private function refreshParticipantListForFederatedUsers(Room $room, array $attendees): void {
		$actorTypes = array_map(static fn (Attendee $attendee): string => $attendee->getActorType(), $attendees);
		if (!in_array(Attendee::ACTOR_FEDERATED_USERS, $actorTypes, true)) {
			return;
		}

		$data = [
			'type' => 'update',
			'update' => [
				'properties' => $this->roomPropertiesHelper->getPropertiesForSignaling($room, '', false),
			],
		];

		$start = microtime(true);
		$this->backendRequest($room, $data);
		$duration = microtime(true) - $start;
		$this->logger->debug('Participant list changed: {token} ({duration})', [
			'token' => $room->getToken(),
			'duration' => sprintf('%.2f', $duration),
			'app' => 'spreed-hpb',
		]);
	}

	/**
	 * The given sessions have been removed from a room.
	 *
	 * @param Room $room
	 * @param string[] $sessionIds
	 * @throws \Exception
	 */
	public function roomSessionsRemoved(Room $room, #[\SensitiveParameter] array $sessionIds): void {
		// TODO Remove once a new HPB is required
		$supportsChangedUsers = $this->appConfig->getAppValueBool(Manager::HAS_FEATURE_CHANGED_USERS);

		$data = [
			'type' => 'disinvite',
			'disinvite' => [
				'sessionids' => $sessionIds,
				'properties' => $this->roomPropertiesHelper->getPropertiesForSignaling($room, '', false),
			],
		];

		if (!$supportsChangedUsers) {
			$allUserIds = $this->participantService->getParticipantUserIdsAndFederatedUserCloudIds($room);
			sort($allUserIds);
			$data['disinvite']['alluserids'] = $allUserIds;
		}

		$start = microtime(true);
		$this->backendRequest($room, $data);
		$duration = microtime(true) - $start;
		$this->logger->debug('Removed from {token}: {users} ({duration})', [
			'token' => $room->getToken(),
			'users' => print_r($sessionIds, true),
			'duration' => sprintf('%.2f', $duration),
			'app' => 'spreed-hpb',
		]);
	}

	/**
	 * The given room has been modified.
	 *
	 * @param Room $room
	 * @throws \Exception
	 */
	public function roomModified(Room $room): void {
		// TODO Remove once a new HPB is required
		$supportsChangedUsers = $this->appConfig->getAppValueBool(Manager::HAS_FEATURE_CHANGED_USERS);

		$data = [
			'type' => 'update',
			'update' => [
				'properties' => $this->roomPropertiesHelper->getPropertiesForSignaling($room, ''),
			],
		];

		if (!$supportsChangedUsers) {
			$data['update']['userids'] = $this->participantService->getParticipantUserIds($room);
		}

		$start = microtime(true);
		$this->backendRequest($room, $data);
		$duration = microtime(true) - $start;
		$this->logger->debug('Room modified: {token} ({duration})', [
			'token' => $room->getToken(),
			'duration' => sprintf('%.2f', $duration),
			'app' => 'spreed-hpb',
		]);
	}

	/**
	 * The given room has been deleted.
	 *
	 * @param Room $room
	 * @throws \Exception
	 */
	public function roomDeleted(Room $room): void {
		// TODO Remove once a new HPB is required
		$supportsChangedUsers = $this->appConfig->getAppValueBool(Manager::HAS_FEATURE_CHANGED_USERS);

		$data = [
			'type' => 'delete',
			'delete' => new \stdClass(),
		];

		if (!$supportsChangedUsers) {
			$data['delete'] = [
				'userids' => $this->participantService->getParticipantUserIds($room),
			];
		}

		$start = microtime(true);
		$this->backendRequest($room, $data);
		$duration = microtime(true) - $start;
		$this->logger->debug('Room deleted: {token} ({duration})', [
			'token' => $room->getToken(),
			'duration' => sprintf('%.2f', $duration),
			'app' => 'spreed-hpb',
		]);
	}

	/**
	 * The given participants should switch to the given room.
	 *
	 * @param Room $room
	 * @param string $switchToRoomToken
	 * @param string[] $sessionIds
	 * @throws \Exception
	 */
	public function switchToRoom(Room $room, string $switchToRoomToken, #[\SensitiveParameter] array $sessionIds): void {
		$start = microtime(true);
		$this->backendRequest($room, [
			'type' => 'switchto',
			'switchto' => [
				'roomid' => $switchToRoomToken,
				'sessions' => $sessionIds,
			],
		]);
		$duration = microtime(true) - $start;
		$this->logger->debug('Switch to room: {token} {roomid} {sessions} ({duration})', [
			'token' => $room->getToken(),
			'roomid' => $switchToRoomToken,
			'sessions' => print_r($sessionIds, true),
			'duration' => sprintf('%.2f', $duration),
			'app' => 'spreed-hpb',
		]);
	}

	/**
	 * The participant list of the given room has been modified.
	 *
	 * @param Room $room
	 * @param string[] $sessionIds
	 * @throws \Exception
	 */
	public function participantsModified(Room $room, #[\SensitiveParameter] array $sessionIds): void {
		// TODO Remove once a new HPB is required
		$supportsChangedUsers = $this->appConfig->getAppValueBool(Manager::HAS_FEATURE_CHANGED_USERS);

		$changed = [];
		$users = [];
		$participants = $this->participantService->getSessionsAndParticipantsForRoom($room);
		foreach ($participants as $participant) {
			$attendee = $participant->getAttendee();
			if ($attendee->getActorType() !== Attendee::ACTOR_USERS
				&& $attendee->getActorType() !== Attendee::ACTOR_GUESTS
				&& $attendee->getActorType() !== Attendee::ACTOR_EMAILS
				&& $attendee->getActorType() !== Attendee::ACTOR_FEDERATED_USERS) {
				continue;
			}

			$data = [
				'inCall' => Participant::FLAG_DISCONNECTED,
				'lastPing' => 0,
				'sessionId' => '0',
				'participantType' => $attendee->getParticipantType(),
				'participantPermissions' => Attendee::PERMISSIONS_CUSTOM,
				'displayName' => $attendee->getDisplayName(),
				'actorType' => $attendee->getActorType(),
				'actorId' => $attendee->getActorId(),
			];
			if ($attendee->getActorType() === Attendee::ACTOR_USERS) {
				$data['userId'] = $attendee->getActorId();
			}

			$session = $participant->getSession();
			if ($session instanceof Session) {
				$data['inCall'] = $session->getInCall();
				$data['lastPing'] = $session->getLastPing();
				$data['sessionId'] = $session->getSessionId();
				$data['participantPermissions'] = $participant->getPermissions();
				$users[] = $data;

				if (\in_array($session->getSessionId(), $sessionIds, true)) {
					$data['permissions'] = [];
					if ($participant->getPermissions() & Attendee::PERMISSIONS_PUBLISH_AUDIO) {
						$data['permissions'][] = 'publish-audio';
					}
					if ($participant->getPermissions() & Attendee::PERMISSIONS_PUBLISH_VIDEO) {
						$data['permissions'][] = 'publish-video';
					}
					if ($participant->getPermissions() & Attendee::PERMISSIONS_PUBLISH_SCREEN) {
						$data['permissions'][] = 'publish-screen';
					}
					if ($participant->hasModeratorPermissions(false)) {
						$data['permissions'][] = 'control';
					}
					$changed[] = $data;
				}
			} else {
				$users[] = $data;
			}
		}

		if ($supportsChangedUsers && empty($changed)) {
			return;
		}

		$data = [
			'type' => 'participants',
			'participants' => [
				'changed' => $changed,
			],
		];

		if (!$supportsChangedUsers) {
			$data['participants']['users'] = $users;
		}

		$start = microtime(true);
		$this->backendRequest($room, $data);
		$duration = microtime(true) - $start;
		$this->logger->debug('Room participants modified: {token} {users} ({duration})', [
			'token' => $room->getToken(),
			'users' => print_r($sessionIds, true),
			'duration' => sprintf('%.2f', $duration),
			'app' => 'spreed-hpb',
		]);
	}

	/**
	 * The "in-call" status of the given session ids has changed..
	 *
	 * @param Room $room
	 * @param int $flags
	 * @param string[] $sessionIds
	 * @param bool $changeAll
	 * @throws \Exception
	 */
	public function roomInCallChanged(Room $room, int $flags, #[\SensitiveParameter] array $sessionIds, bool $changeAll = false): void {
		// TODO Remove once a new HPB is required
		$supportsChangedUsers = $this->appConfig->getAppValueBool(Manager::HAS_FEATURE_CHANGED_USERS);

		if ($changeAll) {
			$data = [
				'incall' => $flags,
				'all' => true
			];
		} else {
			$changed = [];
			$users = [];

			$participants = $this->participantService->getParticipantsForAllSessions($room);
			foreach ($participants as $participant) {
				$session = $participant->getSession();
				if (!$session instanceof Session) {
					continue;
				}

				$attendee = $participant->getAttendee();
				if ($attendee->getActorType() !== Attendee::ACTOR_USERS
					&& $attendee->getActorType() !== Attendee::ACTOR_GUESTS
					&& $attendee->getActorType() !== Attendee::ACTOR_EMAILS
					&& $attendee->getActorType() !== Attendee::ACTOR_FEDERATED_USERS) {
					continue;
				}

				$data = [
					'inCall' => $session->getInCall(),
					'lastPing' => $session->getLastPing(),
					'sessionId' => $session->getSessionId(),
					'nextcloudSessionId' => $session->getSessionId(),
					'participantType' => $attendee->getParticipantType(),
					'participantPermissions' => $participant->getPermissions(),
					'actorType' => $attendee->getActorType(),
					'actorId' => $attendee->getActorId(),
				];
				if ($attendee->getActorType() === Attendee::ACTOR_USERS) {
					$data['userId'] = $attendee->getActorId();
				}

				if (!$supportsChangedUsers && $session->getInCall() !== Participant::FLAG_DISCONNECTED) {
					$users[] = $data;
				}

				if (\in_array($session->getSessionId(), $sessionIds, true)) {
					$changed[] = $data;
				}
			}

			if ($supportsChangedUsers && empty($changed)) {
				return;
			}

			$data = [
				'incall' => $flags,
				'changed' => $changed,
			];

			if (!$supportsChangedUsers) {
				$data['users'] = $users;
			}
		}

		$start = microtime(true);
		$this->backendRequest($room, [
			'type' => 'incall',
			'incall' => $data,
		]);
		$duration = microtime(true) - $start;
		$this->logger->debug('Room in-call status changed: {token} {flags} {users} ({duration})', [
			'token' => $room->getToken(),
			'flags' => $flags,
			'users' => $changeAll ? 'all' : print_r($sessionIds, true),
			'duration' => sprintf('%.2f', $duration),
			'app' => 'spreed-hpb',
		]);
	}

	/**
	 * Send dial-out requests to the HPB
	 *
	 * @param string|bool $callerNumber Send the call anonymous when false, default number when true otherwise the string
	 * @throws \Exception
	 */
	public function dialOutToAttendee(Room $room, Attendee $attendee, string|bool $callerNumber): ?string {
		$start = microtime(true);
		$dialoutData = [
			'type' => 'dialout',
			'dialout' => [
				'number' => $attendee->getPhoneNumber(),
				'options' => [
					'attendeeId' => $attendee->getId(),
					'actorType' => $attendee->getActorType(),
					'actorId' => $attendee->getActorId(),
				]
			],
		];
		if ($callerNumber === false) {
			$dialoutData['dialout']['options']['anonymous'] = true;
		} elseif (is_string($callerNumber)) {
			$dialoutData['dialout']['options']['caller'] = $callerNumber;
		}
		$response = $this->backendRequest($room, $dialoutData);

		if ($response === null) {
			$this->logger->debug('Room dial out response was NULL');
			return null;
		}

		$duration = microtime(true) - $start;
		$this->logger->debug('Room dial out: {token} {number} ({duration})', [
			'token' => $room->getToken(),
			'number' => $attendee->getPhoneNumber(),
			'duration' => sprintf('%.2f', $duration),
			'app' => 'spreed-hpb',
		]);

		return (string)$response->getBody();
	}

	/**
	 * Send a message to all sessions currently joined in a room. The message
	 * will be received by "processRoomMessageEvent" in "signaling.js".
	 *
	 * @param Room $room
	 * @param array $message
	 * @throws \Exception
	 */
	public function sendRoomMessage(Room $room, array $message): void {
		$start = microtime(true);
		$this->backendRequest($room, [
			'type' => 'message',
			'message' => [
				'data' => $message,
			],
		]);
		$duration = microtime(true) - $start;

		// Don't log chat messages to not leak the content
		if (isset($message['chat']['comment'])) {
			$message['chat']['comment'] = '[redacted #' . ($message['chat']['comment']['id'] ?? 'null') . ']';
		}
		$this->logger->debug('Send room message: {token} {message} ({duration})', [
			'token' => $room->getToken(),
			'message' => $message,
			'duration' => sprintf('%.2f', $duration),
			'app' => 'spreed-hpb',
		]);
	}
}
