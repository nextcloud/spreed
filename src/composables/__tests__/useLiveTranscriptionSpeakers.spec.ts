/*!
 * SPDX-FileCopyrightText: 2026 Nextcloud GmbH and Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

import type { Ref } from 'vue'
import type { LiveTranscriptionSpeaker, LiveTranscriptionSpeakerSource } from '../../utils/liveTranscriptionHistory.ts'
import type { LiveTranscriptionCallParticipantModel } from '../useLiveTranscriptionSpeakers.ts'

import { createPinia, setActivePinia } from 'pinia'
import { beforeEach, describe, expect, it, vi } from 'vitest'
import { nextTick, ref } from 'vue'
import { useStore } from 'vuex'
import { useActorStore } from '../../stores/actor.ts'
import { useSessionStore } from '../../stores/session.ts'
import { useLiveTranscriptionSpeakers } from '../useLiveTranscriptionSpeakers.ts'

vi.mock('vuex', async (importOriginal) => ({
	...(await importOriginal()),
	useStore: vi.fn(),
}))

const TOKEN = 'XXTOKENXX'

const ATTENDEES = [
	{ attendeeId: 1, actorType: 'users', actorId: 'alice', displayName: 'Alice' },
	{ attendeeId: 2, actorType: 'users', actorId: 'bob', displayName: 'Bob' },
	{ attendeeId: 3, actorType: 'guests', actorId: 'abc', displayName: '' },
]

describe('useLiveTranscriptionSpeakers', () => {
	let speakers: ReturnType<typeof useLiveTranscriptionSpeakers>
	let callParticipantModels: Ref<LiveTranscriptionCallParticipantModel[]>

	beforeEach(() => {
		setActivePinia(createPinia())

		vi.mocked(useStore).mockReturnValue({
			getters: {
				findParticipant: (token: string, identifier: { attendeeId?: number, actorType?: string, actorId?: string }) => {
					if (token !== TOKEN) {
						return null
					}
					return ATTENDEES.find((attendee) => identifier.attendeeId
						? attendee.attendeeId === identifier.attendeeId
						: attendee.actorType === identifier.actorType && attendee.actorId === identifier.actorId) ?? null
				},
			},
		} as ReturnType<typeof useStore>)

		const actorStore = useActorStore()
		actorStore.actorType = 'users'
		actorStore.actorId = 'bob'

		const sessionStore = useSessionStore()
		sessionStore.addSession({ attendeeId: 1, token: TOKEN, signalingSessionId: 'alice-session', sessionId: 'alice-nextcloud-session', inCall: 7 })
		sessionStore.addSession({ attendeeId: 3, token: TOKEN, signalingSessionId: 'guest-session', sessionId: 'guest-nextcloud-session', inCall: 7 })
		sessionStore.addSession({ attendeeId: undefined, token: TOKEN, signalingSessionId: 'service-session', sessionId: 'service-nextcloud-session', inCall: 7 })

		callParticipantModels = ref([
			{ attributes: { peerId: 'alice-session', actorType: 'users', actorId: 'alice', name: 'Alice In Call' } },
			{ attributes: { peerId: 'dave-session', actorType: 'users', actorId: 'dave', name: 'Dave' } },
			{ attributes: { peerId: 'erin-session', actorType: 'guests', actorId: 'erin' } },
		])
		speakers = useLiveTranscriptionSpeakers(() => TOKEN, callParticipantModels, () => 'own-session')
	})

	const TEST_CASES: [string, LiveTranscriptionSpeakerSource, LiveTranscriptionSpeaker, string][] = [
		[
			'actor of the conversation',
			{ speakerSessionId: 'ended-session', actorType: 'users', actorId: 'alice' },
			{ actorType: 'users', actorId: 'alice', displayName: 'Alice', isOwn: false },
			'actor:users/alice',
		],
		[
			'own actor',
			{ speakerSessionId: 'ended-session', actorType: 'users', actorId: 'bob' },
			{ actorType: 'users', actorId: 'bob', displayName: 'Bob', isOwn: true },
			'actor:users/bob',
		],
		[
			'actor not in the conversation',
			{ speakerSessionId: 'ended-session', actorType: 'users', actorId: 'carol', actorDisplayName: 'Carol' },
			{ actorType: 'users', actorId: 'carol', displayName: 'Carol', isOwn: false },
			'actor:users/carol',
		],
		[
			'session of an attendee, no actor given',
			{ speakerSessionId: 'alice-session' },
			{ actorType: 'users', actorId: 'alice', displayName: 'Alice', isOwn: false },
			'actor:users/alice',
		],
		[
			'session of a guest without name, no actor given',
			{ speakerSessionId: 'guest-session' },
			{ actorType: 'guests', actorId: 'abc', displayName: '', isOwn: false },
			'actor:guests/abc',
		],
		[
			'session of a participant only the call knows, no actor given',
			{ speakerSessionId: 'dave-session' },
			{ actorType: 'users', actorId: 'dave', displayName: 'Dave', isOwn: false },
			'actor:users/dave',
		],
		[
			'earlier session of a participant only the call knows',
			{ speakerSessionId: 'ended-session', actorType: 'users', actorId: 'dave' },
			{ actorType: 'users', actorId: 'dave', displayName: 'Dave', isOwn: false },
			'actor:users/dave',
		],
		[
			'own session, no actor given',
			{ speakerSessionId: 'own-session' },
			{ actorType: null, actorId: null, displayName: '', isOwn: true },
			'session:own-session',
		],
		[
			'session without attendee, no actor given',
			{ speakerSessionId: 'service-session' },
			{ actorType: null, actorId: null, displayName: '', isOwn: false },
			'session:service-session',
		],
		[
			'unknown session, no actor given',
			{ speakerSessionId: 'ended-session' },
			{ actorType: null, actorId: null, displayName: '', isOwn: false },
			'session:ended-session',
		],
	]

	it.each(TEST_CASES)('%s', (_, source, speaker, key) => {
		expect(speakers.getSpeaker(source)).toEqual(speaker)
		expect(speakers.getSpeakerKey(source)).toBe(key)
	})

	it('keeps what the call knew about a participant who left', async () => {
		callParticipantModels.value = []
		await nextTick()

		expect(speakers.getSpeaker({ speakerSessionId: 'dave-session' })).toEqual({ actorType: 'users', actorId: 'dave', displayName: 'Dave', isOwn: false })
	})

	it('follows a participant of the call who gets a name', async () => {
		expect(speakers.getSpeaker({ speakerSessionId: 'erin-session' }).displayName).toBe('')

		callParticipantModels.value[2].attributes.name = 'Erin'
		await nextTick()

		expect(speakers.getSpeaker({ speakerSessionId: 'erin-session' })).toEqual({ actorType: 'guests', actorId: 'erin', displayName: 'Erin', isOwn: false })
	})
})
