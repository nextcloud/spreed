/*!
 * SPDX-FileCopyrightText: 2026 Nextcloud GmbH and Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

import { mount } from '@vue/test-utils'
import { expect, test } from 'vitest'
import NewMessageAbsenceInfo from './NewMessageAbsenceInfo.vue'
import router from '../../__mocks__/router.js'
import { formatDateTime } from '../../utils/formattedTime.ts'

test('NewMessageAbsenceInfo.vue shows a single line until it is expanded', async () => {
	const userAbsence = { userId: 'alice', startDate: 1797206400, endDate: 1798416000, message: 'I am on holiday.', replacementUserId: 'bob' }
	const period = `${formatDateTime(userAbsence.startDate * 1000, 'shortDate')} - ${formatDateTime(userAbsence.endDate * 1000, 'shortDate')}`
	const wrapper = mount(NewMessageAbsenceInfo, {
		global: { plugins: [router], stubs: { AvatarWrapper: true, NcUserBubble: true } },
		props: { displayName: 'Alice', userAbsence },
	})
	const lines = () => wrapper.findAll('p').map((line) => line.text())

	expect(lines()).toEqual([`Alice is out of office: ${period}`])

	await wrapper.find('button').trigger('click')

	expect(lines()).toEqual([
		'Alice is out of office and might not respond.',
		`Absence period: ${period}`,
		'Replacement:',
		userAbsence.message,
	])
})
