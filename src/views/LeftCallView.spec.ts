/*!
 * SPDX-FileCopyrightText: 2026 Nextcloud GmbH and Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

import type { Router } from 'vue-router'

import { flushPromises, mount } from '@vue/test-utils'
import { beforeEach, describe, expect, test } from 'vitest'
import { createMemoryHistory, createRouter } from 'vue-router'
import NcButton from '@nextcloud/vue/components/NcButton'
import LeftCallView from './LeftCallView.vue'

describe('LeftCallView.vue', () => {
	const TOKEN = 'XXTOKENXX'
	let router: Router

	beforeEach(() => {
		router = createRouter({
			history: createMemoryHistory(),
			routes: [
				{ path: '/apps/spreed/left-call', name: 'leftcall', component: LeftCallView },
				{ path: '/call/:token', name: 'conversation', component: { template: '<div />' } },
			],
		})
	})

	/**
	 * @param query route query
	 */
	async function mountAt(query: Record<string, string>) {
		await router.push({ name: 'leftcall', query })
		return mount(LeftCallView, { global: { plugins: [router] } })
	}

	test('offers to rejoin the call of the conversation that was left', async () => {
		const wrapper = await mountAt({ token: TOKEN })

		expect(wrapper.text()).toContain('You have left the call')
		const rejoinButton = wrapper.findComponent(NcButton)
		expect(rejoinButton.text()).toBe('Rejoin call')

		await rejoinButton.trigger('click')
		await flushPromises()

		expect(router.currentRoute.value.name).toBe('conversation')
		expect(router.currentRoute.value.params.token).toBe(TOKEN)
	})

	test('shows no rejoin button without a conversation', async () => {
		const wrapper = await mountAt({})

		expect(wrapper.text()).toContain('You have left the call')
		expect(wrapper.findComponent(NcButton).exists()).toBe(false)
	})
})
