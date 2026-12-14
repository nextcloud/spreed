/*!
 * SPDX-FileCopyrightText: 2026 Nextcloud GmbH and Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

import type {
	LiveTranscriptionHistory,
	LiveTranscriptionHistoryEntry,
	LiveTranscriptionLanguage,
	LiveTranscriptionPartial,
	Participant,
	SignalingMessage,
	TranscriptSignalingMessage,
} from '../types/index.ts'

export type LiveTranscriptionHistoryState = {
	/** Final texts and joins, ascending by "seq" */
	entries: LiveTranscriptionHistoryEntry[]
	/** "seq" of the last applied entry, 0 if there is none */
	head: number
	/** Text that may still change, by session id of the speaker */
	partials: Record<string, LiveTranscriptionPartial>
}

export type LiveTranscriptionSpeakerSource = Pick<LiveTranscriptionHistoryEntry, 'speakerSessionId' | 'actorType' | 'actorId' | 'actorDisplayName'>

type KnownSpeaker = Pick<Participant, 'actorType' | 'actorId' | 'displayName'>

/** What the call knows about a participant, which may be less than Talk knows */
export type LiveTranscriptionCallSpeaker = {
	actorType: string | null
	actorId: string | null
	/** Empty if the call has no name for the participant */
	displayName: string
}

export type LiveTranscriptionSpeakerLookups = {
	/** Participant of the conversation with the given actor, if Talk knows one */
	findParticipantByActor: (actorType: string, actorId: string) => KnownSpeaker | null
	/** Participant of the conversation the given signaling session belongs to, if Talk knows one */
	findParticipantBySession: (signalingSessionId: string) => KnownSpeaker | null
	/** Participant of the call with the given signaling session, also after they left */
	findCallParticipantBySession: (signalingSessionId: string) => LiveTranscriptionCallSpeaker | null
	/** Participant of the call with the given actor, also after they left */
	findCallParticipantByActor: (actorType: string, actorId: string) => LiveTranscriptionCallSpeaker | null
	ownActorType: string | null
	ownActorId: string | null
	ownSignalingSessionId: string | null
}

export type LiveTranscriptionSpeaker = {
	actorType: string | null
	actorId: string | null
	/** Empty if no name is known, the view applies the fallback for the actor type */
	displayName: string
	isOwn: boolean
}

export type LiveTranscriptionHistoryChunk = {
	/** Text of the chunk, with the separator to the previous chunk in front */
	text: string
	/** BCP 47 language tag of the text */
	lang: string
}

export type LiveTranscriptionHistoryRow = {
	type: 'join'
	id: string
	/** Time the participant joined, in milliseconds */
	t: number
	speaker: LiveTranscriptionSpeakerSource
} | {
	type: 'block'
	id: string
	/** Time of the first text in milliseconds, null for a text that may still change */
	t: number | null
	speaker: LiveTranscriptionSpeakerSource
	/** False for a text that may still change, which is always a block of its own */
	isFinal: boolean
	isRightToLeft: boolean
	chunks: LiveTranscriptionHistoryChunk[]
}

export type LiveTranscriptionHistoryGrouping = {
	/** Identifies a speaker across sessions */
	getSpeakerKey: (source: LiveTranscriptionSpeakerSource) => string
	/** Languages of the live transcription by their id, as far as known */
	languages: Record<string, LiveTranscriptionLanguage>
}

/**
 * Whether a signaling message is a text of the live transcription service
 *
 * @param message message as it comes from the signaling server
 */
export function isTranscriptSignalingMessage(message: SignalingMessage): message is TranscriptSignalingMessage {
	return message.type === 'transcript'
		&& typeof message.speakerSessionId === 'string'
		&& typeof message.message === 'string'
		&& typeof message.langId === 'string'
}

/**
 * Apply a text received through signaling to the history
 *
 * @param state history to change in place
 * @param message text of the live transcription service
 * @return whether the history has to be read from the server, because the
 * message does not directly follow the last known entry
 */
export function applyTranscriptMessage(state: LiveTranscriptionHistoryState, message: TranscriptSignalingMessage): boolean {
	const { type, from, final, seq, ...text } = message

	if (final === false) {
		state.partials[text.speakerSessionId] = text
		return false
	}

	// Not part of the history, for example a translated text
	if (typeof seq !== 'number') {
		return false
	}

	// Either entries were missed, or the entry is a repetition or the first
	// one after the service restarted its history
	if (seq !== state.head + 1) {
		return true
	}

	// The message has no timestamp, so the time of arrival stands in for it
	state.entries.push({ ...text, seq, type: 'final', t: Date.now() })
	state.head = seq
	delete state.partials[text.speakerSessionId]
	return false
}

/**
 * Apply an answer of the history endpoint to the history
 *
 * @param state history to change in place
 * @param answer entries after the requested one and the latest position
 * @param since position the answer was requested for
 * @return whether the history has to be read again from the start, because
 * the service restarted its history and the local one was dropped
 */
export function applyHistoryAnswer(state: LiveTranscriptionHistoryState, answer: LiveTranscriptionHistory, since: number): boolean {
	if (answer.head < since) {
		state.entries = []
		state.head = 0
		state.partials = {}
		return true
	}

	for (const entry of answer.entries) {
		// Already received through signaling while the request was running
		if (entry.seq <= state.head) {
			continue
		}

		state.entries.push(entry)
		state.head = entry.seq
		if (entry.type === 'final') {
			delete state.partials[entry.speakerSessionId]
		}
	}

	// The service may have dropped its latest entries already
	state.head = Math.max(state.head, answer.head)
	return false
}

/**
 * Find out who said a text and how to name them
 *
 * The actor given by the service identifies the speaker across sessions and
 * wins over the session id. Without it the speaker is who Talk, or else the
 * call, knows the session to belong to.
 *
 * The name Talk has for the actor wins over the one the call has, as it is
 * the one shown everywhere else, and both win over the one given by the
 * service. The call also knows participants Talk does not know, like the
 * other participants when the current user is a guest.
 *
 * @param source entry of the history or text that may still change
 * @param lookups data Talk and the call have about the participants and the current user
 */
export function resolveSpeaker(source: LiveTranscriptionSpeakerSource, lookups: LiveTranscriptionSpeakerLookups): LiveTranscriptionSpeaker {
	const { speakerSessionId, actorDisplayName } = source
	const callParticipant = lookups.findCallParticipantBySession(speakerSessionId)

	let actorType: string
	let actorId: string
	let participantName = ''
	if (source.actorType !== undefined && source.actorId !== undefined) {
		actorType = source.actorType
		actorId = source.actorId
	} else {
		const participant = lookups.findParticipantBySession(speakerSessionId)
		if (participant) {
			actorType = participant.actorType
			actorId = participant.actorId
			participantName = participant.displayName
		} else if (callParticipant && callParticipant.actorType !== null && callParticipant.actorId !== null) {
			actorType = callParticipant.actorType
			actorId = callParticipant.actorId
		} else {
			return {
				actorType: null,
				actorId: null,
				displayName: callParticipant?.displayName || actorDisplayName || '',
				isOwn: speakerSessionId === lookups.ownSignalingSessionId,
			}
		}
	}

	// The session may have been given together with the actor of somebody else
	const isSameActor = callParticipant?.actorType === actorType && callParticipant.actorId === actorId

	return {
		actorType,
		actorId,
		displayName: lookups.findParticipantByActor(actorType, actorId)?.displayName
			|| participantName
			|| (isSameActor ? callParticipant.displayName : '')
			|| lookups.findCallParticipantByActor(actorType, actorId)?.displayName
			|| actorDisplayName
			|| '',
		isOwn: actorType === lookups.ownActorType && actorId === lookups.ownActorId,
	}
}

/**
 * Group the history into the rows to show, the way the live transcription
 * itself is shown: consecutive final texts of a speaker form one block.
 *
 * Texts that may still change come after all final texts, each as a block of
 * its own. They only join the block of their speaker once they are final, so
 * a block of final texts never changes except by growing.
 *
 * Time is deliberately not taken into account. A text received through
 * signaling has the time of its arrival and the same text read from the
 * server the time of the service, so the same texts would be grouped
 * differently depending on how they reached the client.
 *
 * @param entries final texts and joins, ascending by "seq"
 * @param partials texts that may still change, by session id of the speaker
 * @param grouping how to recognize a speaker and the known languages
 */
export function groupLiveTranscriptionHistory(
	entries: LiveTranscriptionHistoryEntry[],
	partials: Record<string, LiveTranscriptionPartial>,
	grouping: LiveTranscriptionHistoryGrouping,
): LiveTranscriptionHistoryRow[] {
	const rows: LiveTranscriptionHistoryRow[] = []
	// Language of the last chunk of the last row, if that row is a block
	let lastLangId = ''

	for (const entry of entries) {
		if (entry.type === 'join') {
			rows.push({ type: 'join', id: 'join-' + entry.seq, t: entry.t, speaker: entry })
			continue
		}

		const message = entry.message ?? ''
		const langId = entry.langId ?? ''
		const isRightToLeft = grouping.languages[langId]?.metadata.rtl ?? false
		const lang = langId.replace('_', '-')

		const lastRow = rows.at(-1)
		if (lastRow?.type === 'block'
			&& lastRow.isRightToLeft === isRightToLeft
			&& grouping.getSpeakerKey(lastRow.speaker) === grouping.getSpeakerKey(entry)) {
			const separator = lastLangId === langId
				? grouping.languages[langId]?.metadata.separator ?? ' '
				: ' '
			lastRow.chunks.push({ text: separator + message, lang })
		} else {
			rows.push({ type: 'block', id: 'final-' + entry.seq, t: entry.t, speaker: entry, isFinal: true, isRightToLeft, chunks: [{ text: message, lang }] })
		}
		lastLangId = langId
	}

	for (const partial of Object.values(partials)) {
		rows.push({
			type: 'block',
			id: 'partial-' + partial.speakerSessionId,
			t: null,
			speaker: partial,
			isFinal: false,
			isRightToLeft: grouping.languages[partial.langId]?.metadata.rtl ?? false,
			chunks: [{ text: partial.message, lang: partial.langId.replace('_', '-') }],
		})
	}

	return rows
}
