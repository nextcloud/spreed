/*!
 * SPDX-FileCopyrightText: 2026 Nextcloud GmbH and Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

import type {
	LiveTranscriptionHistoryEntry,
	LiveTranscriptionPartial,
	SignalingMessage,
	TranscriptSignalingMessage,
} from '../../types/index.ts'
import type {
	LiveTranscriptionHistoryGrouping,
	LiveTranscriptionHistoryState,
	LiveTranscriptionSpeaker,
	LiveTranscriptionSpeakerLookups,
} from '../liveTranscriptionHistory.ts'

import { afterEach, beforeEach, describe, expect, it, vi } from 'vitest'
import {
	applyHistoryAnswer,
	applyTranscriptMessage,
	groupLiveTranscriptionHistory,
	isTranscriptSignalingMessage,
	resolveSpeaker,
} from '../liveTranscriptionHistory.ts'

const NOW = 1794568794031

/**
 * @param overrides fields that differ from a final text of Alice without position
 */
function transcript(overrides: Partial<TranscriptSignalingMessage> = {}): TranscriptSignalingMessage {
	return {
		type: 'transcript',
		from: 'service-session',
		speakerSessionId: 'alice-session',
		message: 'Hello',
		langId: 'en',
		...overrides,
	}
}

/**
 * @param seq position of the entry
 * @param overrides fields that differ from a final text of Alice
 */
function finalEntry(seq: number, overrides: Partial<LiveTranscriptionHistoryEntry> = {}): LiveTranscriptionHistoryEntry {
	return {
		seq,
		type: 'final',
		speakerSessionId: 'alice-session',
		t: 1000 + seq,
		message: 'Text ' + seq,
		langId: 'en',
		...overrides,
	}
}

/**
 * @param seq position of the entry
 * @param speakerSessionId session that joined
 */
function joinEntry(seq: number, speakerSessionId: string): LiveTranscriptionHistoryEntry {
	return { seq, type: 'join', speakerSessionId, t: 1000 + seq }
}

/**
 * @param overrides fields that differ from an empty history
 */
function historyState(overrides: Partial<LiveTranscriptionHistoryState> = {}): LiveTranscriptionHistoryState {
	return { entries: [], head: 0, partials: {}, ...overrides }
}

describe('liveTranscriptionHistory', () => {
	beforeEach(() => {
		vi.useFakeTimers()
		vi.setSystemTime(NOW)
	})

	afterEach(() => {
		vi.useRealTimers()
	})

	describe('isTranscriptSignalingMessage', () => {
		const TEST_CASES: [string, SignalingMessage, boolean][] = [
			['a transcript', transcript(), true],
			['a transcript that may still change', transcript({ final: false }), true],
			['another message type', { type: 'reaction', from: 'alice-session', payload: { reaction: '👍' } }, false],
			['a transcript without speaker', { type: 'transcript', message: 'Hello', langId: 'en' }, false],
			['a transcript without text', { type: 'transcript', speakerSessionId: 'alice-session', langId: 'en' }, false],
			['a transcript without language', { type: 'transcript', speakerSessionId: 'alice-session', message: 'Hello' }, false],
			['a transcript with a speaker that is no string', { type: 'transcript', speakerSessionId: 42, message: 'Hello', langId: 'en' }, false],
			['a transcript with a text that is no string', { type: 'transcript', speakerSessionId: 'alice-session', message: { text: 'Hello' }, langId: 'en' }, false],
		]

		it.each(TEST_CASES)('%s => %s', (_, message, isTranscript) => {
			expect(isTranscriptSignalingMessage(message)).toBe(isTranscript)
		})
	})

	describe('applyTranscriptMessage', () => {
		it('keeps a text that may still change as the partial of the speaker', () => {
			const state = historyState()

			const needsRead = applyTranscriptMessage(state, transcript({ final: false, message: 'Hel', actorType: 'users', actorId: 'alice' }))

			expect(needsRead).toBe(false)
			expect(state.partials).toEqual({
				'alice-session': { speakerSessionId: 'alice-session', message: 'Hel', langId: 'en', actorType: 'users', actorId: 'alice' },
			})
			expect(state.entries).toEqual([])
			expect(state.head).toBe(0)
		})

		it('replaces the partial of the same speaker only', () => {
			const state = historyState()

			applyTranscriptMessage(state, transcript({ final: false, message: 'Hel' }))
			applyTranscriptMessage(state, transcript({ final: false, message: 'Hi', speakerSessionId: 'bob-session' }))
			applyTranscriptMessage(state, transcript({ final: false, message: 'Hello every' }))

			expect(state.partials['alice-session'].message).toBe('Hello every')
			expect(state.partials['bob-session'].message).toBe('Hi')
		})

		it('appends a final text with the next position', () => {
			const state = historyState({ entries: [finalEntry(1)], head: 1 })

			const needsRead = applyTranscriptMessage(state, transcript({ final: true, seq: 2, actorType: 'users', actorId: 'alice', actorDisplayName: 'Alice' }))

			expect(needsRead).toBe(false)
			expect(state.head).toBe(2)
			expect(state.entries).toEqual([
				finalEntry(1),
				{ seq: 2, type: 'final', speakerSessionId: 'alice-session', t: NOW, message: 'Hello', langId: 'en', actorType: 'users', actorId: 'alice', actorDisplayName: 'Alice' },
			])
		})

		it('removes the partial of the speaker of an appended final text only', () => {
			const state = historyState()
			applyTranscriptMessage(state, transcript({ final: false, message: 'Hel' }))
			applyTranscriptMessage(state, transcript({ final: false, message: 'Hi', speakerSessionId: 'bob-session' }))

			applyTranscriptMessage(state, transcript({ final: true, seq: 1 }))

			expect(Object.keys(state.partials)).toEqual(['bob-session'])
		})

		it('treats a missing "final" as final', () => {
			const state = historyState()

			applyTranscriptMessage(state, transcript({ seq: 1 }))

			expect(state.entries).toHaveLength(1)
			expect(state.partials).toEqual({})
		})

		it('asks for a read when positions were skipped', () => {
			const state = historyState({ entries: [finalEntry(1)], head: 1 })

			const needsRead = applyTranscriptMessage(state, transcript({ seq: 3 }))

			expect(needsRead).toBe(true)
			expect(state.entries).toEqual([finalEntry(1)])
			expect(state.head).toBe(1)
		})

		it.each([2, 1])('asks for a read when the position %i is not above the known one', (seq) => {
			const state = historyState({ entries: [finalEntry(1), finalEntry(2)], head: 2 })

			const needsRead = applyTranscriptMessage(state, transcript({ seq }))

			expect(needsRead).toBe(true)
			expect(state.entries).toEqual([finalEntry(1), finalEntry(2)])
			expect(state.head).toBe(2)
		})

		it('ignores a final text without position', () => {
			const state = historyState({ entries: [finalEntry(1)], head: 1 })
			applyTranscriptMessage(state, transcript({ final: false, message: 'Hel' }))

			const needsRead = applyTranscriptMessage(state, transcript({ final: true, message: 'Hallo', langId: 'de' }))

			expect(needsRead).toBe(false)
			expect(state.entries).toEqual([finalEntry(1)])
			expect(state.head).toBe(1)
			expect(state.partials['alice-session'].message).toBe('Hel')
		})
	})

	describe('applyHistoryAnswer', () => {
		it('appends the entries above the known position in order', () => {
			const state = historyState({ entries: [finalEntry(1), finalEntry(2)], head: 2 })

			const restarted = applyHistoryAnswer(state, {
				entries: [finalEntry(2), joinEntry(3, 'bob-session'), finalEntry(4, { speakerSessionId: 'bob-session' })],
				head: 4,
			}, 1)

			expect(restarted).toBe(false)
			expect(state.entries.map((entry) => entry.seq)).toEqual([1, 2, 3, 4])
			expect(state.entries[2]).toEqual(joinEntry(3, 'bob-session'))
			expect(state.head).toBe(4)
		})

		it('accepts entries that do not directly follow the known position', () => {
			const state = historyState({ entries: [finalEntry(1)], head: 1 })

			const restarted = applyHistoryAnswer(state, { entries: [finalEntry(5), finalEntry(6)], head: 6 }, 1)

			expect(restarted).toBe(false)
			expect(state.entries.map((entry) => entry.seq)).toEqual([1, 5, 6])
			expect(state.head).toBe(6)
		})

		it('changes nothing with an empty answer for the known position', () => {
			const state = historyState({ entries: [finalEntry(1)], head: 1 })
			applyTranscriptMessage(state, transcript({ final: false, message: 'Hel' }))

			const restarted = applyHistoryAnswer(state, { entries: [], head: 1 }, 1)

			expect(restarted).toBe(false)
			expect(state.entries).toEqual([finalEntry(1)])
			expect(state.head).toBe(1)
			expect(state.partials['alice-session'].message).toBe('Hel')
		})

		it('follows the position of the service when it has no entries left for it', () => {
			const state = historyState({ entries: [finalEntry(1)], head: 1 })

			applyHistoryAnswer(state, { entries: [], head: 4 }, 1)

			expect(state.entries).toEqual([finalEntry(1)])
			expect(state.head).toBe(4)
		})

		it('keeps entries received through signaling while the request was running', () => {
			// Requested at position 1, positions 2 and 3 arrived through signaling meanwhile
			const state = historyState({ entries: [finalEntry(1), finalEntry(2), finalEntry(3)], head: 3 })

			const restarted = applyHistoryAnswer(state, { entries: [finalEntry(2)], head: 2 }, 1)

			expect(restarted).toBe(false)
			expect(state.entries.map((entry) => entry.seq)).toEqual([1, 2, 3])
			expect(state.head).toBe(3)
		})

		it('removes the partial of the speaker of a final text only', () => {
			const state = historyState()
			applyTranscriptMessage(state, transcript({ final: false, message: 'Hel' }))
			applyTranscriptMessage(state, transcript({ final: false, message: 'Hi', speakerSessionId: 'bob-session' }))
			applyTranscriptMessage(state, transcript({ final: false, message: 'Hey', speakerSessionId: 'carol-session' }))

			applyHistoryAnswer(state, { entries: [finalEntry(1), joinEntry(2, 'carol-session')], head: 2 }, 0)

			expect(Object.keys(state.partials)).toEqual(['bob-session', 'carol-session'])
		})

		it('drops the history when the service is behind the requested position', () => {
			const state = historyState({ entries: [finalEntry(1), finalEntry(2), finalEntry(3)], head: 3 })
			applyTranscriptMessage(state, transcript({ final: false, message: 'Hel' }))

			const restarted = applyHistoryAnswer(state, { entries: [], head: 1 }, 3)

			expect(restarted).toBe(true)
			expect(state).toEqual({ entries: [], head: 0, partials: {} })
		})
	})

	describe('resolveSpeaker', () => {
		const participantsByActor: Record<string, { actorType: string, actorId: string, displayName: string }> = {
			'users/alice': { actorType: 'users', actorId: 'alice', displayName: 'Alice Current' },
			'users/bob': { actorType: 'users', actorId: 'bob', displayName: 'Bob Current' },
		}
		const participantsBySession: Record<string, { actorType: string, actorId: string, displayName: string }> = {
			'bob-session': { actorType: 'users', actorId: 'bob', displayName: 'Bob Current' },
			'carol-session': { actorType: 'users', actorId: 'carol', displayName: 'Carol Current' },
			'dave-session': { actorType: 'guests', actorId: 'dave', displayName: '' },
		}
		const callParticipantsBySession: Record<string, { actorType: string | null, actorId: string | null, displayName: string }> = {
			'bob-session': { actorType: 'users', actorId: 'bob', displayName: 'Bob In Call' },
			'erin-session': { actorType: 'users', actorId: 'erin', displayName: 'Erin In Call' },
			'frank-session': { actorType: 'guests', actorId: 'frank', displayName: '' },
			'grace-session': { actorType: null, actorId: null, displayName: 'Grace In Call' },
		}
		const callParticipantsByActor: Record<string, { actorType: string | null, actorId: string | null, displayName: string }> = {
			'users/alice': { actorType: 'users', actorId: 'alice', displayName: 'Alice In Call' },
			'users/erin': { actorType: 'users', actorId: 'erin', displayName: 'Erin In Call' },
		}
		const lookups: LiveTranscriptionSpeakerLookups = {
			findParticipantByActor: (actorType, actorId) => participantsByActor[actorType + '/' + actorId] ?? null,
			findParticipantBySession: (signalingSessionId) => participantsBySession[signalingSessionId] ?? null,
			findCallParticipantBySession: (signalingSessionId) => callParticipantsBySession[signalingSessionId] ?? null,
			findCallParticipantByActor: (actorType, actorId) => callParticipantsByActor[actorType + '/' + actorId] ?? null,
			ownActorType: 'users',
			ownActorId: 'bob',
			ownSignalingSessionId: 'own-session',
		}

		const TEST_CASES: [string, Parameters<typeof resolveSpeaker>[0], LiveTranscriptionSpeaker][] = [
			// Actor given by the service
			[
				'prefers the name Talk has for the actor',
				{ speakerSessionId: 'old-session', actorType: 'users', actorId: 'alice', actorDisplayName: 'Alice Before' },
				{ actorType: 'users', actorId: 'alice', displayName: 'Alice Current', isOwn: false },
			],
			[
				'uses the given name for an actor Talk does not know',
				{ speakerSessionId: 'old-session', actorType: 'guests', actorId: 'abc', actorDisplayName: 'Visitor' },
				{ actorType: 'guests', actorId: 'abc', displayName: 'Visitor', isOwn: false },
			],
			[
				'returns an empty name for an actor without any name',
				{ speakerSessionId: 'old-session', actorType: 'guests', actorId: 'abc' },
				{ actorType: 'guests', actorId: 'abc', displayName: '', isOwn: false },
			],
			[
				'identifies the speaker by the actor and not by the session',
				{ speakerSessionId: 'carol-session', actorType: 'users', actorId: 'alice' },
				{ actorType: 'users', actorId: 'alice', displayName: 'Alice Current', isOwn: false },
			],
			[
				'marks a text of an earlier session of the current user as own',
				{ speakerSessionId: 'old-session', actorType: 'users', actorId: 'bob' },
				{ actorType: 'users', actorId: 'bob', displayName: 'Bob Current', isOwn: true },
			],
			// Session known to Talk
			[
				'identifies the speaker by the session without an actor',
				{ speakerSessionId: 'carol-session' },
				{ actorType: 'users', actorId: 'carol', displayName: 'Carol Current', isOwn: false },
			],
			[
				'ignores half an actor',
				{ speakerSessionId: 'carol-session', actorType: 'guests' },
				{ actorType: 'users', actorId: 'carol', displayName: 'Carol Current', isOwn: false },
			],
			[
				'uses the given name for a participant without a name',
				{ speakerSessionId: 'dave-session', actorDisplayName: 'Dave' },
				{ actorType: 'guests', actorId: 'dave', displayName: 'Dave', isOwn: false },
			],
			[
				'marks a text of a session of the current user as own',
				{ speakerSessionId: 'bob-session' },
				{ actorType: 'users', actorId: 'bob', displayName: 'Bob Current', isOwn: true },
			],
			// Known to the call only
			[
				'uses the name the call has for a given actor Talk does not know',
				{ speakerSessionId: 'erin-session', actorType: 'users', actorId: 'erin', actorDisplayName: 'Erin Before' },
				{ actorType: 'users', actorId: 'erin', displayName: 'Erin In Call', isOwn: false },
			],
			[
				'uses the name the call has for a given actor of an earlier session',
				{ speakerSessionId: 'old-session', actorType: 'users', actorId: 'erin' },
				{ actorType: 'users', actorId: 'erin', displayName: 'Erin In Call', isOwn: false },
			],
			[
				'does not use the name the call has for the session of another actor',
				{ speakerSessionId: 'erin-session', actorType: 'guests', actorId: 'abc' },
				{ actorType: 'guests', actorId: 'abc', displayName: '', isOwn: false },
			],
			[
				'identifies the speaker by the session the call knows without an actor',
				{ speakerSessionId: 'erin-session' },
				{ actorType: 'users', actorId: 'erin', displayName: 'Erin In Call', isOwn: false },
			],
			[
				'uses the given name for a participant of the call without a name',
				{ speakerSessionId: 'frank-session', actorDisplayName: 'Frank' },
				{ actorType: 'guests', actorId: 'frank', displayName: 'Frank', isOwn: false },
			],
			[
				'uses the name the call has for a session without a known actor',
				{ speakerSessionId: 'grace-session', actorDisplayName: 'Grace Before' },
				{ actorType: null, actorId: null, displayName: 'Grace In Call', isOwn: false },
			],
			// Neither actor nor session known
			[
				'uses the given name when neither actor nor session are known',
				{ speakerSessionId: 'gone-session', actorDisplayName: 'Somebody' },
				{ actorType: null, actorId: null, displayName: 'Somebody', isOwn: false },
			],
			[
				'returns an empty name when nothing is known',
				{ speakerSessionId: 'gone-session' },
				{ actorType: null, actorId: null, displayName: '', isOwn: false },
			],
			[
				'marks a text of the current session as own without a known actor',
				{ speakerSessionId: 'own-session' },
				{ actorType: null, actorId: null, displayName: '', isOwn: true },
			],
		]

		it.each(TEST_CASES)('%s', (_, source, speaker) => {
			expect(resolveSpeaker(source, lookups)).toEqual(speaker)
		})
	})

	describe('groupLiveTranscriptionHistory', () => {
		const grouping: LiveTranscriptionHistoryGrouping = {
			// Alice has two sessions
			getSpeakerKey: (source) => source.speakerSessionId.startsWith('alice') ? 'alice' : source.speakerSessionId,
			languages: {
				en: { name: 'English', metadata: { separator: ' ', rtl: false } },
				ja: { name: 'Japanese', metadata: { separator: '', rtl: false } },
				ar: { name: 'Arabic', metadata: { separator: ' ', rtl: true } },
			},
		}

		/**
		 * @param speakerSessionId session of the speaker
		 * @param message text that may still change
		 * @param langId language of the text
		 */
		function partialsOf(speakerSessionId: string, message: string, langId: string = 'en'): Record<string, LiveTranscriptionPartial> {
			return { [speakerSessionId]: { speakerSessionId, message, langId } }
		}

		/**
		 * Reduce the rows to what is shown, one string per row
		 *
		 * @param entries final texts and joins
		 * @param partials texts that may still change
		 */
		function shown(entries: LiveTranscriptionHistoryEntry[], partials: Record<string, LiveTranscriptionPartial> = {}) {
			return groupLiveTranscriptionHistory(entries, partials, grouping).map((row) => {
				return row.type === 'join'
					? `join ${row.speaker.speakerSessionId}`
					: `${row.speaker.speakerSessionId}${row.isFinal ? '' : ' (may change)'}: ${row.chunks.map((chunk) => chunk.text).join('')}`
			})
		}

		const bob = { speakerSessionId: 'bob-session' }

		const TEST_CASES: [string, LiveTranscriptionHistoryEntry[], Record<string, LiveTranscriptionPartial>, string[]][] = [
			['no entries', [], {}, []],
			[
				'consecutive texts of a speaker form one block',
				[finalEntry(1, { message: 'And' }), finalEntry(2, { message: 'so, my fellow Americans.' })],
				{},
				['alice-session: And so, my fellow Americans.'],
			],
			[
				'another speaker starts a new block',
				[finalEntry(1, { message: 'Hello' }), finalEntry(2, { ...bob, message: 'Hi' }), finalEntry(3, { message: 'How are you?' })],
				{},
				['alice-session: Hello', 'bob-session: Hi', 'alice-session: How are you?'],
			],
			[
				'another session of the same speaker continues the block',
				[finalEntry(1, { message: 'Hello' }), finalEntry(2, { speakerSessionId: 'alice-session-2', message: 'again' })],
				{},
				['alice-session: Hello again'],
			],
			[
				'a join is a row of its own and ends a block',
				[finalEntry(1, { message: 'Hello' }), joinEntry(2, 'bob-session'), finalEntry(3, { message: 'Welcome' })],
				{},
				['alice-session: Hello', 'join bob-session', 'alice-session: Welcome'],
			],
			[
				'texts are joined with the separator of their language',
				[finalEntry(1, { message: 'こんにちは', langId: 'ja' }), finalEntry(2, { message: '皆さん', langId: 'ja' })],
				{},
				['alice-session: こんにちは皆さん'],
			],
			[
				'texts in different languages are joined with a space',
				[finalEntry(1, { message: 'こんにちは', langId: 'ja' }), finalEntry(2, { message: 'Hello', langId: 'en' })],
				{},
				['alice-session: こんにちは Hello'],
			],
			[
				'texts in an unknown language are joined with a space',
				[finalEntry(1, { message: 'Saluton', langId: 'eo' }), finalEntry(2, { message: 'mondo', langId: 'eo' })],
				{},
				['alice-session: Saluton mondo'],
			],
			[
				'a change of the text direction starts a new block',
				[finalEntry(1, { message: 'Hello' }), finalEntry(2, { message: 'مرحبا', langId: 'ar' })],
				{},
				['alice-session: Hello', 'alice-session: مرحبا'],
			],
			[
				'a text that may still change does not join the block of its speaker',
				[finalEntry(1, { message: 'And' })],
				partialsOf('alice-session', 'so, my'),
				['alice-session: And', 'alice-session (may change): so, my'],
			],
			[
				'a text that may still change comes after the final texts of all speakers',
				[finalEntry(1, { message: 'And' }), finalEntry(2, { ...bob, message: 'Hi' })],
				partialsOf('alice-session', 'so, my'),
				['alice-session: And', 'bob-session: Hi', 'alice-session (may change): so, my'],
			],
			[
				'texts that may still change of several speakers are a block each',
				[finalEntry(1, { message: 'And' })],
				{ ...partialsOf('bob-session', 'Hi'), ...partialsOf('alice-session', 'so, my'), ...partialsOf('alice-session-2', 'fellow') },
				['alice-session: And', 'bob-session (may change): Hi', 'alice-session (may change): so, my', 'alice-session-2 (may change): fellow'],
			],
			[
				'a text that may still change is shown without any final text',
				[],
				partialsOf('bob-session', 'Hi'),
				['bob-session (may change): Hi'],
			],
		]

		it.each(TEST_CASES)('%s', (_, entries, partials, rows) => {
			expect(shown(entries, partials)).toEqual(rows)
		})

		it('describes a block by its first text', () => {
			const rows = groupLiveTranscriptionHistory(
				[finalEntry(4, { message: 'And', actorType: 'users', actorId: 'alice' }), finalEntry(5, { message: 'so', langId: 'en_US' })],
				{},
				grouping,
			)

			expect(rows).toEqual([{
				type: 'block',
				id: 'final-4',
				t: 1004,
				speaker: finalEntry(4, { message: 'And', actorType: 'users', actorId: 'alice' }),
				isFinal: true,
				isRightToLeft: false,
				chunks: [
					{ text: 'And', lang: 'en' },
					{ text: ' so', lang: 'en-US' },
				],
			}])
		})

		it('describes a join and a block without final text', () => {
			const rows = groupLiveTranscriptionHistory([joinEntry(7, 'bob-session')], partialsOf('bob-session', 'Hi'), grouping)

			expect(rows).toEqual([
				{ type: 'join', id: 'join-7', t: 1007, speaker: joinEntry(7, 'bob-session') },
				{ type: 'block', id: 'partial-bob-session', t: null, speaker: { speakerSessionId: 'bob-session', message: 'Hi', langId: 'en' }, isFinal: false, isRightToLeft: false, chunks: [{ text: 'Hi', lang: 'en' }] },
			])
		})
	})
})
