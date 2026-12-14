/*!
 * SPDX-FileCopyrightText: 2026 Nextcloud GmbH and Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

import { flushPromises, mount } from '@vue/test-utils'
import { createPinia, setActivePinia } from 'pinia'
import { afterEach, beforeEach, describe, expect, test, vi } from 'vitest'
import CallView from './CallView.vue'
import LiveTranscriptionHistory from './shared/LiveTranscriptionHistory.vue'
import LiveTranscriptionRenderer from './shared/LiveTranscriptionRenderer.vue'
import { getTalkConfig } from '../../services/CapabilitiesManager.ts'
import { useCallViewStore } from '../../stores/callView.ts'

vi.mock('@nextcloud/event-bus', () => ({
	EventBus: {
		on: vi.fn(),
		off: vi.fn(),
	},
	emit: vi.fn(),
	subscribe: vi.fn(),
	unsubscribe: vi.fn(),
}))

vi.mock('../../utils/webrtc/index.js', () => ({
	callParticipantCollection: {
		callParticipantModels: [],
		on: vi.fn(),
		off: vi.fn(),
	},
	localCallParticipantModel: {
		attributes: {
			peerId: 'local-peer',
		},
	},
	localMediaModel: {
		attributes: {
			localScreen: null,
			videoEnabled: false,
		},
		disableAudio: vi.fn(),
		disableVideo: vi.fn(),
	},
}))

vi.mock('../../services/CapabilitiesManager.ts', async (importOriginal) => {
	const original = await importOriginal()
	return {
		...original,
		getTalkConfig: vi.fn(original.getTalkConfig),
	}
})

const { getTalkConfig: originalGetTalkConfig } = await vi.importActual('../../services/CapabilitiesManager.ts')

vi.mock('../../composables/useLiveTranscriptionHistory.ts', () => ({
	useLiveTranscriptionHistory: vi.fn(),
}))

describe('CallView.vue', () => {
	const TOKEN = 'XXTOKENXX'
	let wrapper

	beforeEach(() => {
		setActivePinia(createPinia())
	})

	afterEach(() => {
		wrapper?.unmount()
	})

	const mountCallView = (props = {}) => {
		return mount(CallView, {
			props: {
				token: TOKEN,
				...props,
			},
			global: {
				stubs: {
					ViewerOverlayCallView: true,
					EmptyCallView: true,
					VideoVue: true,
					LocalVideo: true,
					ScreenShare: true,
					PresenterOverlay: true,
					VideosGrid: true,
					ReactionToaster: true,
					LiveTranscriptionRenderer: {
						name: 'LiveTranscriptionRenderer',
						data: () => ({ transcriptBlocks: [] }),
						template: '<div />',
					},
					LiveTranscriptionHistory: true,
					BottomBar: true,
				},
			},
		})
	}

	describe('video overlay mouse/keyboard activity tracking', () => {
		beforeEach(() => {
			vi.useFakeTimers()
		})

		afterEach(() => {
			vi.restoreAllMocks()
			vi.useRealTimers()
		})

		test('showVideoOverlay becomes false after 5000ms of inactivity', async () => {
			wrapper = mountCallView()

			expect(wrapper.findComponent({ name: 'VideosGrid' }).props('showVideoOverlay')).toBe(true)

			// Trigger activity to start the timer
			await wrapper.find('div#call-container').trigger('mousemove')

			vi.advanceTimersByTime(5000)
			await flushPromises()

			expect(wrapper.findComponent({ name: 'VideosGrid' }).props('showVideoOverlay')).toBe(false)
		})

		test('handleMovement resets the timer', async () => {
			wrapper = mountCallView()

			// Start the initial timer
			expect(wrapper.findComponent({ name: 'VideosGrid' }).props('showVideoOverlay')).toBe(true)

			// Advance 3 seconds
			vi.advanceTimersByTime(3000)
			await flushPromises()

			expect(wrapper.findComponent({ name: 'VideosGrid' }).props('showVideoOverlay')).toBe(true)

			// Call handleMovement to reset timer
			await wrapper.find('div#call-container').trigger('mousemove')

			// Still visible
			expect(wrapper.findComponent({ name: 'VideosGrid' }).props('showVideoOverlay')).toBe(true)

			// Advance another 3 seconds (6 total from start, but 3 from reset)
			vi.advanceTimersByTime(3000)
			await flushPromises()

			expect(wrapper.findComponent({ name: 'VideosGrid' }).props('showVideoOverlay')).toBe(true)

			// Advance final 2 seconds (5 from the reset)
			vi.advanceTimersByTime(2000)
			await flushPromises()

			expect(wrapper.findComponent({ name: 'VideosGrid' }).props('showVideoOverlay')).toBe(false)
		})

		test('handleMovement sets showVideoOverlay to true', async () => {
			wrapper = mountCallView()

			// Start the timer
			await wrapper.find('div#call-container').trigger('mousemove')

			// Let the overlay hide
			vi.advanceTimersByTime(5000)
			await flushPromises()

			expect(wrapper.findComponent({ name: 'VideosGrid' }).props('showVideoOverlay')).toBe(false)

			// Call handleMovement again
			await wrapper.find('div#call-container').trigger('mousemove')

			expect(wrapper.findComponent({ name: 'VideosGrid' }).props('showVideoOverlay')).toBe(true)
		})

		test('hideOverlay immediately sets showVideoOverlay to false', async () => {
			wrapper = mountCallView()

			expect(wrapper.findComponent({ name: 'VideosGrid' }).props('showVideoOverlay')).toBe(true)

			await wrapper.find('div#call-container').trigger('mouseleave')

			expect(wrapper.findComponent({ name: 'VideosGrid' }).props('showVideoOverlay')).toBe(false)
		})
	})

	describe('live transcription history', () => {
		/**
		 * @param hasHistory whether the live transcription service keeps a history
		 */
		function mockHistoryCapability(hasHistory) {
			vi.mocked(getTalkConfig).mockImplementation((token, key1, key2) => {
				return key1 === 'call' && key2 === 'live-transcription-history'
					? hasHistory
					: originalGetTalkConfig(token, key1, key2)
			})
		}

		/**
		 * Enable the live transcription and let it show a text
		 */
		async function showLiveTranscriptionText() {
			useCallViewStore().isLiveTranscriptionEnabled = true
			await flushPromises()
			wrapper.findComponent(LiveTranscriptionRenderer).vm.transcriptBlocks.push({ id: 1 })
			await flushPromises()
		}

		test('is offered next to the live transcription', async () => {
			mockHistoryCapability(true)
			wrapper = mountCallView()

			await showLiveTranscriptionText()

			expect(wrapper.findComponent(LiveTranscriptionRenderer).exists()).toBe(true)
			expect(wrapper.findComponent(LiveTranscriptionHistory).exists()).toBe(true)
		})

		test('is not offered before the live transcription shows a text', async () => {
			mockHistoryCapability(true)
			wrapper = mountCallView()

			useCallViewStore().isLiveTranscriptionEnabled = true
			await flushPromises()

			expect(wrapper.findComponent(LiveTranscriptionRenderer).exists()).toBe(true)
			expect(wrapper.findComponent(LiveTranscriptionHistory).exists()).toBe(false)
		})

		test('stays offered while it is shown', async () => {
			mockHistoryCapability(true)
			wrapper = mountCallView()
			await showLiveTranscriptionText()
			await wrapper.findComponent(LiveTranscriptionHistory).vm.$emit('update:expanded', true)

			wrapper.findComponent(LiveTranscriptionRenderer).vm.transcriptBlocks.splice(0)
			await flushPromises()

			expect(wrapper.findComponent(LiveTranscriptionHistory).exists()).toBe(true)
		})

		test('is not offered when the service keeps no history', async () => {
			mockHistoryCapability(false)
			wrapper = mountCallView()

			await showLiveTranscriptionText()

			expect(wrapper.findComponent(LiveTranscriptionRenderer).exists()).toBe(true)
			expect(wrapper.findComponent(LiveTranscriptionHistory).exists()).toBe(false)
		})

		test('is not offered while the live transcription is disabled', async () => {
			mockHistoryCapability(true)
			wrapper = mountCallView()
			await flushPromises()

			expect(wrapper.findComponent(LiveTranscriptionHistory).exists()).toBe(false)
		})

		test('takes the place of the live transcription while it is shown', async () => {
			mockHistoryCapability(true)
			wrapper = mountCallView()
			await showLiveTranscriptionText()
			const replacedClass = 'live-transcription__renderer--replaced'

			expect(wrapper.findComponent(LiveTranscriptionRenderer).classes()).not.toContain(replacedClass)

			await wrapper.findComponent(LiveTranscriptionHistory).vm.$emit('update:expanded', true)

			expect(wrapper.findComponent(LiveTranscriptionRenderer).classes()).toContain(replacedClass)
		})

		test('is closed when the live transcription is disabled', async () => {
			mockHistoryCapability(true)
			wrapper = mountCallView()
			await showLiveTranscriptionText()
			await wrapper.findComponent(LiveTranscriptionHistory).vm.$emit('update:expanded', true)

			useCallViewStore().isLiveTranscriptionEnabled = false
			await flushPromises()
			useCallViewStore().isLiveTranscriptionEnabled = true
			await flushPromises()

			expect(wrapper.findComponent(LiveTranscriptionRenderer).classes()).not.toContain('live-transcription__renderer--replaced')
		})
	})
})
