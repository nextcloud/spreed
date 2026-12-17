/*!
 * SPDX-FileCopyrightText: 2026 Nextcloud GmbH and Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

import { flushPromises, mount } from '@vue/test-utils'
import { afterEach, beforeEach, describe, expect, test, vi } from 'vitest'
import { h, ref } from 'vue'
import { useStore } from 'vuex'

const mocks = vi.hoisted(() => ({
	token: { current: null },
	threadId: { current: null },
}))

vi.mock('vuex', async () => {
	const vuex = await vi.importActual('vuex')
	return { ...vuex, useStore: vi.fn() }
})
vi.mock('vue-router', async () => {
	const vueRouter = await vi.importActual('vue-router')
	return {
		...vueRouter,
		useRoute: () => ({ name: 'conversation', params: { token: mocks.token.current?.value }, hash: '' }),
	}
})
vi.mock('../useGetToken.ts', () => ({
	useGetToken: () => mocks.token.current,
}))
vi.mock('../useGetThreadId.ts', () => ({
	useGetThreadId: () => mocks.threadId.current,
}))

describe('useGetMessages', () => {
	let wrapper
	let chatStore
	let EventBus
	let dispatchMock
	let getMessagesContext

	const TOKEN = 'room-token'

	/**
	 * Mount a component driving useGetMessagesProvider.
	 */
	async function mountGetMessages() {
		vi.resetModules()
		const { createPinia, setActivePinia } = await import('pinia')
		const pinia = createPinia()
		setActivePinia(pinia)
		const { useChatStore } = await import('../../stores/chat.ts')
		chatStore = useChatStore(pinia)
		EventBus = (await import('../../services/EventBus.ts')).EventBus
		const { useGetMessagesProvider, useGetMessages } = await import('../useGetMessages.ts')
		const GetMessagesConsumer = {
			setup() {
				getMessagesContext = useGetMessages()
				return () => null
			},
		}
		wrapper = mount({
			setup() {
				useGetMessagesProvider()
				return () => h(GetMessagesConsumer)
			},
		}, {
			global: {
				plugins: [pinia],
			},
		})
		await flushPromises()
	}

	beforeEach(() => {
		vi.useFakeTimers()
		mocks.token.current = ref(TOKEN)
		mocks.threadId.current = ref(0)

		const conversation = {
			token: TOKEN,
			lastReadMessage: 41,
			lastMessage: { id: 41, token: TOKEN },
		}

		dispatchMock = vi.fn(async () => ({ data: { ocs: { data: [] } } }))

		useStore.mockReturnValue({
			dispatch: dispatchMock,
			getters: {
				conversation: () => conversation,
				findParticipant: () => ({ attendeeId: 'attendee-1' }),
				isInLobby: false,
				message: () => undefined,
			},
		})
	})

	afterEach(() => {
		wrapper?.unmount()
		vi.useRealTimers()
		vi.clearAllMocks()
	})

	test.each([
		['HTTP 503 error', Object.assign(new Error('Service Unavailable'), { isAxiosError: true, response: { status: 503 } })],
		['network error', new Error('Network Error')],
	])('chat-relay fallback polls from pre-failure cursor after first forward poll fails with %s', async (_label, pollError) => {
		dispatchMock.mockImplementation(async (action) => {
			if (action === 'getMessageContext') {
				chatStore.processChatBlocks(TOKEN, [
					{ id: 40, token: TOKEN },
					{ id: 41, token: TOKEN },
				])
				return { data: { ocs: { data: [] } } }
			}
			if (action === 'pollNewMessages') {
				throw pollError
			}
			if (action === 'fetchMessages') {
				return {
					data: {
						ocs: {
							data: [
								{ id: 42, token: TOKEN, actorType: 'users', systemMessage: '', message: 'missed' },
								{ id: 43, token: TOKEN, actorType: 'users', systemMessage: '', message: 'follow-up' },
							],
						},
					},
				}
			}
			return { data: { ocs: { data: [] } } }
		})

		await mountGetMessages()

		// Signaling advertises chat-relay support, triggering the first forward poll from 41 (which fails)
		EventBus.emit('signaling-supported-features', ['chat-relay'])
		await flushPromises()

		expect(dispatchMock).toHaveBeenCalledWith('pollNewMessages', expect.objectContaining({
			token: TOKEN,
			lastKnownMessageId: 41,
			timeout: 0,
		}))

		// A newer message (43) arrives via chat-relay, advancing getLastKnownId(TOKEN) to 43 while 42 is missing
		EventBus.emit('signaling-message-received', {
			token: TOKEN,
			message: {
				id: 43,
				token: TOKEN,
				actorType: 'users',
				systemMessage: '',
				message: 'follow-up',
				messageParameters: {},
			},
		})
		await flushPromises()
		expect(dispatchMock).toHaveBeenCalledWith('processMessage', expect.objectContaining({
			token: TOKEN,
			fromRealtime: true,
		}))
		expect(chatStore.getLastKnownId(TOKEN)).toBe(43)

		// Advance by the 120s fallback interval
		await vi.advanceTimersByTimeAsync(120_000)
		await flushPromises()

		// Fallback must fetch from 41 (not skip 42 by starting at 43, and not return early)
		expect(dispatchMock).toHaveBeenCalledWith('fetchMessages', expect.objectContaining({
			token: TOKEN,
			lastKnownMessageId: 41,
			includeLastKnown: false,
		}))
	})

	test('does not store cursor 0 when the first forward poll fails with no known messages', async () => {
		useStore.mockReturnValue({
			dispatch: dispatchMock,
			getters: {
				conversation: () => ({ token: TOKEN, lastReadMessage: 0, lastMessage: undefined }),
				findParticipant: () => ({ attendeeId: 'attendee-1' }),
				isInLobby: false,
				message: () => undefined,
			},
		})
		dispatchMock.mockImplementation(async (action) => {
			if (action === 'pollNewMessages') {
				throw new Error('Network Error')
			}
			return { data: { ocs: { data: [] } } }
		})

		await mountGetMessages()

		EventBus.emit('signaling-supported-features', ['chat-relay'])
		await flushPromises()

		expect(dispatchMock).toHaveBeenCalledWith('pollNewMessages', expect.objectContaining({
			token: TOKEN,
			lastKnownMessageId: 0,
		}))
		expect(chatStore.getLastServerResponseId(TOKEN)).toBeUndefined()
	})

	test('does not poll the new conversation before its context is loaded after switching', async () => {
		dispatchMock.mockImplementation(async (action, payload) => {
			if (action === 'getMessageContext' && payload.token === 'other-token') {
				return new Promise(() => {})
			}
			return { data: { ocs: { data: [] } } }
		})

		await mountGetMessages()

		mocks.token.current.value = 'other-token'
		await flushPromises()

		EventBus.emit('signaling-supported-features', ['chat-relay'])
		await flushPromises()

		expect(dispatchMock).not.toHaveBeenCalledWith('pollNewMessages', expect.anything())
	})

	test('does not poll the new conversation when the old context request is canceled by switching', async () => {
		let rejectOldContext
		dispatchMock.mockImplementation(async (action, payload) => {
			if (action === 'getMessageContext' && payload.token === TOKEN) {
				return new Promise((resolve, reject) => {
					rejectOldContext = reject
				})
			}
			if (action === 'getMessageContext' && payload.token === 'other-token') {
				rejectOldContext(Object.assign(new Error('canceled'), { __CANCEL__: true }))
				return new Promise(() => {})
			}
			return { data: { ocs: { data: [] } } }
		})

		await mountGetMessages()

		mocks.token.current.value = 'other-token'
		await flushPromises()

		EventBus.emit('signaling-supported-features', ['chat-relay'])
		await flushPromises()

		expect(dispatchMock).not.toHaveBeenCalledWith('pollNewMessages', expect.anything())
		expect(getMessagesContext.isInitialisingMessages.value).toBe(true)
	})
})
