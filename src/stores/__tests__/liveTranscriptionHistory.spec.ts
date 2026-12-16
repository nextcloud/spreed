/*!
 * SPDX-FileCopyrightText: 2026 Nextcloud GmbH and Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

import type {
	LiveTranscriptionHistory,
	LiveTranscriptionHistoryEntry,
	TranscriptSignalingMessage,
} from '../../types/index.ts'

import { showError } from '@nextcloud/dialogs'
import { flushPromises } from '@vue/test-utils'
import { createPinia, setActivePinia } from 'pinia'
import { afterEach, beforeEach, describe, expect, it, vi } from 'vitest'
import { getLiveTranscriptionHistory } from '../../services/liveTranscriptionService.ts'
import { useLiveTranscriptionHistoryStore } from '../liveTranscriptionHistory.ts'

vi.mock('../../services/liveTranscriptionService.ts', () => ({
	getLiveTranscriptionHistory: vi.fn(),
}))

const TOKEN = 'XXTOKENXX'

/**
 * @param seq position of the entry
 */
function finalEntry(seq: number): LiveTranscriptionHistoryEntry {
	return { seq, type: 'final', speakerSessionId: 'alice-session', t: 1000 + seq, message: 'Text ' + seq, langId: 'en' }
}

/**
 * @param overrides fields that differ from a final text of Alice without position
 */
function transcript(overrides: Partial<TranscriptSignalingMessage> = {}): TranscriptSignalingMessage {
	return { type: 'transcript', from: 'service-session', speakerSessionId: 'alice-session', message: 'Hello', langId: 'en', ...overrides }
}

/**
 * @param history answer of the server
 */
function ocsResponse(history: LiveTranscriptionHistory) {
	return { data: { ocs: { meta: { status: 'ok', statuscode: 200, message: 'OK' }, data: history } } }
}

/**
 * Let the next read wait until its answer is given
 */
function deferNextRead() {
	let resolve!: (history: LiveTranscriptionHistory) => void
	let reject!: (error: Error) => void
	vi.mocked(getLiveTranscriptionHistory).mockImplementationOnce(() => new Promise((_resolve, _reject) => {
		resolve = (history) => _resolve(ocsResponse(history))
		reject = _reject
	}))
	return { resolve: (history: LiveTranscriptionHistory) => resolve(history), reject: (error: Error) => reject(error) }
}

describe('liveTranscriptionHistoryStore', () => {
	let store: ReturnType<typeof useLiveTranscriptionHistoryStore>

	beforeEach(() => {
		setActivePinia(createPinia())
		store = useLiveTranscriptionHistoryStore()
		vi.spyOn(console, 'error').mockImplementation(() => {})
	})

	afterEach(() => {
		vi.resetAllMocks()
	})

	describe('start', () => {
		it('reads the whole history', async () => {
			vi.mocked(getLiveTranscriptionHistory).mockResolvedValueOnce(ocsResponse({ entries: [finalEntry(1), finalEntry(2)], head: 2 }))

			store.start(TOKEN)
			expect(store.isReading).toBe(true)
			await flushPromises()

			expect(getLiveTranscriptionHistory).toHaveBeenCalledExactlyOnceWith(TOKEN, 0)
			expect(store.token).toBe(TOKEN)
			expect(store.entries).toEqual([finalEntry(1), finalEntry(2)])
			expect(store.head).toBe(2)
			expect(store.isReading).toBe(false)
		})

		it('drops the history of a previous start', async () => {
			vi.mocked(getLiveTranscriptionHistory)
				.mockResolvedValueOnce(ocsResponse({ entries: [finalEntry(1), finalEntry(2)], head: 2 }))
				.mockResolvedValueOnce(ocsResponse({ entries: [finalEntry(1)], head: 1 }))
			store.start(TOKEN)
			await flushPromises()

			store.start('other-token')
			await flushPromises()

			expect(getLiveTranscriptionHistory).toHaveBeenLastCalledWith('other-token', 0)
			expect(store.entries).toEqual([finalEntry(1)])
			expect(store.head).toBe(1)
		})
	})

	describe('handleTranscriptMessage', () => {
		beforeEach(async () => {
			vi.mocked(getLiveTranscriptionHistory).mockResolvedValueOnce(ocsResponse({ entries: [finalEntry(1)], head: 1 }))
			store.start(TOKEN)
			await flushPromises()
			vi.mocked(getLiveTranscriptionHistory).mockClear()
		})

		it('appends the next final text without a read', () => {
			store.handleTranscriptMessage(transcript({ seq: 2 }))

			expect(store.entries.map((entry) => entry.seq)).toEqual([1, 2])
			expect(store.head).toBe(2)
			expect(getLiveTranscriptionHistory).not.toHaveBeenCalled()
		})

		it('keeps a text that may still change without a read', () => {
			store.handleTranscriptMessage(transcript({ final: false, message: 'Hel' }))

			expect(store.partials['alice-session'].message).toBe('Hel')
			expect(getLiveTranscriptionHistory).not.toHaveBeenCalled()
		})

		it('reads from the known position when positions were skipped', async () => {
			vi.mocked(getLiveTranscriptionHistory).mockResolvedValueOnce(ocsResponse({ entries: [finalEntry(2), finalEntry(3)], head: 3 }))

			store.handleTranscriptMessage(transcript({ seq: 3 }))
			await flushPromises()

			expect(getLiveTranscriptionHistory).toHaveBeenCalledExactlyOnceWith(TOKEN, 1)
			expect(store.entries).toEqual([finalEntry(1), finalEntry(2), finalEntry(3)])
			expect(store.head).toBe(3)
		})

		it('reads once more when a reason came up during a read', async () => {
			const firstRead = deferNextRead()
			vi.mocked(getLiveTranscriptionHistory).mockResolvedValueOnce(ocsResponse({ entries: [finalEntry(4), finalEntry(5)], head: 5 }))

			store.handleTranscriptMessage(transcript({ seq: 3 }))
			store.handleTranscriptMessage(transcript({ seq: 5 }))
			expect(getLiveTranscriptionHistory).toHaveBeenCalledTimes(1)

			firstRead.resolve({ entries: [finalEntry(2), finalEntry(3)], head: 3 })
			await flushPromises()

			expect(getLiveTranscriptionHistory).toHaveBeenCalledTimes(2)
			expect(getLiveTranscriptionHistory).toHaveBeenLastCalledWith(TOKEN, 3)
			expect(store.entries.map((entry) => entry.seq)).toEqual([1, 2, 3, 4, 5])
			expect(store.isReading).toBe(false)
		})

		it('changes nothing when a final text was only repeated', async () => {
			vi.mocked(getLiveTranscriptionHistory).mockResolvedValueOnce(ocsResponse({ entries: [], head: 1 }))

			store.handleTranscriptMessage(transcript({ seq: 1 }))
			await flushPromises()

			expect(getLiveTranscriptionHistory).toHaveBeenCalledExactlyOnceWith(TOKEN, 1)
			expect(store.entries).toEqual([finalEntry(1)])
			expect(store.head).toBe(1)
		})

		it('reads the history again from the start when the service restarted it', async () => {
			store.handleTranscriptMessage(transcript({ seq: 2 }))
			store.handleTranscriptMessage(transcript({ seq: 3 }))
			vi.mocked(getLiveTranscriptionHistory)
				.mockResolvedValueOnce(ocsResponse({ entries: [], head: 1 }))
				.mockResolvedValueOnce(ocsResponse({ entries: [finalEntry(1)], head: 1 }))

			store.handleTranscriptMessage(transcript({ seq: 1, message: 'After the restart' }))
			await flushPromises()

			expect(getLiveTranscriptionHistory).toHaveBeenNthCalledWith(1, TOKEN, 3)
			expect(getLiveTranscriptionHistory).toHaveBeenNthCalledWith(2, TOKEN, 0)
			expect(store.entries).toEqual([finalEntry(1)])
			expect(store.head).toBe(1)
			expect(store.isReading).toBe(false)
		})

		describe('text that may still change', () => {
			beforeEach(() => {
				vi.useFakeTimers()
			})

			afterEach(() => {
				vi.useRealTimers()
			})

			it('is dropped when it was neither changed nor made final for 2 seconds', () => {
				store.handleTranscriptMessage(transcript({ final: false, message: 'Hel' }))

				vi.advanceTimersByTime(1999)
				expect(store.partials['alice-session'].message).toBe('Hel')

				vi.advanceTimersByTime(1)
				expect(store.partials).toEqual({})
			})

			it('is kept for another 2 seconds whenever it is changed', () => {
				store.handleTranscriptMessage(transcript({ final: false, message: 'Hel' }))
				vi.advanceTimersByTime(1500)
				store.handleTranscriptMessage(transcript({ final: false, message: 'Hello' }))

				vi.advanceTimersByTime(1999)
				expect(store.partials['alice-session'].message).toBe('Hello')

				vi.advanceTimersByTime(1)
				expect(store.partials).toEqual({})
			})

			it('is dropped for its speaker only', () => {
				store.handleTranscriptMessage(transcript({ final: false, message: 'Hel' }))
				vi.advanceTimersByTime(1500)
				store.handleTranscriptMessage(transcript({ final: false, speakerSessionId: 'bob-session', message: 'Hi' }))

				vi.advanceTimersByTime(500)

				expect(Object.keys(store.partials)).toEqual(['bob-session'])
			})

			it('does not drop the next one of the speaker after it was made final', () => {
				store.handleTranscriptMessage(transcript({ final: false, message: 'Hel' }))
				vi.advanceTimersByTime(1500)
				store.handleTranscriptMessage(transcript({ seq: 2 }))
				store.handleTranscriptMessage(transcript({ final: false, message: 'And' }))

				vi.advanceTimersByTime(1999)

				expect(store.partials['alice-session'].message).toBe('And')
			})

			it('is not dropped from a history started afterwards', async () => {
				store.handleTranscriptMessage(transcript({ final: false, message: 'Hel' }))
				vi.advanceTimersByTime(1500)
				vi.mocked(getLiveTranscriptionHistory).mockResolvedValueOnce(ocsResponse({ entries: [], head: 0 }))
				store.start(TOKEN)
				await vi.advanceTimersByTimeAsync(0)
				store.handleTranscriptMessage(transcript({ final: false, message: 'New' }))

				vi.advanceTimersByTime(1999)

				expect(store.partials['alice-session'].message).toBe('New')
			})
		})

		it('ignores texts while no history is kept', () => {
			store.clear()

			store.handleTranscriptMessage(transcript({ final: false }))
			store.handleTranscriptMessage(transcript({ seq: 5 }))

			expect(store.partials).toEqual({})
			expect(getLiveTranscriptionHistory).not.toHaveBeenCalled()
		})
	})

	describe('clear', () => {
		it('drops everything', async () => {
			vi.mocked(getLiveTranscriptionHistory).mockResolvedValueOnce(ocsResponse({ entries: [finalEntry(1)], head: 1 }))
			store.start(TOKEN)
			await flushPromises()
			store.handleTranscriptMessage(transcript({ final: false }))

			store.clear()

			expect(store.token).toBe(null)
			expect(store.entries).toEqual([])
			expect(store.head).toBe(0)
			expect(store.partials).toEqual({})
			expect(store.isReading).toBe(false)
		})

		it('discards an answer that arrives afterwards', async () => {
			const read = deferNextRead()
			store.start(TOKEN)

			store.clear()
			read.resolve({ entries: [finalEntry(1)], head: 1 })
			await flushPromises()

			expect(store.entries).toEqual([])
			expect(store.head).toBe(0)
			expect(store.isReading).toBe(false)
		})

		it('keeps an answer of a previous start out of the next one', async () => {
			const staleRead = deferNextRead()
			const read = deferNextRead()
			store.start(TOKEN)
			store.start(TOKEN)

			staleRead.resolve({ entries: [finalEntry(1), finalEntry(2), finalEntry(3)], head: 3 })
			await flushPromises()
			expect(store.entries).toEqual([])
			expect(store.isReading).toBe(true)

			read.resolve({ entries: [finalEntry(1)], head: 1 })
			await flushPromises()
			expect(store.entries).toEqual([finalEntry(1)])
			expect(store.isReading).toBe(false)
		})
	})

	describe('failed read', () => {
		it('keeps the history and reports the error', async () => {
			vi.mocked(getLiveTranscriptionHistory).mockResolvedValueOnce(ocsResponse({ entries: [finalEntry(1)], head: 1 }))
			store.start(TOKEN)
			await flushPromises()
			vi.mocked(getLiveTranscriptionHistory).mockRejectedValueOnce(new Error('Request failed'))

			store.handleTranscriptMessage(transcript({ seq: 3 }))
			await flushPromises()

			expect(store.entries).toEqual([finalEntry(1)])
			expect(store.head).toBe(1)
			expect(store.isReading).toBe(false)
			expect(showError).toHaveBeenCalledTimes(1)
		})

		it('is retried with the next text that does not fit, without reporting again', async () => {
			vi.mocked(getLiveTranscriptionHistory)
				.mockRejectedValueOnce(new Error('Request failed'))
				.mockRejectedValueOnce(new Error('Request failed'))
				.mockResolvedValueOnce(ocsResponse({ entries: [finalEntry(1), finalEntry(2)], head: 2 }))
			store.start(TOKEN)
			await flushPromises()

			store.handleTranscriptMessage(transcript({ seq: 2 }))
			await flushPromises()
			store.handleTranscriptMessage(transcript({ seq: 2 }))
			await flushPromises()

			expect(getLiveTranscriptionHistory).toHaveBeenCalledTimes(3)
			expect(getLiveTranscriptionHistory).toHaveBeenLastCalledWith(TOKEN, 0)
			expect(store.entries).toEqual([finalEntry(1), finalEntry(2)])
			expect(showError).toHaveBeenCalledTimes(1)
		})

		it('is reported again after the history was started again', async () => {
			vi.mocked(getLiveTranscriptionHistory).mockRejectedValue(new Error('Request failed'))
			store.start(TOKEN)
			await flushPromises()

			store.start(TOKEN)
			await flushPromises()

			expect(showError).toHaveBeenCalledTimes(2)
		})

		it('is not reported when the history was dropped meanwhile', async () => {
			const read = deferNextRead()
			store.start(TOKEN)

			store.clear()
			read.reject(new Error('Request failed'))
			await flushPromises()

			expect(showError).not.toHaveBeenCalled()
		})
	})
})
