/*!
 * SPDX-FileCopyrightText: 2026 Nextcloud GmbH and Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

import { mount } from '@vue/test-utils'
import { describe, expect, test, vi } from 'vitest'
import { ref } from 'vue'
import SearchMessagesTab from './SearchMessagesTab.vue'

vi.mock('vuex', async () => {
	const vuex = await vi.importActual('vuex')
	return {
		...vuex,
		useStore: vi.fn(() => ({
			getters: {
				participantsInitialised: () => true,
				participantsList: () => [],
			},
		})),
	}
})

vi.mock('../../../composables/useGetToken.ts', () => ({ useGetToken: () => 'token-1' }))
vi.mock('../../../composables/useIsInCall.js', () => ({ useIsInCall: () => ref(false) }))
vi.mock('../../../composables/useArrowNavigation.js', () => ({
	useArrowNavigation: () => ({ initializeNavigation: vi.fn(), resetNavigation: vi.fn() }),
}))
vi.mock('../../../services/coreService.ts', () => ({
	searchMessagesInCurrentConversation: vi.fn(),
}))
vi.mock('../../../services/EventBus.ts', () => ({
	EventBus: { on: vi.fn(), off: vi.fn() },
}))

function mountTab() {
	return mount(SearchMessagesTab, {
		props: { isActive: true },
		global: {
			stubs: {
				SearchBox: { template: '<div class="search-box" />', methods: { focus() {} } },
				NcSelectUsers: true,
				NcDateTimePickerNative: true,
				NcEmptyContent: true,
				NcLoadingIcon: true,
				NcButton: true,
			},
		},
	})
}

describe('SearchMessagesTab', () => {
	test('shows the person and date filters without pressing a toggle', () => {
		const wrapper = mountTab()

		const filters = wrapper.find('.search-form__search-detail')
		expect(filters.exists()).toBe(true)
		expect(filters.isVisible()).toBe(true)
		expect(wrapper.find('.search-form__search-detail__from-user').exists()).toBe(true)
		expect(wrapper.find('#search-form__search-detail__date-picker--since').exists()).toBe(true)
		expect(wrapper.find('#search-form__search-detail__date-picker--until').exists()).toBe(true)
	})

	test('drops the filter toggle that used to hide them', () => {
		const wrapper = mountTab()

		expect(wrapper.find('[aria-label="Search options"]').exists()).toBe(false)
		expect(wrapper.find('.search-form__search-bubbles').exists()).toBe(false)
	})
})
