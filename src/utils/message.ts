/*!
 * SPDX-FileCopyrightText: 2025 Nextcloud GmbH and Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

import type { ChatMessage, Conversation } from '../types/index.ts'

import { t } from '@nextcloud/l10n'
import { getBaseUrl } from '@nextcloud/router'
import { ATTENDEE, CONVERSATION, MENTION, MESSAGE } from '../constants.ts'
import { ONE_DAY_IN_MS } from './formattedTime.ts'

/**
 * Module augmentation to declare the t function from `@nextcloud/l10n`
 * (no placeholders should be replaced until it reaches NcRichText)
 *
 * @param app - app name ('spreed')
 * @param text - translated string
 */
declare module '@nextcloud/l10n' {
	export function t(app: string, text: string): string
}

/** Specific type for chat-relayed system message 'MESSAGE.SYSTEM_TYPE.CALL_STARTED' */
type ChatMessageCallStarted = ChatMessage & {
	call?: {
		silent?: boolean
	}
}

/**
 * Returns correct mention type for self actor
 */
const SELF_MENTION_TYPE = {
	[ATTENDEE.ACTOR_TYPE.USERS]: MENTION.TYPE.USER,
	[ATTENDEE.ACTOR_TYPE.FEDERATED_USERS]: MENTION.TYPE.FEDERATED_USER,
	[ATTENDEE.ACTOR_TYPE.EMAILS]: MENTION.TYPE.EMAIL,
	[ATTENDEE.ACTOR_TYPE.GUESTS]: MENTION.TYPE.GUEST,
} as const

type SelfMentionTypeKey = keyof typeof SELF_MENTION_TYPE

/**
 * Sync with server-side constant SYSTEM_MESSAGE_TYPE_RELAY in lib/Signaling/Listener.php
 */
const SYSTEM_MESSAGE_TYPE_RELAY = [
	MESSAGE.SYSTEM_TYPE.CALL_STARTED, // 'call_started',
	MESSAGE.SYSTEM_TYPE.CALL_JOINED, // 'call_joined',
	MESSAGE.SYSTEM_TYPE.CALL_LEFT, // 'call_left',
	MESSAGE.SYSTEM_TYPE.CALL_ENDED, // 'call_ended',
	MESSAGE.SYSTEM_TYPE.CALL_ENDED_EVERYONE, // 'call_ended_everyone',
	MESSAGE.SYSTEM_TYPE.THREAD_CREATED, // 'thread_created',
	MESSAGE.SYSTEM_TYPE.THREAD_RENAMED, // 'thread_renamed',
	MESSAGE.SYSTEM_TYPE.MESSAGE_DELETED, // 'message_deleted',
	MESSAGE.SYSTEM_TYPE.MESSAGE_EDITED, // 'message_edited',
	MESSAGE.SYSTEM_TYPE.OWNER_PROMOTED, // 'owner_promoted',
	MESSAGE.SYSTEM_TYPE.OWNER_DEMOTED, // 'owner_demoted',
	MESSAGE.SYSTEM_TYPE.MODERATOR_PROMOTED, // 'moderator_promoted',
	MESSAGE.SYSTEM_TYPE.MODERATOR_DEMOTED, // 'moderator_demoted',
	MESSAGE.SYSTEM_TYPE.GUEST_MODERATOR_PROMOTED, // 'guest_moderator_promoted',
	MESSAGE.SYSTEM_TYPE.GUEST_MODERATOR_DEMOTED, // 'guest_moderator_demoted',
	MESSAGE.SYSTEM_TYPE.FILE_SHARED, // 'file_shared',
	MESSAGE.SYSTEM_TYPE.OBJECT_SHARED, // 'object_shared',
	MESSAGE.SYSTEM_TYPE.HISTORY_CLEARED, // 'history_cleared',
	MESSAGE.SYSTEM_TYPE.POLL_VOTED, // 'poll_voted',
	MESSAGE.SYSTEM_TYPE.POLL_CLOSED, // 'poll_closed',
	MESSAGE.SYSTEM_TYPE.RECORDING_STARTED, // 'recording_started',
	MESSAGE.SYSTEM_TYPE.RECORDING_STOPPED, // 'recording_stopped',
] as const

/**
 * System messages that aren't necessary to translate
 */
const SYSTEM_MESSAGE_TYPE_UNTRANSLATED = [
	MESSAGE.SYSTEM_TYPE.REACTION,
	MESSAGE.SYSTEM_TYPE.REACTION_DELETED,
	MESSAGE.SYSTEM_TYPE.REACTION_REVOKED,
	MESSAGE.SYSTEM_TYPE.MESSAGE_DELETED,
	MESSAGE.SYSTEM_TYPE.MESSAGE_EDITED,
	MESSAGE.SYSTEM_TYPE.THREAD_CREATED,
	MESSAGE.SYSTEM_TYPE.THREAD_RENAMED,
] as const

/**
 * System messages that aren't shown separately in the chat
 */
const SYSTEM_MESSAGE_TYPE_HIDDEN = [
	MESSAGE.SYSTEM_TYPE.REACTION,
	MESSAGE.SYSTEM_TYPE.REACTION_DELETED,
	MESSAGE.SYSTEM_TYPE.REACTION_REVOKED,
	MESSAGE.SYSTEM_TYPE.POLL_VOTED,
	MESSAGE.SYSTEM_TYPE.MESSAGE_DELETED,
	MESSAGE.SYSTEM_TYPE.MESSAGE_EDITED,
	MESSAGE.SYSTEM_TYPE.THREAD_CREATED,
	MESSAGE.SYSTEM_TYPE.THREAD_RENAMED,
] as const

/**
 * Returns whether the actor is CLI (Administrator)
 *
 * @param message Chat message
 */
function cliIsActor(message: ChatMessage) {
	return message.messageParameters.actor.id === ATTENDEE.ACTOR_CLI_ID
		&& message.messageParameters.actor.type === MENTION.TYPE.GUEST
}

/**
 * Returns whether the conversation is one-to-one
 *
 * @param type conversation type
 */
function conversationIsOneToOne(type: number) {
	return type === CONVERSATION.TYPE.ONE_TO_ONE
		|| type === CONVERSATION.TYPE.ONE_TO_ONE_FORMER
}

/**
 * Returns whether the call is started silently
 *
 * @param message conversation type
 */
function callIsSilent(message: ChatMessageCallStarted) {
	return message.call?.silent === true
}

/**
 * Returns correct mention type for self (when guest, id contains a prefix)
 *
 * @param actorId user id
 * @param actorType user type
 */
function selfMentionId(actorId: string, actorType: string) {
	if (actorType === ATTENDEE.ACTOR_TYPE.GUESTS) {
		return `${MENTION.TYPE.GUEST}/${actorId}`
	}
	return actorId
}

/**
 * Returns correct mention type for self ('users' -> 'user', etc.)
 *
 * @param actorType user type
 */
function selfMentionType(actorType: string) {
	return SELF_MENTION_TYPE[actorType as SelfMentionTypeKey] ?? MENTION.TYPE.GUEST
}

/**
 * Returns whether the actor is message author
 *
 * @param message Chat message
 * @param conversation Current conversation
 */
function authorIsActor(message: ChatMessage, conversation: Conversation) {
	const actor = message.messageParameters.actor
	if (conversation.remoteServer && actor.type === MENTION.TYPE.USER) {
		// Relayed actorType and actorId are in the local view, parameters stay in the host's view
		if (actor.server === getBaseUrl()) {
			return message.actorType === ATTENDEE.ACTOR_TYPE.USERS && message.actorId === actor.id
		}
		const server = toCloudIdServer(actor.server || conversation.remoteServer)
		return message.actorType === ATTENDEE.ACTOR_TYPE.FEDERATED_USERS && message.actorId === `${actor.id}@${server}`
	}

	if (message.actorType === ATTENDEE.ACTOR_TYPE.FEDERATED_USERS) {
		// Federated authors have the actorId 'user@server', while the actor parameter
		// is a user with the separate `server` field (from the host's point of view)
		return actor.type === MENTION.TYPE.USER
			&& 'server' in actor && !!actor.server
			&& message.actorId === `${actor.id}@${actor.server}`
	}

	return selfMentionId(message.actorId, message.actorType) === actor.id
		&& selfMentionType(message.actorType) === actor.type
		&& !('server' in actor && actor.server)
}

/**
 * Returns server URL as in cloud ids (only https:// is stripped)
 *
 * @param url server URL
 */
function toCloudIdServer(url: string) {
	return url.replace(/^https:\/\//, '')
}

/**
 * Returns whether the parameter is current user, as seen from the host of a federated conversation
 *
 * @param parameter Rich object parameter
 * @param conversation Current conversation
 */
function selfIsFederatedParameter(parameter: ChatMessage['messageParameters'][string], conversation: Conversation) {
	return parameter.type === MENTION.TYPE.USER
		&& parameter.id === conversation.actorId
		&& parameter.server === getBaseUrl()
}

/**
 * Returns whether the actor is current user (You)
 *
 * @param message Chat message
 * @param conversation Current conversation
 */
function selfIsActor(message: ChatMessage, conversation: Conversation) {
	const actor = message.messageParameters.actor
	// Relayed messages are in the host's view, where current user is federated
	if (conversation.remoteServer) {
		return selfIsFederatedParameter(actor, conversation)
	}

	return actor.id === conversation.actorId
		&& actor.type === selfMentionType(conversation.actorType)
		&& !actor.server
}

/**
 * Returns whether the affected user is current user (you)
 *
 * @param message Chat message
 * @param conversation Current conversation
 */
function selfIsUser(message: ChatMessage, conversation: Conversation) {
	const user = message.messageParameters.user
	if (conversation.remoteServer) {
		return selfIsFederatedParameter(user, conversation)
	}

	return user.id === selfMentionId(conversation.actorId, conversation.actorType)
		&& user.type === selfMentionType(conversation.actorType)
		&& !user.server
}

/**
 * Matches a file-sharing rich object parameter key ('file', 'file-1', 'file-2', …)
 */
const FILE_KEY_REGEX = /^file(?:-\d+)?$/

/**
 * Matches a file-sharing rich object parameter key ('{file}', '{file-1}', '{file-2}', …)
 */
const FILE_PLACEHOLDERS_REGEX = /^\s*(?:\{file(?:-\d+)?\}\s*)+$/
// Markdown code blocks and inline code, see ChatManager::MARKDOWN_CODE_REGEX_NO_MODIFIERS
const MARKDOWN_CODE_REGEX = /^```.*?^```|^~~~.*?^~~~|`[^`\n]*`/gms
// First alternative: copy of URL_PATTERN from @nextcloud/vue (src/components/NcRichText/helpers.ts, not exported) and
// IURLGenerator::URL_REGEX on the server. The trailing lookahead lets links separated by a single space both match.
// Second alternative: markdown links like [text](https://example.tld), see AttachmentService::MARKDOWN_LINK_REGEX
const URL_REGEX = /(?:(?:\s|^)(https?:\/\/[-A-Z0-9+_.]+(?::[0-9]+)?(?:\/[-A-Z0-9+&@#%?=~_|!:,.;()]*)*)(?=\s|$))|(?:\[[^\]\n]*\]\((https?:\/\/[-A-Z0-9+_.]+(?::[0-9]+)?(?:\/[-A-Z0-9+&@#%?=~_|!:,.;()]*)*)\))/gim

/**
 * Returns all keys of files shared with the message ('file', 'file-1', …)
 *
 * @param message Chat message (or an object with messageParameters)
 */
export function getFileKeys(message: Pick<ChatMessage, 'messageParameters'>) {
	return Object.keys(message.messageParameters ?? {}).filter((key) => FILE_KEY_REGEX.test(key))
}

/**
 * Checks whether a message parameter should be rendered as a preview in a FilePreviewsWrapper
 * (Contact cards with mimetype 'text/vcard' are rendered separately)
 *
 * @param key key of the message parameter ('file', 'file-1', …)
 * @param parameter the message parameter itself
 * @param parameter.mimetype the parameter's mimetype, if any
 */
export function isFilePreviewParameter(key: string, parameter: { mimetype?: string }): boolean {
	return FILE_KEY_REGEX.test(key) && parameter.mimetype !== 'text/vcard'
}

/**
 * Returns keys of files shared with the message to be rendered with a FilePreviewsWrapper
 *
 * @param message Chat message (or an object with messageParameters)
 */
export function getFilePreviewKeys(message: Pick<ChatMessage, 'messageParameters'>) {
	return getFileKeys(message).filter((key) => isFilePreviewParameter(key, message.messageParameters[key]))
}

/**
 * Returns whether the given message shares a file (has a rich object parameter with a key starting with 'file').
 *
 * @param message Chat message (or an object with messageParameters)
 */
export function isFileShareMessage(message: Pick<ChatMessage, 'messageParameters'>): boolean {
	return getFileKeys(message).length > 0
}

/**
 * Returns the unique links in the given text, plain and markdown links, outside of code
 *
 * @param text message text
 */
export function getMessageLinks(text: string): string[] {
	// Replace code with a non-whitespace character, so it does not create new link boundaries
	const textWithoutCode = text.replace(MARKDOWN_CODE_REGEX, '`')
	return [...new Set([...textWithoutCode.matchAll(URL_REGEX)].map((match) => match[1] ?? match[2]))]
}

/**
 * Returns whether the given link points to this Nextcloud instance
 *
 * @param link absolute URL
 */
export function isInstanceLink(link: string): boolean {
	const baseUrl = getBaseUrl()
	return link === baseUrl || link.startsWith(baseUrl + '/')
}

/**
 * Returns whether the given message is a plain chat message containing a link
 *
 * @param message Chat message
 */
export function isLinkShareMessage(message: Pick<ChatMessage, 'message' | 'messageType' | 'messageParameters'>): boolean {
	return message.messageType === MESSAGE.TYPE.COMMENT
		&& !message.messageParameters?.object
		&& !isFileShareMessage(message)
		&& getMessageLinks(message.message).length > 0
}

/**
 * Returns whether the given text consists of file placeholders only ('{file}', '{file-1} {file-2}', …), without caption
 *
 * @param text message text
 */
export function hasOnlyFilePlaceholders(text: string): boolean {
	return FILE_PLACEHOLDERS_REGEX.test(text)
}

/**
 * Returns whether the given id belongs to a temporary message
 *
 * @param id message id
 */
export function isTemporaryId(id: ChatMessage['id'] | string): boolean {
	return id.toString().startsWith('temp-')
}

/**
 * Returns whether the given message is not sent yet. A combined file share's own id is
 * taken from whichever message is currently last in the group, so it can already be a
 * confirmed (non-temporary) id even while other files of the same group are still in
 * flight. combinedMessageIds is checked instead, so any still-temporary file in the
 * group is caught.
 *
 * @param message Chat message
 */
export function isTemporaryMessage(message: ChatMessage): boolean {
	const combinedMessageIds = (message as ChatMessage & { combinedMessageIds?: ChatMessage['id'][] }).combinedMessageIds
	return combinedMessageIds
		? combinedMessageIds.some(isTemporaryId)
		: isTemporaryId(message.id)
}

// Expirations further away than this are not pointed out in the chat
const EXPIRATION_NOTICE_MAX_DAYS = 90

/**
 * Returns whether a message expires soon enough to point it out in the chat
 *
 * @param secondsLeft time until the expiration, in seconds (0 or less: does not expire or already expired)
 */
export function isMessageExpiringSoon(secondsLeft: number): boolean {
	// Rounded to days, so a small clock difference with the server does not matter
	return secondsLeft > 0
		&& Math.round(secondsLeft * 1000 / ONE_DAY_IN_MS) <= EXPIRATION_NOTICE_MAX_DAYS
}

/**
 * Returns whether the given system message should be hidden in the UI
 *
 * @param message Chat message
 * @return whether the message is hidden in the UI
 */
export function isHiddenSystemMessage(message: ChatMessage): boolean {
	// System message for auto unpin
	if (message.systemMessage === MESSAGE.SYSTEM_TYPE.MESSAGE_UNPINNED
		&& message.actorType === ATTENDEE.ACTOR_TYPE.GUESTS
		&& message.actorId === ATTENDEE.ACTOR_SYSTEM_ID) {
		return true
	}

	return SYSTEM_MESSAGE_TYPE_HIDDEN.includes(message.systemMessage)
}

/**
 * Returns localized system message
 *
 * @param message Chat message
 * @param conversation Current conversation
 * @return localized string
 */
export function tryLocalizeSystemMessage(message: ChatMessage, conversation: Conversation): string {
	if (SYSTEM_MESSAGE_TYPE_UNTRANSLATED.includes(message.systemMessage)) {
		// Don't localize hidden system messages, keep original
		return message.message
	}

	if (!SYSTEM_MESSAGE_TYPE_RELAY.includes(message.systemMessage)) {
		// Don't localize non-supported relayed system messages, do polling
		throw new Error()
	}

	switch (message.systemMessage) {
		case MESSAGE.SYSTEM_TYPE.CALL_STARTED: {
			if (callIsSilent(message)) {
				if (selfIsActor(message, conversation)) {
					return conversationIsOneToOne(conversation.type)
						? t('spreed', 'Outgoing silent call')
						: t('spreed', 'You started a silent call')
				} else {
					return conversationIsOneToOne(conversation.type)
						? t('spreed', 'Incoming silent call')
						: t('spreed', '{actor} started a silent call')
				}
			} else {
				if (selfIsActor(message, conversation)) {
					return conversationIsOneToOne(conversation.type)
						? t('spreed', 'Outgoing call')
						: t('spreed', 'You started a call')
				} else {
					return conversationIsOneToOne(conversation.type)
						? t('spreed', 'Incoming call')
						: t('spreed', '{actor} started a call')
				}
			}
		}
		case MESSAGE.SYSTEM_TYPE.CALL_JOINED: {
			return selfIsActor(message, conversation)
				? t('spreed', 'You joined the call')
				: t('spreed', '{actor} joined the call')
		}
		case MESSAGE.SYSTEM_TYPE.CALL_LEFT: {
			return selfIsActor(message, conversation)
				? t('spreed', 'You left the call')
				: t('spreed', '{actor} left the call')
		}
		case MESSAGE.SYSTEM_TYPE.CALL_ENDED:
		case MESSAGE.SYSTEM_TYPE.CALL_ENDED_EVERYONE: {
			// Original method #parseCall ~ 150 lines of PHP code
			// requires to know amount of guests, duration, $maxDurationWasReached
			// doesn't worth localizing on client side
			throw new Error()
		}
		case MESSAGE.SYSTEM_TYPE.MODERATOR_PROMOTED:
		case MESSAGE.SYSTEM_TYPE.GUEST_MODERATOR_PROMOTED: {
			if (selfIsActor(message, conversation)) {
				return t('spreed', 'You promoted {user} to moderator')
			} else if (selfIsUser(message, conversation)) {
				return cliIsActor(message)
					? t('spreed', 'An administrator promoted you to moderator')
					: t('spreed', '{actor} promoted you to moderator')
			}
			return cliIsActor(message)
				? t('spreed', 'An administrator promoted {user} to moderator')
				: t('spreed', '{actor} promoted {user} to moderator')
		}
		case MESSAGE.SYSTEM_TYPE.MODERATOR_DEMOTED:
		case MESSAGE.SYSTEM_TYPE.GUEST_MODERATOR_DEMOTED: {
			if (selfIsActor(message, conversation)) {
				return t('spreed', 'You demoted {user} from moderator')
			} else if (selfIsUser(message, conversation)) {
				return cliIsActor(message)
					? t('spreed', 'An administrator demoted you from moderator')
					: t('spreed', '{actor} demoted you from moderator')
			}
			return cliIsActor(message)
				? t('spreed', 'An administrator demoted {user} from moderator')
				: t('spreed', '{actor} demoted {user} from moderator')
		}
		case MESSAGE.SYSTEM_TYPE.FILE_SHARED:
		case MESSAGE.SYSTEM_TYPE.OBJECT_SHARED: {
			// Backend transforms both 'file_shared' and 'object_shared' to normal chat message,
			// these should not be received by client
			throw new Error()
		}
		case MESSAGE.SYSTEM_TYPE.HISTORY_CLEARED: {
			return selfIsActor(message, conversation)
				? t('spreed', 'You cleared the history of the conversation')
				: t('spreed', '{actor} cleared the history of the conversation')
		}
		case MESSAGE.SYSTEM_TYPE.POLL_VOTED: {
			return t('spreed', 'Someone voted on the poll {poll}')
		}
		case MESSAGE.SYSTEM_TYPE.POLL_CLOSED: {
			return selfIsActor(message, conversation)
				? t('spreed', 'You ended the poll {poll}')
				: t('spreed', '{actor} ended the poll {poll}')
		}
		case MESSAGE.SYSTEM_TYPE.RECORDING_STARTED: {
			return selfIsActor(message, conversation)
				? t('spreed', 'You started the video recording')
				: t('spreed', '{actor} started the video recording')
		}
		case MESSAGE.SYSTEM_TYPE.RECORDING_STOPPED: {
			return selfIsActor(message, conversation)
				? t('spreed', 'You stopped the video recording')
				: t('spreed', '{actor} stopped the video recording')
		}
		default: {
			// Don't localize non-supported relayed system messages, do polling
			throw new Error()
		}
	}
}

/**
 * Returns localized deleted message
 *
 * @param message Deleted chat message
 * @param conversation Current conversation
 * @return localized string
 */
export function tryLocalizeDeletedMessage(message: ChatMessage, conversation: Conversation): string {
	if (selfIsActor(message, conversation)) {
		return t('spreed', 'Message deleted by you')
	} else if (authorIsActor(message, conversation)) {
		return t('spreed', 'Message deleted by author')
	} else {
		return t('spreed', 'Message deleted by {actor}')
	}
}
