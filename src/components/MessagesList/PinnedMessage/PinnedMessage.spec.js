/*!
 * SPDX-FileCopyrightText: 2026 Nextcloud GmbH and Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

import { flushPromises, mount } from '@vue/test-utils'
import { createPinia } from 'pinia'
import { describe, expect, test, vi } from 'vitest'
import { reactive } from 'vue'
import { createStore } from 'vuex'
import PinnedMessage from './PinnedMessage.vue'
import router from '../../../__mocks__/router.js'
import { useSharedItemsStore } from '../../../stores/sharedItems.ts'

vi.mock('../../../stores/sharedItems.ts', () => ({ useSharedItemsStore: vi.fn() }))

describe('PinnedMessage.vue', () => {
	test('expands Markdown inline, keeps the jump link and collapses when the pin changes', async () => {
		const conversation = reactive({ token: 'room', lastPinnedId: 1 })
		const store = createStore({ getters: { conversation: () => () => conversation } })
		const pinned = [1, 2].map((id) => ({
			id,
			message: `**Announcement ${id}**`,
			messageParameters: {},
			markdown: true,
		}))
		useSharedItemsStore.mockReturnValue({ sharedItems: () => ({ pinned }) })
		const wrapper = mount(PinnedMessage, { global: { plugins: [router, store, createPinia()] } })

		expect(wrapper.find('strong').exists()).toBe(false)
		await wrapper.get('button[aria-label="Expand"]').trigger('click')
		expect(wrapper.get('.pinned-message strong').text()).toBe('Announcement 1')
		expect(wrapper.get('a').attributes('href')).toContain('#message_1')
		await wrapper.get('button[aria-label="Collapse"]').trigger('click')
		expect(wrapper.find('.pinned-message').exists()).toBe(false)

		await wrapper.get('button[aria-label="Expand"]').trigger('click')
		conversation.lastPinnedId = 2
		await flushPromises()
		expect(wrapper.find('.pinned-message').exists()).toBe(false)
		expect(wrapper.get('a').attributes('href')).toContain('#message_2')
	})
})
