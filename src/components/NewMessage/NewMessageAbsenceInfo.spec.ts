/*!
 * SPDX-FileCopyrightText: 2026 Nextcloud GmbH and Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

import { mount } from '@vue/test-utils'
import { describe, expect, test } from 'vitest'
import NewMessageAbsenceInfo from './NewMessageAbsenceInfo.vue'
import router from '../../__mocks__/router.js'
import { formatDateTime } from '../../utils/formattedTime.ts'

describe('NewMessageAbsenceInfo.vue', () => {
	const dates = { startDate: 1797206400, endDate: 1798416000 }
	const period = `${formatDateTime(dates.startDate * 1000, 'shortDate')} - ${formatDateTime(dates.endDate * 1000, 'shortDate')}`

	/**
	 * @param displayName name of the absent user
	 * @param userAbsence absence data of the user
	 */
	function mountAbsenceInfo(displayName: string, userAbsence: object) {
		return mount(NewMessageAbsenceInfo, {
			global: { plugins: [router], stubs: { AvatarWrapper: true, NcUserBubble: true } },
			props: { displayName, userAbsence },
		})
	}

	test('shows a single line until it is expanded', async () => {
		const wrapper = mountAbsenceInfo('Alice', { userId: 'alice', ...dates, message: 'I am on holiday.', replacementUserId: 'bob' })
		const lines = () => wrapper.findAll('p').map((line) => line.text())

		expect(lines()).toEqual([`Alice is out of office: ${period}`])

		await wrapper.get('button[aria-label="Expand"]').trigger('click')

		expect(lines()).toEqual([
			'Alice is out of office and might not respond.',
			`Absence period: ${period}`,
			'Replacement:',
			'I am on holiday.',
		])
	})

	test('collapses again when the user changes', async () => {
		const wrapper = mountAbsenceInfo('Alice', { userId: 'alice', ...dates, message: 'I am on holiday.' })
		await wrapper.get('button[aria-label="Expand"]').trigger('click')

		await wrapper.setProps({ displayName: 'Bob', userAbsence: { userId: 'bob', ...dates, message: 'Back tomorrow' } })

		expect(wrapper.text()).toBe(`Bob is out of office: ${period}`)
	})

	test('hides the toggle when there is nothing to expand', () => {
		const wrapper = mountAbsenceInfo('Alice & Bob', { userId: 'alice', ...dates })

		expect(wrapper.text()).toBe(`Alice & Bob is out of office: ${period}`)
		expect(wrapper.find('button').exists()).toBe(false)
	})
})
