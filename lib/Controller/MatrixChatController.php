<?php

declare(strict_types=1);
/**
 * SPDX-FileCopyrightText: 2026 Nextcloud GmbH and Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\Talk\Controller;

use OCA\Talk\Matrix\Model\EventMapMapper;
use OCA\Talk\Middleware\Attribute\RequireModeratorOrNoLobby;
use OCA\Talk\Middleware\Attribute\RequireParticipant;
use OCA\Talk\ResponseDefinitions;
use OCA\Talk\Room;
use OCP\AppFramework\Http;
use OCP\AppFramework\Http\Attribute\ApiRoute;
use OCP\AppFramework\Http\Attribute\NoAdminRequired;
use OCP\AppFramework\Http\DataResponse;
use OCP\IRequest;

/**
 * @psalm-import-type TalkMatrixMessageAuthenticated from ResponseDefinitions
 */
class MatrixChatController extends AEnvironmentAwareOCSController {
	/** Messages that can be asked for at once, like loading the chat */
	public const MAX_MESSAGES = 200;

	public function __construct(
		string $appName,
		IRequest $request,
		private readonly EventMapMapper $eventMapMapper,
	) {
		parent::__construct($appName, $request);
	}

	/**
	 * Get whether the senders of decrypted messages in a Matrix conversation are confirmed
	 *
	 * Required capability: `matrix-message-authenticated`
	 *
	 * The key of an encrypted message can also arrive forwarded by another device or from the key backup. Then the sender of the message is not confirmed until the device of the sender sends the key itself, which can happen later. Clients ask again to update a shown marker.
	 *
	 * @param list<int> $messageIds IDs of the messages, at most 200
	 * @return DataResponse<Http::STATUS_OK, list<TalkMatrixMessageAuthenticated>, array{}>|DataResponse<Http::STATUS_BAD_REQUEST, array{error: 'messages'}, array{}>
	 *
	 * 200: Status of the given messages that were decrypted, unencrypted messages, messages still waiting for their key and messages of other conversations are left out. Empty for conversations that are not mirrored from Matrix
	 * 400: Too many or no messages given
	 */
	#[NoAdminRequired]
	#[RequireModeratorOrNoLobby]
	#[RequireParticipant]
	#[ApiRoute(verb: 'GET', url: '/api/{apiVersion}/chat/{token}/matrix/authenticated', requirements: [
		'apiVersion' => '(v1)',
		'token' => '[a-z0-9]{4,30}',
	])]
	public function getMessageAuthenticated(array $messageIds): DataResponse {
		$messageIds = array_values(array_unique(array_filter(array_map(intval(...), $messageIds), static fn (int $id): bool => $id > 0)));
		if ($messageIds === [] || count($messageIds) > self::MAX_MESSAGES) {
			return new DataResponse(['error' => 'messages'], Http::STATUS_BAD_REQUEST);
		}
		if ($this->room->getObjectType() !== Room::OBJECT_TYPE_MATRIX) {
			return new DataResponse([]);
		}

		$messagesAuthenticatedStatus = [];
		$authenticatedMessages = $this->eventMapMapper->getAuthenticatedByCommentIds($this->room->getObjectId(), $messageIds);
		foreach ($authenticatedMessages as $messageId => $authenticated) {
			$messagesAuthenticatedStatus[] = ['messageId' => $messageId, 'authenticated' => $authenticated];
		}
		return new DataResponse($messagesAuthenticatedStatus);
	}
}
