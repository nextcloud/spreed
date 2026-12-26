/*!
 * SPDX-FileCopyrightText: 2026 Nextcloud GmbH and Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

import { flushPromises, mount } from '@vue/test-utils'
import { describe, expect, test } from 'vitest'
import { ref } from 'vue'
import { useArrowNavigation } from '../useArrowNavigation.js'

describe('useArrowNavigation', () => {
	test.each([
		{ title: 'the first of the loaded items', loaded: [2, 3], hasMore: true, focused: '[data-nav-load-more]', expected: '2' },
		{ title: 'the first item of the last page', loaded: [2], hasMore: false, focused: '[data-nav-load-more]', expected: '2' },
		{ title: 'the previous item if nothing was loaded', loaded: [], hasMore: false, focused: '[data-nav-load-more]', expected: '1' },
		{ title: 'nowhere if focus left the list meanwhile', loaded: [2], hasMore: false, focused: 'textarea', expected: '' },
	])('moves focus from the "load more" item to $title', async ({ loaded, hasMore, focused, expected }) => {
		const rows = ref([1])
		const isLoadMoreShown = ref(true)
		let navigation
		const wrapper = mount({
			components: { SearchBox: { template: '<input>' } },
			setup() {
				const list = ref(null)
				const searchBox = ref(null)
				navigation = useArrowNavigation(list, searchBox)
				return { list, searchBox, rows, isLoadMoreShown }
			},
			template: `<div>
				<div ref="list">
					<SearchBox ref="searchBox" />
					<button v-for="row in rows" :key="row" :data-nav-id="row">{{ row }}</button>
					<button v-if="isLoadMoreShown" data-nav-id="more" data-nav-load-more>More</button>
				</div>
				<textarea />
			</div>`,
		}, { attachTo: document.body })
		navigation.initializeNavigation()
		wrapper.get('[data-nav-load-more]').element.focus()
		wrapper.get(focused).element.focus()

		rows.value.push(...loaded)
		isLoadMoreShown.value = hasMore
		await flushPromises()
		navigation.initializeNavigation()
		const focusedText = document.activeElement.textContent
		wrapper.unmount()

		expect(focusedText).toBe(expected)
	})
})
