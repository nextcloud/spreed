/*!
 * SPDX-FileCopyrightText: 2026 Nextcloud GmbH and Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

import type { VueWrapper } from '@vue/test-utils'

import { flushPromises, mount } from '@vue/test-utils'
import { createPinia, setActivePinia } from 'pinia'
import { afterEach, beforeEach, describe, expect, it, vi } from 'vitest'
import { defineComponent, nextTick } from 'vue'
import { getTalkConfig } from '../../services/CapabilitiesManager.ts'
import { EventBus } from '../../services/EventBus.ts'
import { getLiveTranscriptionHistory } from '../../services/liveTranscriptionService.ts'
import { useCallViewStore } from '../../stores/callView.ts'
import { useLiveTranscriptionHistoryStore } from '../../stores/liveTranscriptionHistory.ts'
import { useLiveTranscriptionHistory } from '../useLiveTranscriptionHistory.ts'

vi.mock('../../services/CapabilitiesManager.ts', async (importOriginal) => ({
	...(await importOriginal()),
	getTalkConfig: vi.fn(),
}))

vi.mock('../../services/liveTranscriptionService.ts', () => ({
	getLiveTranscriptionHistory: vi.fn(),
}))

const TOKEN = 'XXTOKENXX'

const TestComponent = defineComponent({
	setup() {
		useLiveTranscriptionHistory(() => TOKEN)
	},

	template: '<div />',
})

describe('useLiveTranscriptionHistory', () => {
	let callViewStore: ReturnType<typeof useCallViewStore>
	let liveTranscriptionHistoryStore: ReturnType<typeof useLiveTranscriptionHistoryStore>
	let wrapper: VueWrapper | undefined

	/**
	 * @param hasHistory whether the live transcription service provides a history
	 */
	function mockCapability(hasHistory: boolean) {
		vi.mocked(getTalkConfig).mockImplementation(((token: string, key1: string, key2: string) => {
			return token === TOKEN && key1 === 'call' && key2 === 'live-transcription-history' ? hasHistory : undefined
		}) as typeof getTalkConfig)
	}

	beforeEach(() => {
		setActivePinia(createPinia())
		callViewStore = useCallViewStore()
		liveTranscriptionHistoryStore = useLiveTranscriptionHistoryStore()
		mockCapability(true)
		vi.mocked(getLiveTranscriptionHistory).mockResolvedValue({
			data: { ocs: { meta: { status: 'ok', statuscode: 200, message: 'OK' }, data: { entries: [], head: 0 } } },
		})
	})

	afterEach(() => {
		wrapper?.unmount()
		wrapper = undefined
		vi.resetAllMocks()
	})

	it('does nothing while the live transcription is disabled', async () => {
		wrapper = mount(TestComponent)
		EventBus.emit('signaling-message', [{ type: 'transcript', from: 'service-session', speakerSessionId: 'alice-session', message: 'Hel', langId: 'en', final: false }])
		await flushPromises()

		expect(getLiveTranscriptionHistory).not.toHaveBeenCalled()
		expect(liveTranscriptionHistoryStore.token).toBe(null)
		expect(liveTranscriptionHistoryStore.partials).toEqual({})
	})

	it('starts the history when the live transcription is enabled', async () => {
		wrapper = mount(TestComponent)

		callViewStore.isLiveTranscriptionEnabled = true
		await flushPromises()

		expect(getLiveTranscriptionHistory).toHaveBeenCalledExactlyOnceWith(TOKEN, 0)
		expect(liveTranscriptionHistoryStore.token).toBe(TOKEN)
	})

	it('starts the history when the live transcription is already enabled', async () => {
		callViewStore.isLiveTranscriptionEnabled = true

		wrapper = mount(TestComponent)
		await flushPromises()

		expect(getLiveTranscriptionHistory).toHaveBeenCalledExactlyOnceWith(TOKEN, 0)
		expect(liveTranscriptionHistoryStore.token).toBe(TOKEN)
	})

	it('does nothing when the service does not provide a history', async () => {
		mockCapability(false)
		wrapper = mount(TestComponent)

		callViewStore.isLiveTranscriptionEnabled = true
		await nextTick()
		EventBus.emit('signaling-message', [{ type: 'transcript', from: 'service-session', speakerSessionId: 'alice-session', message: 'Hel', langId: 'en', final: false }])
		await flushPromises()

		expect(getLiveTranscriptionHistory).not.toHaveBeenCalled()
		expect(liveTranscriptionHistoryStore.token).toBe(null)
		expect(liveTranscriptionHistoryStore.partials).toEqual({})
	})

	it('passes texts of the live transcription service to the history', async () => {
		callViewStore.isLiveTranscriptionEnabled = true
		wrapper = mount(TestComponent)
		await flushPromises()

		EventBus.emit('signaling-message', [{ type: 'transcript', from: 'service-session', speakerSessionId: 'alice-session', message: 'Hello', langId: 'en', seq: 1 }])
		EventBus.emit('signaling-message', [{ type: 'transcript', from: 'service-session', speakerSessionId: 'bob-session', message: 'Hi', langId: 'en', final: false }])

		expect(liveTranscriptionHistoryStore.entries).toHaveLength(1)
		expect(liveTranscriptionHistoryStore.entries[0]).toMatchObject({ seq: 1, type: 'final', speakerSessionId: 'alice-session', message: 'Hello' })
		expect(liveTranscriptionHistoryStore.partials['bob-session'].message).toBe('Hi')
	})

	it('ignores other signaling messages', async () => {
		callViewStore.isLiveTranscriptionEnabled = true
		wrapper = mount(TestComponent)
		await flushPromises()

		EventBus.emit('signaling-message', [{ type: 'reaction', from: 'alice-session', payload: { reaction: '👍' } }])
		EventBus.emit('signaling-message', [{ type: 'transcript', from: 'service-session', message: 'No speaker', langId: 'en', seq: 1 }])

		expect(liveTranscriptionHistoryStore.entries).toEqual([])
		expect(liveTranscriptionHistoryStore.partials).toEqual({})
	})

	it('drops the history when the live transcription is disabled', async () => {
		callViewStore.isLiveTranscriptionEnabled = true
		wrapper = mount(TestComponent)
		await flushPromises()
		EventBus.emit('signaling-message', [{ type: 'transcript', from: 'service-session', speakerSessionId: 'alice-session', message: 'Hello', langId: 'en', seq: 1 }])

		callViewStore.isLiveTranscriptionEnabled = false
		await nextTick()
		EventBus.emit('signaling-message', [{ type: 'transcript', from: 'service-session', speakerSessionId: 'alice-session', message: 'Hel', langId: 'en', final: false }])

		expect(liveTranscriptionHistoryStore.token).toBe(null)
		expect(liveTranscriptionHistoryStore.entries).toEqual([])
		expect(liveTranscriptionHistoryStore.partials).toEqual({})
	})

	it('reads the history again when the live transcription is enabled again', async () => {
		callViewStore.isLiveTranscriptionEnabled = true
		wrapper = mount(TestComponent)
		await flushPromises()
		callViewStore.isLiveTranscriptionEnabled = false
		await nextTick()

		callViewStore.isLiveTranscriptionEnabled = true
		await flushPromises()

		expect(getLiveTranscriptionHistory).toHaveBeenCalledTimes(2)
		expect(getLiveTranscriptionHistory).toHaveBeenLastCalledWith(TOKEN, 0)
	})

	it('stops listening and drops the history when unmounted', async () => {
		callViewStore.isLiveTranscriptionEnabled = true
		wrapper = mount(TestComponent)
		await flushPromises()
		EventBus.emit('signaling-message', [{ type: 'transcript', from: 'service-session', speakerSessionId: 'alice-session', message: 'Hello', langId: 'en', seq: 1 }])

		wrapper.unmount()
		wrapper = undefined
		EventBus.emit('signaling-message', [{ type: 'transcript', from: 'service-session', speakerSessionId: 'alice-session', message: 'Hel', langId: 'en', final: false }])

		expect(liveTranscriptionHistoryStore.token).toBe(null)
		expect(liveTranscriptionHistoryStore.entries).toEqual([])
		expect(liveTranscriptionHistoryStore.partials).toEqual({})
	})
})
