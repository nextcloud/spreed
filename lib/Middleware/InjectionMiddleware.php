<?php

declare(strict_types=1);
/**
 * SPDX-FileCopyrightText: 2019 Nextcloud GmbH and Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\Talk\Middleware;

use OCA\Talk\Authenticator;
use OCA\Talk\Controller\AEnvironmentAwareOCSController;
use OCA\Talk\Exceptions\CannotReachRemoteException;
use OCA\Talk\Exceptions\ForbiddenException;
use OCA\Talk\Exceptions\ParticipantNotFoundException;
use OCA\Talk\Exceptions\PermissionsException;
use OCA\Talk\Exceptions\RoomNotFoundException;
use OCA\Talk\Exceptions\UnauthorizedException;
use OCA\Talk\Manager;
use OCA\Talk\Middleware\Attribute\AllowExternalCallService;
use OCA\Talk\Middleware\Attribute\AllowWithoutParticipantWhenPendingInvitation;
use OCA\Talk\Middleware\Attribute\FederationSupported;
use OCA\Talk\Middleware\Attribute\MatrixSupported;
use OCA\Talk\Middleware\Attribute\RequireAuthenticatedParticipant;
use OCA\Talk\Middleware\Attribute\RequireFederatedParticipant;
use OCA\Talk\Middleware\Attribute\RequireLoggedInModeratorParticipant;
use OCA\Talk\Middleware\Attribute\RequireLoggedInParticipant;
use OCA\Talk\Middleware\Attribute\RequireModeratorOrNoLobby;
use OCA\Talk\Middleware\Attribute\RequireModeratorParticipant;
use OCA\Talk\Middleware\Attribute\RequireParticipant;
use OCA\Talk\Middleware\Attribute\RequireParticipantOrLoggedInAndListedConversation;
use OCA\Talk\Middleware\Attribute\RequirePermission;
use OCA\Talk\Middleware\Attribute\RequireReadWriteConversation;
use OCA\Talk\Middleware\Attribute\RequireRoom;
use OCA\Talk\Middleware\Exceptions\FederationUnsupportedFeatureException;
use OCA\Talk\Middleware\Exceptions\LobbyException;
use OCA\Talk\Middleware\Exceptions\MatrixUnsupportedFeatureException;
use OCA\Talk\Middleware\Exceptions\NotAModeratorException;
use OCA\Talk\Middleware\Exceptions\ReadOnlyException;
use OCA\Talk\Model\Attendee;
use OCA\Talk\Model\InvitationMapper;
use OCA\Talk\Model\Session;
use OCA\Talk\Participant;
use OCA\Talk\Room;
use OCA\Talk\Service\BanService;
use OCA\Talk\Service\ChecksumVerificationService;
use OCA\Talk\Service\ParticipantService;
use OCA\Talk\Service\RoomService;
use OCA\Talk\TalkSession;
use OCA\Talk\Webinary;
use OCP\AppFramework\Controller;
use OCP\AppFramework\Db\DoesNotExistException;
use OCP\AppFramework\Http;
use OCP\AppFramework\Http\Attribute\BruteForceProtection;
use OCP\AppFramework\Http\DataResponse;
use OCP\AppFramework\Http\RedirectResponse;
use OCP\AppFramework\Http\Response;
use OCP\AppFramework\Middleware;
use OCP\AppFramework\OCS\OCSException;
use OCP\AppFramework\OCSController;
use OCP\IRequest;
use OCP\IURLGenerator;
use OCP\Security\Bruteforce\IThrottler;
use OCP\Security\Bruteforce\MaxDelayReached;
use Psr\Log\LoggerInterface;

class InjectionMiddleware extends Middleware {
	public function __construct(
		private readonly IRequest $request,
		private readonly ParticipantService $participantService,
		private readonly TalkSession $talkSession,
		private readonly Manager $manager,
		private readonly IThrottler $throttler,
		private readonly IURLGenerator $url,
		private readonly InvitationMapper $invitationMapper,
		private readonly Authenticator $federationAuthenticator,
		private readonly BanService $banService,
		private readonly RoomService $roomService,
		private readonly ChecksumVerificationService $checksumVerificationService,
		private readonly LoggerInterface $logger,
		private readonly ?string $userId,
	) {
	}

	/**
	 * @throws FederationUnsupportedFeatureException
	 * @throws LobbyException
	 * @throws NotAModeratorException
	 * @throws ParticipantNotFoundException
	 * @throws PermissionsException
	 * @throws ReadOnlyException
	 * @throws ForbiddenException
	 * @throws RoomNotFoundException
	 * @throws UnauthorizedException
	 */
	#[\Override]
	public function beforeController(Controller $controller, string $methodName): void {
		if (!$controller instanceof AEnvironmentAwareOCSController) {
			return;
		}

		$reflectionMethod = new \ReflectionMethod($controller, $methodName);

		$apiVersion = $this->request->getParam('apiVersion');
		$controller->setAPIVersion((int)substr((string)$apiVersion, 1));

		if (!empty($reflectionMethod->getAttributes(AllowExternalCallService::class))
			&& $this->request->getHeader('x-nextcloud-talk-external-service-jwt') !== '') {
			$this->getExternalCallServiceOwner($controller);
			return;
		}

		if (!empty($reflectionMethod->getAttributes(AllowWithoutParticipantWhenPendingInvitation::class))) {
			try {
				$this->getRoomByInvite($controller);
				return;
			} catch (RoomNotFoundException|ParticipantNotFoundException) {
				// Falling back to bellow checks
			}
		}

		if (!empty($reflectionMethod->getAttributes(RequireAuthenticatedParticipant::class))) {
			$this->getLoggedInOrGuest($controller, false, requireFederationWhenNotLoggedIn: true);
		}

		if (!empty($reflectionMethod->getAttributes(RequireLoggedInParticipant::class))) {
			$this->getLoggedIn($controller, false);
		}

		if (!empty($reflectionMethod->getAttributes(RequireLoggedInModeratorParticipant::class))) {
			$this->getLoggedIn($controller, true);
		}

		if (!empty($reflectionMethod->getAttributes(RequireParticipantOrLoggedInAndListedConversation::class))) {
			$this->getLoggedInOrGuest($controller, false, true);
		}

		$attributes = $reflectionMethod->getAttributes(RequireFederatedParticipant::class);
		if (!empty($attributes)) {
			$sessionIdParameter = $this->readSessionIdParameterFromAttributes($attributes);
			$this->getLoggedInOrGuest($controller, false, sessionIdParameter: $sessionIdParameter);
		}

		if (!empty($reflectionMethod->getAttributes(RequireParticipant::class))) {
			$this->getLoggedInOrGuest($controller, false);
		}

		if (!empty($reflectionMethod->getAttributes(RequireModeratorParticipant::class))) {
			$this->getLoggedInOrGuest($controller, true);
		}

		if (!empty($reflectionMethod->getAttributes(RequireRoom::class))) {
			$this->getRoom($controller);
		}

		if (empty($reflectionMethod->getAttributes(FederationSupported::class))) {
			// When federation is not supported, the room needs to be local
			$this->checkFederationSupport($controller);
		}

		if (empty($reflectionMethod->getAttributes(MatrixSupported::class))
			&& (!empty($reflectionMethod->getAttributes(RequireModeratorParticipant::class))
				|| !empty($reflectionMethod->getAttributes(RequireLoggedInModeratorParticipant::class)))) {
			// Moderation that is not applied to the Matrix room would only change the conversation
			$this->checkMatrixSupport($controller);
		}

		if (!empty($reflectionMethod->getAttributes(RequireReadWriteConversation::class))) {
			$this->checkReadOnlyState($controller);
		}

		if (!empty($reflectionMethod->getAttributes(RequireModeratorOrNoLobby::class))) {
			$this->checkLobbyState($controller);
		}

		$requiredPermissions = $reflectionMethod->getAttributes(RequirePermission::class);
		if ($requiredPermissions) {
			foreach ($requiredPermissions as $attribute) {
				/** @var RequirePermission $requirement */
				$requirement = $attribute->newInstance();
				$this->checkPermission($controller, $requirement->getPermission());
			}
		}
	}

	protected function readSessionIdParameterFromAttributes(array $attributes): ?string {
		foreach ($attributes as $attribute) {
			/** @var RequireFederatedParticipant $instance */
			$instance = $attribute->newInstance();
			if ($instance->getSessionIdParameter() !== null) {
				return $instance->getSessionIdParameter();
			}
		}
		return null;
	}

	/**
	 * @param AEnvironmentAwareOCSController $controller
	 * @throws ForbiddenException
	 */
	protected function getRoom(AEnvironmentAwareOCSController $controller): void {
		$token = $this->request->getParam('token');
		$room = $this->manager->getRoomByToken($token);
		$controller->setRoom($room);

		$this->banService->throwIfActorIsBanned($room, $this->userId);
	}

	/**
	 * @param AEnvironmentAwareOCSController $controller
	 * @param bool $moderatorRequired
	 * @throws NotAModeratorException
	 */
	/**
	 * @throws NotAModeratorException
	 * @throws ParticipantNotFoundException
	 * @throws RoomNotFoundException
	 * @throws UnauthorizedException
	 */
	protected function getExternalCallServiceOwner(AEnvironmentAwareOCSController $controller): void {
		if (!$this->checksumVerificationService->validateExternalCallServiceRequest()) {
			throw new UnauthorizedException();
		}

		$owner = (string)$this->request->getParam('owner', '');

		$room = $this->manager->getRoomForUserByToken($this->request->getParam('token'), $owner);
		if ($room->getObjectType() !== Room::OBJECT_TYPE_EXTERNAL_CALL) {
			throw new RoomNotFoundException();
		}

		$participant = $this->participantService->getParticipant($room, $owner, false);
		if (!$participant->isOwner()) {
			throw new NotAModeratorException();
		}

		$controller->setRoom($room);
		$controller->setParticipant($participant);
	}

	protected function getLoggedIn(AEnvironmentAwareOCSController $controller, bool $moderatorRequired): void {
		$token = $this->request->getParam('token');
		$sessionId = $this->talkSession->getSessionForRoom($token);
		$room = $this->manager->getRoomForUserByToken($token, $this->userId, $sessionId);
		$controller->setRoom($room);

		$participant = $this->participantService->getParticipant($room, $this->userId, $sessionId);
		$controller->setParticipant($participant);

		$this->banService->throwIfActorIsBanned($room, $this->userId);

		if ($moderatorRequired && !$participant->hasModeratorPermissions(false)) {
			throw new NotAModeratorException();
		}
	}

	/**
	 * @param AEnvironmentAwareOCSController $controller
	 * @param bool $moderatorRequired
	 * @param bool $requireListedWhenNoParticipant
	 * @throws NotAModeratorException
	 * @throws ParticipantNotFoundException
	 */
	protected function getLoggedInOrGuest(
		AEnvironmentAwareOCSController $controller,
		bool $moderatorRequired,
		bool $requireListedWhenNoParticipant = false,
		bool $requireFederationWhenNotLoggedIn = false,
		?string $sessionIdParameter = null,
	): void {
		if ($requireFederationWhenNotLoggedIn && $this->userId === null && !$this->federationAuthenticator->isAuthenticatedRequest()) {
			throw new ParticipantNotFoundException();
		}

		if ($sessionIdParameter !== null && !$this->federationAuthenticator->isFederationRequest()) {
			throw new ParticipantNotFoundException();
		}

		$room = $controller->getRoom();
		$sessionId = null;
		if (!$room instanceof Room) {
			$token = $this->request->getParam('token');
			if ($this->userId === null && $this->federationAuthenticator->isAuthenticatedEmailGuest()) {
				$room = $this->manager->getRoomByToken($token);

				// After joinRoom() the email guest owns a regular spreed-session for the room.
				// Prefer the session lookup so the resolved Participant carries its Session
				// (joinCall/chat/etc. require it). Sanity-check that the session actually
				// belongs to the authenticated email attendee.
				$sessionId = $this->talkSession->getSessionForRoom($token);
				if ($sessionId !== null) {
					try {
						$participant = $this->participantService->getParticipantBySession($room, $sessionId);
						$attendee = $participant->getAttendee();
						if ($attendee->getActorType() !== Attendee::ACTOR_EMAILS
							|| $attendee->getActorId() !== $this->federationAuthenticator->getActorId()) {
							throw new ParticipantNotFoundException('3');
						}
					} catch (ParticipantNotFoundException) {
						// Guest might be reloading so the session has the old Talk session while the join happens in parallel
						$participant = $this->participantService->getParticipantByActor($room, Attendee::ACTOR_EMAILS, $this->federationAuthenticator->getActorId());
					}
				} else {
					// No session yet (e.g. between landing on the page and joining); trust the
					// session-stored actor id only as long as the email attendee still exists.
					$participant = $this->participantService->getParticipantByActor($room, Attendee::ACTOR_EMAILS, $this->federationAuthenticator->getActorId());
				}

				$this->federationAuthenticator->authenticated($room, $participant);
				$controller->setParticipant($participant);
			} elseif (!$this->federationAuthenticator->isFederationRequest()) {
				$sessionId = $this->talkSession->getSessionForRoom($token);
				$room = $this->manager->getRoomForUserByToken($token, $this->userId, $sessionId);
			} else {
				$sessionId = $sessionIdParameter !== null ? $this->request->getParam($sessionIdParameter) : null;
				$room = $this->manager->getRoomByRemoteAccess($token, Attendee::ACTOR_FEDERATED_USERS, $this->federationAuthenticator->getCloudId(), $this->federationAuthenticator->getAccessToken(), $sessionId);

				// Get and set the participant already, so we don't retry public access
				$participant = $this->participantService->getParticipantByActor($room, Attendee::ACTOR_FEDERATED_USERS, $this->federationAuthenticator->getCloudId());

				if ($sessionIdParameter !== null && !$participant->getSession() instanceof Session) {
					// If a session is required, fail if we didn't find it
					throw new ParticipantNotFoundException();
				}

				$this->federationAuthenticator->authenticated($room, $participant);
				$controller->setParticipant($participant);
			}
			$controller->setRoom($room);
		}

		$participant = $controller->getParticipant();
		if (!$participant instanceof Participant) {
			$participant = null;
			if ($sessionId !== null) {
				try {
					$participant = $this->participantService->getLoadedParticipantBySession($room, $sessionId)
						?? $this->participantService->getParticipantBySession($room, $sessionId);
					$controller->setParticipant($participant);
				} catch (ParticipantNotFoundException) {
					// ignore and fall back in case a concurrent request might have
					// invalidated the session
				}
			}

			if ($participant === null) {
				if (!$requireListedWhenNoParticipant || !$this->manager->isRoomListableByUser($room, $this->userId)) {
					$participant = $this->participantService->getParticipant($room, $this->userId);
					$controller->setParticipant($participant);
				}
			}
		}

		$this->banService->throwIfActorIsBanned($room, $this->userId);

		if ($moderatorRequired && !$participant->hasModeratorPermissions()) {
			throw new NotAModeratorException();
		}
	}

	/**
	 * @param AEnvironmentAwareOCSController $controller
	 * @throws RoomNotFoundException
	 * @throws ParticipantNotFoundException
	 */
	protected function getRoomByInvite(AEnvironmentAwareOCSController $controller): void {
		if ($this->userId === null) {
			throw new ParticipantNotFoundException('No user available');
		}

		$room = $controller->getRoom();
		if (!$room instanceof Room) {
			$token = $this->request->getParam('token');
			$room = $this->manager->getRoomByToken($token);
		}

		$participant = $controller->getParticipant();
		if (!$participant instanceof Participant) {
			try {
				$invitation = $this->invitationMapper->getInvitationForUserByLocalRoom($room, $this->userId);
				$controller->setRoom($room);
				$controller->setInvitation($invitation);
			} catch (DoesNotExistException $e) {
				throw new ParticipantNotFoundException('No invite available', $e->getCode(), $e);
			}
		}
	}

	/**
	 * @param AEnvironmentAwareOCSController $controller
	 * @throws FederationUnsupportedFeatureException
	 */
	protected function checkFederationSupport(AEnvironmentAwareOCSController $controller): void {
		$room = $controller->getRoom();
		if ($room instanceof Room && $room->isFederatedConversation()) {
			throw new FederationUnsupportedFeatureException();
		}
	}

	/**
	 * @throws MatrixUnsupportedFeatureException
	 */
	protected function checkMatrixSupport(AEnvironmentAwareOCSController $controller): void {
		$room = $controller->getRoom();
		if ($room instanceof Room && $room->getObjectType() === Room::OBJECT_TYPE_MATRIX) {
			throw new MatrixUnsupportedFeatureException();
		}
	}

	/**
	 * @param AEnvironmentAwareOCSController $controller
	 * @throws ReadOnlyException
	 */
	protected function checkReadOnlyState(AEnvironmentAwareOCSController $controller): void {
		$room = $controller->getRoom();
		if (!$room instanceof Room || $room->getReadOnly() === Room::READ_ONLY) {
			throw new ReadOnlyException();
		}
		if ($room->getType() === Room::TYPE_CHANGELOG) {
			throw new ReadOnlyException();
		}
	}

	/**
	 * @throws PermissionsException
	 */
	protected function checkPermission(AEnvironmentAwareOCSController $controller, string $permission): void {
		$participant = $controller->getParticipant();
		if (!$participant instanceof Participant) {
			throw new PermissionsException();
		}

		$room = $controller->getRoom();

		/**
		 * This handles version mismatches where the local instance may have different
		 * permission bits than the host (e.g., after a migration that adds new permission types like REACT).
		 *
		 * - REACT to CHAT fallback introduced with Nextcloud 34, can be dropped once Nextcloud 33 can not be federated with
		 */
		if ($permission === RequirePermission::REACT
			&& !($participant->getPermissions() & Attendee::PERMISSIONS_REACT)
			&& ($participant->getPermissions() & Attendee::PERMISSIONS_CHAT)
			&& $room?->isFederatedConversation()) {
			// Allow reacting with chat permission for now, in case the host server does not have split permissions yet.
			return;
		}

		if ($permission === RequirePermission::CHAT && !($participant->getPermissions() & Attendee::PERMISSIONS_CHAT)) {
			throw new PermissionsException();
		}
		if ($permission === RequirePermission::REACT && !($participant->getPermissions() & Attendee::PERMISSIONS_REACT)) {
			throw new PermissionsException();
		}
		if ($permission === RequirePermission::START_CALL && !($participant->getPermissions() & Attendee::PERMISSIONS_CALL_START)) {
			throw new PermissionsException();
		}
	}

	/**
	 * @throws LobbyException
	 */
	protected function checkLobbyState(AEnvironmentAwareOCSController $controller): void {
		if ($controller->getParticipant() instanceof Participant) {
			// Already loaded, and checked for bans, because of another attribute
			if ($controller->getParticipant()->hasModeratorPermissions()) {
				return;
			}
		} else {
			try {
				$this->getLoggedInOrGuest($controller, true);
				return;
			} catch (NotAModeratorException|ParticipantNotFoundException) {
			}
		}

		$participant = $controller->getParticipant();
		if ($participant instanceof Participant
			&& $participant->getPermissions() & Attendee::PERMISSIONS_LOBBY_IGNORE) {
			return;
		}

		$room = $controller->getRoom();
		if (!$room instanceof Room) {
			throw new LobbyException();
		}
		$this->roomService->validateLobbyTimer($room);
		if ($room->getLobbyState() !== Webinary::LOBBY_NONE) {
			throw new LobbyException();
		}
	}

	/**
	 * @throws \Exception
	 */
	#[\Override]
	public function afterException(Controller $controller, string $methodName, \Exception $exception): Response {
		if ($exception instanceof RoomNotFoundException
			|| $exception instanceof ParticipantNotFoundException) {
			if ($controller instanceof OCSController) {
				$reflectionMethod = new \ReflectionMethod($controller, $methodName);
				$attributes = $reflectionMethod->getAttributes(BruteForceProtection::class);

				if (!empty($attributes)) {
					foreach ($attributes as $attribute) {
						/** @var BruteForceProtection $protection */
						$protection = $attribute->newInstance();
						$action = $protection->getAction();

						if ($action === 'talkRoomToken') {
							$this->logger->debug('User "' . ($this->userId ?? 'ANONYMOUS') . '" throttled for accessing "' . ($this->request->getParam('token') ?? 'UNKNOWN') . '"', ['app' => 'spreed-bfp']);
							try {
								$this->throttler->sleepDelayOrThrowOnMax($this->request->getRemoteAddress(), $action);
							} catch (MaxDelayReached $e) {
								throw new OCSException($e->getMessage(), Http::STATUS_TOO_MANY_REQUESTS);
							}
							$this->throttler->registerAttempt($action, $this->request->getRemoteAddress(), [
								'token' => $this->request->getParam('token') ?? '',
							]);
						}
					}
				}

				throw new OCSException('', Http::STATUS_NOT_FOUND);
			}

			return new RedirectResponse($this->url->linkToDefaultPageUrl());
		}

		if ($exception instanceof UnauthorizedException) {
			if ($controller instanceof OCSController) {
				$response = new DataResponse(['error' => 'auth'], Http::STATUS_UNAUTHORIZED);
				$response->throttle(['action' => 'talkExternalCallServiceSecret']);
				return $response;
			}

			return new RedirectResponse($this->url->linkToDefaultPageUrl());
		}

		if ($exception instanceof CannotReachRemoteException) {
			if ($controller instanceof OCSController) {
				throw new OCSException('', Http::STATUS_UNPROCESSABLE_ENTITY);
			}

			return new RedirectResponse($this->url->linkToDefaultPageUrl());
		}

		if ($exception instanceof MatrixUnsupportedFeatureException) {
			if ($controller instanceof OCSController) {
				throw new OCSException('', Http::STATUS_NOT_ACCEPTABLE);
			}

			return new RedirectResponse($this->url->linkToDefaultPageUrl());
		}

		if ($exception instanceof FederationUnsupportedFeatureException) {
			if ($controller instanceof OCSController) {
				throw new OCSException('', Http::STATUS_NOT_ACCEPTABLE);
			}

			return new RedirectResponse($this->url->linkToDefaultPageUrl());
		}

		if ($exception instanceof LobbyException) {
			if ($controller instanceof OCSController) {
				throw new OCSException('', Http::STATUS_PRECONDITION_FAILED);
			}

			return new RedirectResponse($this->url->linkToDefaultPageUrl());
		}

		if ($exception instanceof NotAModeratorException
			|| $exception instanceof ReadOnlyException
			|| $exception instanceof ForbiddenException
			|| $exception instanceof PermissionsException) {
			if ($controller instanceof OCSController) {
				throw new OCSException('', Http::STATUS_FORBIDDEN);
			}

			return new RedirectResponse($this->url->linkToDefaultPageUrl());
		}

		throw $exception;
	}
}
