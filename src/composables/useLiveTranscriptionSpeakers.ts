/*!
 * SPDX-FileCopyrightText: 2026 Nextcloud GmbH and Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

import type { MaybeRefOrGetter } from 'vue'
import type {
	LiveTranscriptionCallSpeaker,
	LiveTranscriptionSpeaker,
	LiveTranscriptionSpeakerLookups,
	LiveTranscriptionSpeakerSource,
} from '../utils/liveTranscriptionHistory.ts'

import { computed, reactive, toValue, watch } from 'vue'
import { useStore } from 'vuex'
import { useActorStore } from '../stores/actor.ts'
import { useSessionStore } from '../stores/session.ts'
import { resolveSpeaker } from '../utils/liveTranscriptionHistory.ts'

/** The part of a call participant model that tells who the participant is */
export type LiveTranscriptionCallParticipantModel = {
	attributes: {
		peerId: string
		actorType?: string | null
		actorId?: string | null
		name?: string | null
	}
}

/**
 * Find out who said the texts of the history of the live transcription.
 *
 * Talk knows the participants of the conversation, but not always all of
 * them (a guest only knows itself). The call knows everybody who is in it,
 * which is what the live transcription itself relies on, but forgets them
 * when they leave. The history is still shown then, so what the call knew
 * is kept for as long as the history is in use.
 *
 * @param token token of the conversation the call takes place in
 * @param callParticipantModels the other participants currently in the call
 * @param ownSignalingSessionId signaling session of the current user in the call
 */
export function useLiveTranscriptionSpeakers(
	token: MaybeRefOrGetter<string>,
	callParticipantModels: MaybeRefOrGetter<LiveTranscriptionCallParticipantModel[]>,
	ownSignalingSessionId: MaybeRefOrGetter<string | null>,
) {
	const vuexStore = useStore()
	const actorStore = useActorStore()
	const sessionStore = useSessionStore()

	const callParticipantsBySession = reactive(new Map<string, LiveTranscriptionCallSpeaker>())
	const callParticipantsByActor = reactive(new Map<string, LiveTranscriptionCallSpeaker>())

	watch(() => toValue(callParticipantModels).map(({ attributes }) => ({
		signalingSessionId: attributes.peerId,
		actorType: attributes.actorType,
		actorId: attributes.actorId,
		name: attributes.name,
	})), (participants) => {
		for (const { signalingSessionId, actorType, actorId, name } of participants) {
			const known = callParticipantsBySession.get(signalingSessionId)
			const callParticipant = {
				actorType: actorType ?? known?.actorType ?? null,
				actorId: actorId ?? known?.actorId ?? null,
				displayName: name || known?.displayName || '',
			}

			callParticipantsBySession.set(signalingSessionId, callParticipant)
			if (callParticipant.actorType !== null && callParticipant.actorId !== null) {
				callParticipantsByActor.set(callParticipant.actorType + '/' + callParticipant.actorId, callParticipant)
			}
		}
	}, { immediate: true })

	const lookups = computed<LiveTranscriptionSpeakerLookups>(() => ({
		findParticipantByActor: (actorType, actorId) => {
			return vuexStore.getters.findParticipant(toValue(token), { actorType, actorId })
		},
		findParticipantBySession: (signalingSessionId) => {
			const attendeeId = sessionStore.getSession(signalingSessionId)?.attendeeId
			return attendeeId
				? vuexStore.getters.findParticipant(toValue(token), { attendeeId })
				: null
		},
		findCallParticipantBySession: (signalingSessionId) => callParticipantsBySession.get(signalingSessionId) ?? null,
		findCallParticipantByActor: (actorType, actorId) => callParticipantsByActor.get(actorType + '/' + actorId) ?? null,
		ownActorType: actorStore.actorType,
		ownActorId: actorStore.actorId,
		ownSignalingSessionId: toValue(ownSignalingSessionId),
	}))

	/**
	 * @param source entry of the history or text that may still change
	 */
	function getSpeaker(source: LiveTranscriptionSpeakerSource): LiveTranscriptionSpeaker {
		return resolveSpeaker(source, lookups.value)
	}

	/**
	 * Get a value that is the same for all texts of a speaker, also across
	 * the sessions the speaker had, as far as these can be told apart
	 *
	 * @param source entry of the history or text that may still change
	 */
	function getSpeakerKey(source: LiveTranscriptionSpeakerSource): string {
		const speaker = getSpeaker(source)
		return speaker.actorType !== null && speaker.actorId !== null
			? `actor:${speaker.actorType}/${speaker.actorId}`
			: `session:${source.speakerSessionId}`
	}

	return {
		getSpeaker,
		getSpeakerKey,
	}
}
