/*!
 * SPDX-FileCopyrightText: 2024 Nextcloud GmbH and Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

import type { AutocompleteResult } from './core.ts'
import type {
	components as componentsAdmin,
	operations as operationsAdmin,
} from './openapi/openapi-administration.ts'
import type {
	components as componentsFed,
	operations as operationsFed,
} from './openapi/openapi-federation.ts'
import type { components, operations } from './openapi/openapi.ts'

// General
type ApiResponse<T> = Promise<{ data: T }>
type ApiResponseHeaders<T extends { headers: object }> = {
	[K in keyof T['headers'] as Lowercase<string & K>]: T['headers'][K];
}
type ApiResponseUnwrapped<T> = Promise<{
	data: {
		ocs: {
			meta: components['schemas']['OCSMeta']
			data: T
		}
	}
}>

// Reverse generic type to extract the data type from ApiResponse
export type ApiExtractedOcsData<T> = T extends ApiResponse<infer U>
	? U extends { ocs: { data: infer D } } ? D : never
	: never

export type TokenMap<T> = Record<string, T>
export type IdMap<T> = Record<number | string, T>
export type TokenIdMap<T> = TokenMap<IdMap<T>>

type BigInt<T, K extends PropertyKey = 'id'>
	= K extends keyof T
		? Omit<T, K> & Record<K, string>
		: T & Record<K, string>

type SpreedCapabilities = components['schemas']['Capabilities']

// From https://github.com/nextcloud/password_policy/blob/master/lib/Capabilities.php
type PasswordPolicyCapabilities = {
	minLength: number
	enforceNonCommonPassword: boolean
	enforceNumericCharacters: boolean
	enforceSpecialCharacters: boolean
	enforceUpperLowerCase: boolean
	api: {
		generate: string
		validate: string
	}
}
// From https://github.com/nextcloud/calendar/blob/main/lib/AppInfo/Capabilities.php
type CalendarCapabilities = {
	webui: boolean
}

// From https://github.com/nextcloud/circles/blob/master/lib/AppInfo/Capabilities.php
type CirclesCapabilities = {
	version: string
}

// From https://github.com/nextcloud/guests/blob/master/lib/AppInfo/Capabilities.php
type GuestsCapabilities = {
	enabled: boolean
}

// Capabilities
export type Capabilities = {
	spreed: SpreedCapabilities
	calendar?: CalendarCapabilities
	circles?: CirclesCapabilities
	guests?: GuestsCapabilities
	password_policy?: PasswordPolicyCapabilities
}

export type getCapabilitiesResponse = ApiResponse<operations['room-get-capabilities']['responses'][200]['content']['application/json']>

// Initial state
export type InitialState = {
	spreed: {
		federation_allowed_groups: { id: string, displayname: string }[]
		federation_enabled: boolean
		federation_incoming_enabled: boolean
		federation_only_trusted_servers: boolean
		federation_outgoing_enabled: boolean
		has_cache_configured: boolean
		has_valid_subscription: boolean
		matrix_allowed_groups: { id: string, displayname: string }[]
		matrix_enabled: boolean
		signaling_mode: string
		signaling_servers: {
			hideWarning: boolean
			secret: string
			servers: { server: string, verify: boolean }[]
		}
	}
}

// Notifications
type NotificationActionType = 'WEB' | 'POST' | 'DELETE' | string & {}
type NotificationAction = {
	label: string
	link: string
	type: NotificationActionType
	primary: boolean
}

type RichObjectParameter = components['schemas']['RichObjectParameter']
type RichObject<T extends keyof RichObjectParameter = 'id' | 'name' | 'type'> = Pick<RichObjectParameter, 'id' | 'name' | 'type' | T>
export type Notification<T = Record<string, RichObject & Record<string, unknown>>> = {
	notificationId: number
	app: string
	user: string
	datetime: string
	objectType: string
	objectId: string
	subject: string
	message: string
	link: string
	subjectRich: string
	subjectRichParameters: T
	messageRich: string
	messageRichParameters: T
	icon: string
	shouldNotify: true
	actions: NotificationAction[]
}

export type NotificationEvent = {
	action: {
		type: NotificationAction['type']
		url: NotificationAction['link']
	}
	notification: Notification
	cancelAction: boolean
}

// Signaling
export type SignalingSettings = components['schemas']['SignalingSettings']

export type InternalSignalingSession = components['schemas']['SignalingSession']

// Based on https://github.com/strukturag/nextcloud-spreed-signaling/blob/master/api_signaling.go:
// EventServerMessage - room - Join
export type StandaloneSignalingJoinSession = {
	userid: string
	user?:
		| { displayname: string }
		| { callid: string, number: string, type: string } // Phone number
	sessionid: string // Standalone signaling id
	roomsessionid?: string // Nextcloud id
	features?: string[]
	federated?: boolean
}

// EventServerMessage - room - Leave
export type StandaloneSignalingLeaveSession = string // Standalone signaling id

// EventServerMessage - participants - Update
export type StandaloneSignalingUpdateSession = {
	inCall: number
	lastPing: number
	sessionId: string // Standalone signaling id
	nextcloudSessionId?: string // Nextcloud id
	participantPermissions?: number
	participantType?: number
	userId?: string
	// Since Talk v20, treat as optional
	actorId?: string
	actorType?: string
	displayName?: string
	// Internal participant (Recording server, phone number)
	features?: string[]
	internal?: boolean
	// Phone number only
	virtual?: boolean
}

export type SignalingSessionPayload = InternalSignalingSession
	| StandaloneSignalingJoinSession
	| StandaloneSignalingUpdateSession

// MessageServerMessage - data, any message sent from one session to another,
// with the sender added as "from" when it is received (see utils/signaling.js)
export type SignalingMessage = {
	type: string
	from?: string // Standalone signaling id of the sender
	[key: string]: unknown
}

// MessageServerMessage - data, sent by the live transcription service (see docs/signaling-messages.md)
export type TranscriptSignalingMessage = {
	type: 'transcript'
	from?: string // Standalone signaling id of the live transcription service
	speakerSessionId: string // Standalone signaling id of the speaker
	message: string
	langId: string
	final?: boolean // Missing means true
	seq?: number // Only with final texts of services that provide a history
	actorType?: string
	actorId?: string
	actorDisplayName?: string
}

// Conversations
export type Conversation = components['schemas']['Room'] & {
	// internal parameter up to mock a conversation object
	isDummyConversation?: true
}

export type getAllConversationsParams = operations['room-get-rooms']['parameters']['query']
export type getAllConversationsResponse = ApiResponse<operations['room-get-rooms']['responses'][200]['content']['application/json']>
export type getSingleConversationResponse = ApiResponse<operations['room-get-single-room']['responses'][200]['content']['application/json']>
export type getNoteToSelfConversationResponse = ApiResponse<operations['room-get-note-to-self-conversation']['responses'][200]['content']['application/json']>
export type getListedConversationsParams = operations['room-get-listed-rooms']['parameters']['query']
export type getListedConversationsResponse = ApiResponse<operations['room-get-listed-rooms']['responses'][200]['content']['application/json']>

export type createConversationParams = Required<operations['room-create-room']>['requestBody']['content']['application/json']
export type createConversationResponse = ApiResponse<operations['room-create-room']['responses'][200]['content']['application/json']>
export type legacyCreateConversationParams = Pick<createConversationParams, 'roomType' | 'roomName' | 'password' | 'objectType' | 'objectId' | 'invite' | 'source'>
export type deleteConversationResponse = ApiResponse<operations['room-delete-room']['responses'][200]['content']['application/json']>
export type unbindConversationFromObjectResponse = ApiResponse<operations['room-unbind-room-from-object']['responses'][200]['content']['application/json']>

export type setConversationNameParams = Required<operations['room-rename-room']>['requestBody']['content']['application/json']
export type setConversationNameResponse = ApiResponse<operations['room-rename-room']['responses'][200]['content']['application/json']>
export type setConversationPasswordParams = Required<operations['room-set-password']>['requestBody']['content']['application/json']
export type setConversationPasswordResponse = ApiResponse<operations['room-set-password']['responses'][200]['content']['application/json']>
export type setConversationDescriptionParams = Required<operations['room-set-description']>['requestBody']['content']['application/json']
export type setConversationDescriptionResponse = ApiResponse<operations['room-set-description']['responses'][200]['content']['application/json']>
export type addConversationToFavoritesResponse = ApiResponse<operations['room-add-to-favorites']['responses'][200]['content']['application/json']>
export type removeConversationFromFavoritesResponse = ApiResponse<operations['room-remove-from-favorites']['responses'][200]['content']['application/json']>
export type archiveConversationResponse = ApiResponse<operations['room-archive-conversation']['responses'][200]['content']['application/json']>
export type unarchiveConversationResponse = ApiResponse<operations['room-unarchive-conversation']['responses'][200]['content']['application/json']>
export type preserveConversationResponse = ApiResponse<operations['room-preserve-conversation']['responses'][200]['content']['application/json']>
export type unpreserveConversationResponse = ApiResponse<operations['room-unpreserve-conversation']['responses'][200]['content']['application/json']>
export type setConversationNotifyLevelParams = Required<operations['room-set-notification-level']>['requestBody']['content']['application/json']
export type setConversationNotifyLevelResponse = ApiResponse<operations['room-set-notification-level']['responses'][200]['content']['application/json']>
export type setConversationNotifyCallsParams = Required<operations['room-set-notification-calls']>['requestBody']['content']['application/json']
export type setConversationNotifyCallsResponse = ApiResponse<operations['room-set-notification-calls']['responses'][200]['content']['application/json']>
export type makeConversationPublicParams = Required<operations['room-make-public']>['requestBody']['content']['application/json']
export type makeConversationPublicResponse = ApiResponse<operations['room-make-public']['responses'][200]['content']['application/json']>
export type makeConversationPrivateResponse = ApiResponse<operations['room-make-private']['responses'][200]['content']['application/json']>
export type setConversationSipParams = Required<operations['room-setsip-enabled']>['requestBody']['content']['application/json']
export type setConversationSipResponse = ApiResponse<operations['room-setsip-enabled']['responses'][200]['content']['application/json']>
export type setConversationLobbyParams = Required<operations['room-set-lobby']>['requestBody']['content']['application/json']
export type setConversationLobbyResponse = ApiResponse<operations['room-set-lobby']['responses'][200]['content']['application/json']>
export type setConversationRecordingParams = Required<operations['room-set-recording-consent']>['requestBody']['content']['application/json']
export type setConversationRecordingResponse = ApiResponse<operations['room-set-recording-consent']['responses'][200]['content']['application/json']>
export type setConversationReadonlyParams = Required<operations['room-set-read-only']>['requestBody']['content']['application/json']
export type setConversationReadonlyResponse = ApiResponse<operations['room-set-read-only']['responses'][200]['content']['application/json']>
export type setConversationListableParams = Required<operations['room-set-listable']>['requestBody']['content']['application/json']
export type setConversationListableResponse = ApiResponse<operations['room-set-listable']['responses'][200]['content']['application/json']>
export type setConversationMentionsPermissionsParams = Required<operations['room-set-mention-permissions']>['requestBody']['content']['application/json']
export type setConversationMentionsPermissionsResponse = ApiResponse<operations['room-set-mention-permissions']['responses'][200]['content']['application/json']>
export type setConversationGuestUploadsParams = Required<operations['room-set-guest-uploads']>['requestBody']['content']['application/json']
export type setConversationGuestUploadsResponse = ApiResponse<operations['room-set-guest-uploads']['responses'][200]['content']['application/json']>
export type getConversationGuestUploadsResponse = ApiResponse<operations['room-get-guest-uploads']['responses'][200]['content']['application/json']>
export type setConversationPermissionsParams = Required<operations['room-set-permissions']>['requestBody']['content']['application/json']
export type setConversationPermissionsResponse = ApiResponse<operations['room-set-permissions']['responses'][200]['content']['application/json']>
export type setConversationMessageExpirationParams = Required<operations['room-set-message-expiration']>['requestBody']['content']['application/json']
export type setConversationMessageExpirationResponse = ApiResponse<operations['room-set-message-expiration']['responses'][200]['content']['application/json']>
export type markConversationAsImportantResponse = ApiResponse<operations['room-mark-conversation-as-important']['responses'][200]['content']['application/json']>
export type markConversationAsUnimportantResponse = ApiResponse<operations['room-mark-conversation-as-unimportant']['responses'][200]['content']['application/json']>
export type markConversationAsSensitiveResponse = ApiResponse<operations['room-mark-conversation-as-sensitive']['responses'][200]['content']['application/json']>
export type markConversationAsInsensitiveResponse = ApiResponse<operations['room-mark-conversation-as-insensitive']['responses'][200]['content']['application/json']>

export type JoinRoomFullResponse = {
	headers: ApiResponseHeaders<operations['room-join-room']['responses']['200']>
	data: operations['room-join-room']['responses']['200']['content']['application/json']
}

// Call
export type fetchPeersResponse = ApiResponse<operations['call-get-peers-for-call']['responses'][200]['content']['application/json']>
export type callSIPDialOutResponse = ApiResponse<operations['call-sip-dial-out']['responses'][201]['content']['application/json']>

/* eslint-disable @typescript-eslint/no-explicit-any --
 * Arguments of function types are contravariant in strict mode, so the
 * "any" type is required here, as the "unknown" type would prevent
 * assigning a function type with narrower argument types.
 */
type SuperEmittedMixin<T> = {
	on(event: string, handler: (self: T, ...args: any[]) => void): void
	off(event: string, handler: (self: T, ...args: any[]) => void): void
}
/* eslint-enable @typescript-eslint/no-explicit-any */

export interface CallParticipantCollection extends SuperEmittedMixin<CallParticipantCollection> {
	callParticipantModels: Array<CallParticipantModel>

	add(options: CallParticipantModelOptions): CallParticipantModel
	get(peerId: string): CallParticipantModel | undefined
	remove(peerId: string): boolean
}

export type CallParticipantModelOptions = {
	peerId: string
	webRtc: WebRtc
}

export interface CallParticipantModel extends SuperEmittedMixin<CallParticipantModel> {
	get(key: string): unknown
	set(key: string, value: unknown): void

	destroy(): void
	forceMute(): void
	setPeer(peer: unknown | null): void
	setScreenPeer(screenPeer: unknown | null): void
	setActor(actor: string | null): void
	setUserId(userId: string): void
	setNameForUserFromPeerNick(nick: string): void
	setNextcloudSessionId(nextcloudSessionId: string): void
	setVideoBlocked(blocked: boolean): void
	setSimulcastVideoQuality(quality: number): void
	setSimulcastScreenQuality(quality: number): void
}

export interface LocalCallParticipantModel extends SuperEmittedMixin<LocalCallParticipantModel> {
	get(key: string): unknown
	set(key: string, value: unknown): void

	setWebRtc(webRtc: WebRtc): void
	setPeerId(peerId: string): void
	setPeer(peer: unknown | null): void
	setPeerNeeded(peerNeeded: boolean): void
	setScreenPeer(screenPeer: unknown | null): void
	setName(name: string): void
	sendReaction(reaction: string): void
}

export interface LocalMediaModel extends SuperEmittedMixin<LocalMediaModel> {
	attributes: {
		localStream: unknown | null
		audioAvailable: boolean
		audioEnabled: boolean
		speaking: boolean
		speakingWhileMuted: boolean
		currentVolume: number
		volumeThreshold: number
		videoAvailable: boolean
		videoEnabled: boolean
		virtualBackgroundAvailable: boolean
		virtualBackgroundEnabled: boolean
		virtualBackgroundType: string | null
		virtualBackgroundBlurStrength: number | null
		virtualBackgroundUrl: string | null
		localScreen: unknown | null
		token: string
		raisedHand: { state: boolean, timestamp: number | null }
	}

	get(key: string): unknown
	set(key: string, value: unknown): void

	getWebRtc(): WebRtc
	setWebRtc(webRtc: WebRtc): void
	enableAudio(): void
	disableAudio(): void
	enableVideo(): void
	disableVideo(): void
	enableNoiseSuppression(): void
	disableNoiseSuppression(): void
	enableVirtualBackground(): void
	setVirtualBackgroundBlur(blurStrength: number, globalBlurVirtualBackground: boolean): void
	setVirtualBackgroundImage(imageUrl: string): void
	setVirtualBackgroundVideo(videoUrl: string): void
	disableVirtualBackground(): void
	shareScreen(mode: string | undefined, callback: () => void): void
	stopSharingScreen(): void
	toggleHandRaised(raised: boolean): void
}

export type Signaling = {
	settings: {
		userId: string | null
	}
}

export type InternalWebRtc = {
	isAudioEnabled(): boolean
	isVideoEnabled(): boolean
	isSpeaking(): boolean
}

export type WebRtc = {
	on(event: string, handler: () => void): void
	off(event: string, handler: () => void): void
	emit(event: string): void

	sendDataChannelToAll(channel: string, message: string, payload?: string | object): void
	sendToAll(message: string, payload: object): void

	sendDataChannelTo(peerId: string, channel: string, message: string, payload?: string | object): void
	sendTo(peerId: string, messageType: string, payload: object): void

	connection: Signaling
	webrtc: InternalWebRtc
}

// Participants
export type ParticipantStatus = {
	status?: string | null
	message?: string | null
	icon?: string | null
	clearAt?: number | null
}
export type Participant = components['schemas']['Participant']
export type ParticipantSearchResult = AutocompleteResult & {
	status: ParticipantStatus | ''
}

export type importEmailsParams = Required<operations['room-import-emails-as-participants']>['requestBody']['content']['application/json']
export type importEmailsResponse = ApiResponse<operations['room-import-emails-as-participants']['responses'][200]['content']['application/json']>

// Chats
export type Mention = RichObject<'server' | 'call-type' | 'icon-url'> & { 'mention-id'?: string }
// Rich object of a 'call' reference (TalkReferenceProvider)
export type CallReference = Pick<RichObjectParameter, 'id' | 'name' | 'call-type' | 'message-id'> & {
	link: string
	description?: string
	'avatar-version'?: string
	'user-id'?: string
	'actor-type'?: string
	'actor-id'?: string
	'actor-display-name'?: string
	timestamp?: string
}
export type File = RichObject<'size' | 'path' | 'link' | 'mimetype' | 'preview-available'> & {
	etag: string
	permissions: string
	width: string
	height: string
}
export type ChatMessage = components['schemas']['ChatMessageWithParent']
/* This supports Snowflake ID */
export type BigIntChatMessage = BigInt<ChatMessage>

export type ChatTask = SummarizeChatTask & {
	fromMessageId: number
	summary?: string
}

export type ScheduledMessage = components['schemas']['ScheduledMessage']

export type receiveMessagesParams = operations['chat-receive-messages']['parameters']['query']
export type receiveMessagesResponse = ApiResponse<operations['chat-receive-messages']['responses'][200]['content']['application/json']>
export type getMessageContextParams = operations['chat-get-message-context']['parameters']['query']
export type getMessageContextResponse = ApiResponse<operations['chat-get-message-context']['responses'][200]['content']['application/json']>
export type postNewMessageParams = operations['chat-send-message']['requestBody']['content']['application/json']
export type postNewMessageResponse = ApiResponse<operations['chat-send-message']['responses'][201]['content']['application/json']>
export type clearHistoryResponse = ApiResponse<operations['chat-clear-history']['responses'][200]['content']['application/json']>
export type deleteMessageResponse = ApiResponse<operations['chat-delete-message']['responses'][200]['content']['application/json']>
export type editMessageParams = operations['chat-edit-message']['requestBody']['content']['application/json']
export type editMessageResponse = ApiResponse<operations['chat-edit-message']['responses'][200]['content']['application/json']>
export type postRichObjectParams = operations['chat-share-object-to-chat']['requestBody']['content']['application/json']
export type postRichObjectResponse = ApiResponse<operations['chat-share-object-to-chat']['responses'][201]['content']['application/json']>
export type setReadMarkerParams = Required<operations['chat-set-read-marker']>['requestBody']['content']['application/json']
export type setReadMarkerResponse = ApiResponse<operations['chat-set-read-marker']['responses'][200]['content']['application/json']>
export type markUnreadResponse = ApiResponse<operations['chat-mark-unread']['responses'][200]['content']['application/json']>
export type summarizeChatParams = operations['chat-summarize-chat']['requestBody']['content']['application/json']
export type summarizeChatResponse = ApiResponse<operations['chat-summarize-chat']['responses'][201]['content']['application/json']>
export type SummarizeChatTask = operations['chat-summarize-chat']['responses'][201]['content']['application/json']['ocs']['data']
export type upcomingRemindersResponse = ApiResponse<operations['chat-get-upcoming-reminders']['responses'][200]['content']['application/json']>
export type UpcomingReminder = components['schemas']['ChatReminderUpcoming']
export type pinMessageParams = Required<operations['chat-pin-message']>['requestBody']['content']['application/json']
export type pinMessageResponse = ApiResponse<operations['chat-pin-message']['responses'][200]['content']['application/json']>
export type unpinMessageResponse = ApiResponse<operations['chat-unpin-message']['responses'][200]['content']['application/json']>
export type hidePinnedMessageResponse = ApiResponse<operations['chat-hide-pinned-message']['responses'][200]['content']['application/json']>
export type PinnedChatMessage = Omit<ChatMessage, 'metaData'> & Required<Pick<ChatMessage, 'metaData'>>

export type getScheduledMessagesResponse = ApiResponse<operations['chat-get-scheduled-messages']['responses'][200]['content']['application/json']>
export type scheduleMessageParams = operations['chat-schedule-message']['requestBody']['content']['application/json']
export type scheduleMessageResponse = ApiResponse<operations['chat-schedule-message']['responses'][201]['content']['application/json']>
export type editScheduledMessageParams = operations['chat-edit-scheduled-message']['requestBody']['content']['application/json']
export type editScheduledMessageResponse = ApiResponse<operations['chat-edit-scheduled-message']['responses'][202]['content']['application/json']>
export type deleteScheduledMessageResponse = ApiResponse<operations['chat-delete-schedule-message']['responses'][200]['content']['application/json']>

// Threads
export type Thread = components['schemas']['Thread']
export type ThreadAttendee = components['schemas']['ThreadAttendee']
export type ThreadInfo = components['schemas']['ThreadInfo']
export type getRecentThreadsParams = operations['thread-get-recent-active-threads']['parameters']['query']
export type getRecentThreadsResponse = ApiResponse<operations['thread-get-recent-active-threads']['responses'][200]['content']['application/json']>
export type getSubscribedThreadsParams = operations['thread-get-subscribed-threads']['parameters']['query']
export type getSubscribedThreadsResponse = ApiResponse<operations['thread-get-subscribed-threads']['responses'][200]['content']['application/json']>
export type getThreadResponse = ApiResponse<operations['thread-get-thread']['responses'][200]['content']['application/json']>
export type setThreadNotificationLevelParams = operations['thread-set-notification-level']['requestBody']['content']['application/json']
export type setThreadNotificationLevelResponse = ApiResponse<operations['thread-set-notification-level']['responses'][200]['content']['application/json']>
export type renameThreadParams = operations['thread-rename-thread']['requestBody']['content']['application/json']
export type renameThreadResponse = ApiResponse<operations['thread-rename-thread']['responses'][200]['content']['application/json']>

// Avatars
export type setFileAvatarResponse = ApiResponse<operations['avatar-upload-avatar']['responses'][200]['content']['application/json']>
export type setEmojiAvatarParams = operations['avatar-emoji-avatar']['requestBody']['content']['application/json']
export type setEmojiAvatarResponse = ApiResponse<operations['avatar-emoji-avatar']['responses'][200]['content']['application/json']>
export type deleteAvatarResponse = ApiResponse<operations['avatar-delete-avatar']['responses'][200]['content']['application/json']>

// Bans
export type Ban = components['schemas']['Ban']

export type getBansResponse = ApiResponse<operations['ban-list-bans']['responses'][200]['content']['application/json']>
export type banActorParams = operations['ban-ban-actor']['requestBody']['content']['application/json']
export type banActorResponse = ApiResponse<operations['ban-ban-actor']['responses'][200]['content']['application/json']>
export type unbanActorResponse = ApiResponse<operations['ban-unban-actor']['responses'][200]['content']['application/json']>

// Talk Dashboard
export type DashboardEventRoom = components['schemas']['DashboardEvent']
export type getDashboardEventRoomsResponse = ApiResponse<operations['calendar_integration-get-dashboard-events']['responses'][200]['content']['application/json']>

// Bots
export type Bot = components['schemas']['Bot']
export type BotWithDetails = componentsAdmin['schemas']['BotWithDetails']

export type getBotsResponse = ApiResponse<operations['bot-list-bots']['responses'][200]['content']['application/json']>
export type getBotsAdminResponse = ApiResponse<operationsAdmin['bot-admin-list-bots']['responses'][200]['content']['application/json']>
export type enableBotResponse = ApiResponse<operations['bot-enable-bot']['responses'][201]['content']['application/json']>
export type disableBotResponse = ApiResponse<operations['bot-disable-bot']['responses'][200]['content']['application/json']>

// Certificate
export type certificateExpirationParams = operationsAdmin['certificate-get-certificate-expiration']['parameters']['query']
export type certificateExpirationResponse = ApiResponse<operationsAdmin['certificate-get-certificate-expiration']['responses'][200]['content']['application/json']>

// Matrix
export type MatrixHomeserver = componentsAdmin['schemas']['MatrixHomeserver']
export type MatrixLinkHomeserver = components['schemas']['MatrixLinkHomeserver']
export type addMatrixHomeserverParams = Required<operationsAdmin['matrix_admin-add-homeserver']>['requestBody']['content']['application/json']
export type updateMatrixHomeserverParams = Required<operationsAdmin['matrix_admin-update-homeserver']>['requestBody']['content']['application/json']
export type getMatrixHomeserversResponse = ApiResponse<operationsAdmin['matrix_admin-list-homeservers']['responses'][200]['content']['application/json']>
export type addMatrixHomeserverResponse = ApiResponse<operationsAdmin['matrix_admin-add-homeserver']['responses'][201]['content']['application/json']>
export type updateMatrixHomeserverResponse = ApiResponse<operationsAdmin['matrix_admin-update-homeserver']['responses'][200]['content']['application/json']>
export type testMatrixHomeserverResponse = ApiResponse<operationsAdmin['matrix_admin-test-homeserver']['responses'][200]['content']['application/json']>
export type removeMatrixHomeserverResponse = ApiResponse<operationsAdmin['matrix_admin-remove-homeserver']['responses'][200]['content']['application/json']>
export type MatrixAccount = components['schemas']['MatrixAccount']
export type linkMatrixAccountParams = Required<operations['matrix_account-link-account']>['requestBody']['content']['application/json']
export type getMatrixAccountResponse = ApiResponse<operations['matrix_account-get-account']['responses'][200]['content']['application/json']>
export type linkMatrixAccountResponse = ApiResponse<operations['matrix_account-link-account']['responses'][201]['content']['application/json']>
export type createMatrixRoomParams = Required<operations['matrix_room-create-room']>['requestBody']['content']['application/json']
export type createMatrixRoomResponse = ApiResponse<operations['matrix_room-create-room']['responses'][201]['content']['application/json']>
export type joinMatrixRoomParams = Required<operations['matrix_room-join-room']>['requestBody']['content']['application/json']
export type joinMatrixRoomResponse = ApiResponse<operations['matrix_room-join-room']['responses'][200]['content']['application/json']>
export type MatrixDirectoryRoom = components['schemas']['MatrixDirectoryRoom']
export type MatrixDirectoryUser = components['schemas']['MatrixDirectoryUser']
export type searchMatrixRoomsParams = operations['matrix_room-search-rooms']['parameters']['query']
export type searchMatrixRoomsResponse = ApiResponse<operations['matrix_room-search-rooms']['responses'][200]['content']['application/json']>
export type searchMatrixUsersParams = operations['matrix_room-search-users']['parameters']['query']
export type searchMatrixUsersResponse = ApiResponse<operations['matrix_room-search-users']['responses'][200]['content']['application/json']>
export type checkMatrixConnectionResponse = ApiResponse<operations['matrix_account-check-connection']['responses'][200]['content']['application/json']>
export type reloginMatrixAccountParams = Required<operations['matrix_account-relogin-account']>['requestBody']['content']['application/json']
export type reloginMatrixAccountResponse = ApiResponse<operations['matrix_account-relogin-account']['responses'][200]['content']['application/json']>
export type unlinkMatrixAccountResponse = ApiResponse<operations['matrix_account-unlink-account']['responses'][200]['content']['application/json']>
export type MatrixVerification = components['schemas']['MatrixVerification']
export type startMatrixVerificationResponse = ApiResponse<operations['matrix_account-start-verification']['responses'][201]['content']['application/json']>
export type getMatrixVerificationResponse = ApiResponse<operations['matrix_account-get-verification']['responses'][200]['content']['application/json']>
export type confirmMatrixVerificationResponse = ApiResponse<operations['matrix_account-confirm-verification']['responses'][200]['content']['application/json']>
export type cancelMatrixVerificationResponse = ApiResponse<operations['matrix_account-cancel-verification']['responses'][200]['content']['application/json']>
export type restoreMatrixBackupParams = Required<operations['matrix_account-restore-backup']>['requestBody']['content']['application/json']
export type restoreMatrixBackupResponse = ApiResponse<operations['matrix_account-restore-backup']['responses'][200]['content']['application/json']>

// Federations
export type FederationInvite = componentsFed['schemas']['FederationInvite']
type FederationInviteRichParameters = {
	user1: RichObject<'server'>
	roomName: RichObject
	remoteServer: RichObject
}
export type NotificationInvite = Notification<FederationInviteRichParameters>

export type getSharesResponse = ApiResponse<operationsFed['federation-get-shares']['responses'][200]['content']['application/json']>
export type acceptShareResponse = ApiResponse<operationsFed['federation-accept-share']['responses'][200]['content']['application/json']>
export type rejectShareResponse = ApiResponse<operationsFed['federation-reject-share']['responses'][200]['content']['application/json']>

// Reactions
export type getReactionsResponse = ApiResponse<operations['reaction-get-reactions']['responses'][200]['content']['application/json']>
export type addReactionParams = operations['reaction-react']['requestBody']['content']['application/json']
export type addReactionResponse = ApiResponse<operations['reaction-react']['responses'][200]['content']['application/json']>
export type deleteReactionParams = operations['reaction-delete']['parameters']['query']
export type deleteReactionResponse = ApiResponse<operations['reaction-delete']['responses'][200]['content']['application/json']>

// Breakout rooms
export type BreakoutRoom = components['schemas']['Room'] & {
	objectType: 'room'
}

export type configureBreakoutRoomsParams = operations['breakout_room-configure-breakout-rooms']['requestBody']['content']['application/json']
export type configureBreakoutRoomsResponse = ApiResponse<operations['breakout_room-configure-breakout-rooms']['responses'][200]['content']['application/json']>
export type deleteBreakoutRoomsResponse = ApiResponse<operations['breakout_room-remove-breakout-rooms']['responses'][200]['content']['application/json']>
export type reorganizeAttendeesParams = operations['breakout_room-apply-attendee-map']['requestBody']['content']['application/json']
export type reorganizeAttendeesResponse = ApiResponse<operations['breakout_room-apply-attendee-map']['responses'][200]['content']['application/json']>
export type getBreakoutRoomsResponse = ApiResponse<operations['room-get-breakout-rooms']['responses'][200]['content']['application/json']>
export type startBreakoutRoomsResponse = ApiResponse<operations['breakout_room-start-breakout-rooms']['responses'][200]['content']['application/json']>
export type stopBreakoutRoomsResponse = ApiResponse<operations['breakout_room-stop-breakout-rooms']['responses'][200]['content']['application/json']>
export type broadcastChatMessageParams = operations['breakout_room-broadcast-chat-message']['requestBody']['content']['application/json']
export type broadcastChatMessageResponse = ApiResponse<operations['breakout_room-broadcast-chat-message']['responses'][201]['content']['application/json']>
export type getBreakoutRoomsParticipantsResponse = ApiResponse<operations['room-get-breakout-room-participants']['responses'][200]['content']['application/json']>
export type requestAssistanceResponse = ApiResponse<operations['breakout_room-request-assistance']['responses'][200]['content']['application/json']>
export type resetRequestAssistanceResponse = ApiResponse<operations['breakout_room-reset-request-for-assistance']['responses'][200]['content']['application/json']>
export type switchToBreakoutRoomParams = operations['breakout_room-switch-breakout-room']['requestBody']['content']['application/json']
export type switchToBreakoutRoomResponse = ApiResponse<operations['breakout_room-switch-breakout-room']['responses'][200]['content']['application/json']>

// Polls
export type Poll = components['schemas']['Poll']
export type PollDraft = components['schemas']['PollDraft']

export type getPollResponse = ApiResponse<operations['poll-show-poll']['responses'][200]['content']['application/json']>
export type getPollDraftsResponse = ApiResponse<operations['poll-get-all-draft-polls']['responses'][200]['content']['application/json']>
export type createPollParams = operations['poll-create-poll']['requestBody']['content']['application/json']
export type createPollResponse = ApiResponse<operations['poll-create-poll']['responses'][201]['content']['application/json']>
export type updatePollDraftParams = operations['poll-update-draft-poll']['requestBody']['content']['application/json']
export type updatePollDraftResponse = ApiResponse<operations['poll-update-draft-poll']['responses'][200]['content']['application/json']>
export type createPollDraftResponse = ApiResponse<operations['poll-create-poll']['responses'][200]['content']['application/json']>
export type votePollParams = Required<operations['poll-vote-poll']>['requestBody']['content']['application/json']
export type votePollResponse = ApiResponse<operations['poll-vote-poll']['responses'][200]['content']['application/json']>
export type closePollResponse = ApiResponse<operations['poll-close-poll']['responses'][200]['content']['application/json']>
export type deletePollDraftResponse = ApiResponse<operations['poll-close-poll']['responses'][202]['content']['application/json']>

export type requiredPollParams = Omit<createPollParams, 'draft'>

// Shared items
export type getSharedItemsOverviewParams = operations['chat-get-objects-shared-in-room-overview']['parameters']['query']
export type getSharedItemsOverviewResponse = ApiResponse<operations['chat-get-objects-shared-in-room-overview']['responses'][200]['content']['application/json']>
export type SharedItemsOverview = operations['chat-get-objects-shared-in-room-overview']['responses'][200]['content']['application/json']['ocs']['data']
export type getSharedItemsParams = operations['chat-get-objects-shared-in-room']['parameters']['query']
export type getSharedItemsResponse = ApiResponse<operations['chat-get-objects-shared-in-room']['responses'][200]['content']['application/json']>
export type SharedItems = operations['chat-get-objects-shared-in-room']['responses'][200]['content']['application/json']['ocs']['data']

// Mentions
export type ChatMention = components['schemas']['ChatMentionSuggestion']
export type getMentionsParams = operations['chat-mentions']['parameters']['query']
export type getMentionsResponse = ApiResponse<operations['chat-mentions']['responses'][200]['content']['application/json']>

// File integrations and public shares
export type getRoomDataByFileIdResponse = ApiResponse<operations['files_integration-get-room-by-file-id']['responses'][200]['content']['application/json']>
export type getRoomDataByShareTokenResponse = ApiResponse<operations['files_integration-get-room-by-share-token']['responses'][200]['content']['application/json']>
export type createVideoVerificationRoomParams = Required<operations['public_share_auth-create-room']>['requestBody']['content']['application/json']
export type createVideoVerificationRoomResponse = ApiResponse<operations['public_share_auth-create-room']['responses'][201]['content']['application/json']>

// Task Processing API
export type {
	TaskProcessingResponse,
	TaskProcessingScheduleParams,
	TaskProcessingScheduleResponse,
	TaskProcessingTaskType,
	TaskProcessingTaskTypesResponse,
} from './core.ts'

// Teams (circles)
export type TeamProbe = {
	id: string
	name: string
	displayName: string
	sanitizedName: string
	source: number
	population: number
	config: number
	description: string
	url: string
	creation: number
	initiator: null
}
export type getTeamsProbeResponse = ApiResponseUnwrapped<TeamProbe[]>

// Groupware | DAV API
export type {
	DavCalendar,
	DavCalendarHome,
	DavPrincipal,
	OutOfOfficeResponse,
	OutOfOfficeResult,
	UpcomingEvent,
	UpcomingEventsResponse,
} from './core.ts'

export type DashboardEvent = components['schemas']['DashboardEvent']

export type scheduleMeetingParams = Required<operations['room-schedule-meeting']>['requestBody']['content']['application/json']
export type scheduleMeetingResponse = ApiResponse<operations['room-schedule-meeting']['responses'][200]['content']['application/json']>
export type getMutualEventsResponse = ApiResponse<operations['calendar_integration-get-mutual-events']['responses'][200]['content']['application/json']>

export type EventTimeRange = {
	start: number | null
	end: number | null
}

// User profile / preferences response
export type {
	UserPreferencesParams,
	UserPreferencesResponse,
	UserProfileData,
	UserProfileResponse,
} from './core.ts'

// App config (provisioning API)
export type {
	AppConfigSetValueParams,
	AppConfigSetValueResponse,
} from './core.ts'

// Presets
export type ConversationPreset = components['schemas']['ConversationPreset']
export type getPresetsResponse = ApiResponse<operations['preset-get-presets']['responses'][200]['content']['application/json']>

// Settings
export type setSipSettingsParams = Required<operationsAdmin['settings-setsip-settings']>['requestBody']['content']['application/json']
export type setSipSettingsResponse = ApiResponse<operationsAdmin['settings-setsip-settings']['responses'][200]['content']['application/json']>
export type setUserSettingsParams = Required<operations['settings-set-user-setting']>['requestBody']['content']['application/json']
export type setUserSettingsResponse = ApiResponse<operations['settings-set-user-setting']['responses'][200]['content']['application/json']>

// FIXME import from library
// Payload for NcSelect with `user-select`
export type IUserData = {
	id: string
	displayName: string
	user?: string
	subname?: string
	iconSvg?: string
	iconName?: string
	isGuest?: boolean
	isNoUser?: boolean
}

// SIP call message payload
// TODO unify this type
// hint: check TYPE_ENCRYPTION* in "encryption.js"
export type CallSIPSendCallMessagePayload = { type: 'control' | 'hangup' }
	| { type: 'dtmf', digit: string }
	| { type: 'mute', audio: number }

// Autocomplete API
export type {
	AutocompleteParams,
	AutocompleteResponse,
	AutocompleteResult,
} from './core.ts'

// Reference API
export type {
	ReferenceResolveParams,
	ReferenceResolveResponse,
} from './core.ts'

// Unified Search API
export type {
	SearchMessagePayload,
	UnifiedSearchResponse,
	UnifiedSearchResultEntry,
	UnifiedSearchResultEntryWithRouterLink,
} from './core.ts'

// Translation API
export type {
	TranslationGetLanguagesResponse,
	TranslationTranslateParams,
	TranslationTranslateResponse,
} from './core.ts'

// Files API
export type {
	createFileFromTemplateParams,
	createFileFromTemplateResponse,
	FileTemplate,
	getFileTemplatesListResponse,
	TemplateFile,
} from './core.ts'

// Files sharing API
export type {
	createFileShareParams,
	createFileShareResponse,
} from './core.ts'

// Files upload helper types
// FIXME might change or be reworked with fileUploadStore migration
export type UploadFile = {
	file: globalThis.File
	sharePath?: string
	status?: string
	uploadProgress?: number
	talkMetaData?: string
	temporaryMessage: ChatMessage
	totalSize?: number
}

export type UploadEntry = [index: string, file: UploadFile]

// Live transcription
export type LiveTranscriptionLanguage = components['schemas']['LiveTranscriptionLanguage']
export type LiveTranscriptionHistory = components['schemas']['LiveTranscriptionHistory']
export type LiveTranscriptionHistoryEntry = components['schemas']['LiveTranscriptionHistoryEntry']
export type LiveTranscriptionPartial = Omit<TranscriptSignalingMessage, 'type' | 'from' | 'final' | 'seq'>

export type liveTranscriptionDisableResponse = ApiResponse<operations['live_transcription-disable']['responses'][200]['content']['application/json']>
export type liveTranscriptionEnableResponse = ApiResponse<operations['live_transcription-enable']['responses'][200]['content']['application/json']>
export type liveTranscriptionGetAvailableLanguagesResponse = ApiResponse<operations['live_transcription-get-available-languages']['responses'][200]['content']['application/json']>
export type liveTranscriptionGetHistoryResponse = ApiResponse<operations['live_transcription-get-history']['responses'][200]['content']['application/json']>
export type liveTranscriptionGetAvailableTranslationLanguagesResponse = ApiResponse<operations['live_transcription-get-available-translation-languages']['responses'][200]['content']['application/json']>
export type liveTranscriptionSetLanguageResponse = ApiResponse<operations['live_transcription-set-language']['responses'][200]['content']['application/json']>
export type liveTranscriptionSetTargetLanguageResponse = ApiResponse<operations['live_transcription-set-target-language']['responses'][200]['content']['application/json']>

// Attachment post folder

export type PostAttachmentFolderParams = Required<operations['chat-post-attachment-to-room']>['requestBody']['content']['application/json']
export type PostAttachmentFolderResponse = ApiResponse<operations['chat-post-attachment-to-room']['responses'][200]['content']['application/json']>

export type ProbeAttachmentFolderParams = Required<operations['chat-probe-attachment-folder']>['requestBody']['content']['application/json']
export type ProbeAttachmentFolderResponse = ApiResponse<operations['chat-probe-attachment-folder']['responses'][200]['content']['application/json']>

// Conversation tags
export type ConversationTag = components['schemas']['ConversationTag']

export type fetchTagsResponse = ApiResponse<operations['conversation_tag-get-tags']['responses'][200]['content']['application/json']>
export type createTagParams = Required<operations['conversation_tag-create-tag']>['requestBody']['content']['application/json']
export type createTagResponse = ApiResponse<operations['conversation_tag-create-tag']['responses'][201]['content']['application/json']>
export type updateTagParams = Required<operations['conversation_tag-update-tag']>['requestBody']['content']['application/json']
export type updateTagResponse = ApiResponse<operations['conversation_tag-update-tag']['responses'][200]['content']['application/json']>
export type deleteTagResponse = ApiResponse<operations['conversation_tag-delete-tag']['responses'][200]['content']['application/json']>
export type reorderTagsParams = Required<operations['conversation_tag-reorder-tags']>['requestBody']['content']['application/json']
export type reorderTagsResponse = ApiResponse<operations['conversation_tag-reorder-tags']['responses'][200]['content']['application/json']>
export type updateTagCollapsedParams = Required<operations['conversation_tag-update-tag-collapsed']>['requestBody']['content']['application/json']
export type updateTagCollapsedResponse = ApiResponse<operations['conversation_tag-update-tag-collapsed']['responses'][200]['content']['application/json']>
export type assignConversationToTagsParams = Required<operations['room-assign-tags']>['requestBody']['content']['application/json']
export type assignConversationToTagsResponse = ApiResponse<operations['room-assign-tags']['responses'][200]['content']['application/json']>
