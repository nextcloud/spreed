/*!
 * SPDX-FileCopyrightText: 2026 Nextcloud GmbH and Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

import type {
	LiveTranscriptionHistoryEntry,
	SignalingMessage,
	TranscriptSignalingMessage,
} from '../../types/index.ts'
import type {
	LiveTranscriptionHistoryState,
} from '../liveTranscriptionHistory.ts'

import { afterEach, beforeEach, describe, expect, it, vi } from 'vitest'
import {
	applyHistoryAnswer,
	applyTranscriptMessage,
	isTranscriptSignalingMessage,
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
})
