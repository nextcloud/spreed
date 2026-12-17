/*!
 * SPDX-FileCopyrightText: 2026 Nextcloud GmbH and Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

import { mount } from '@vue/test-utils'
import { expect, test } from 'vitest'
import RaisedHandsCounter from './RaisedHandsCounter.vue'

test('waves only when a new hand is raised', async () => {
	const wrapper = mount(RaisedHandsCounter, { props: { count: 1 } })
	const icon = wrapper.find('.raised-hands-counter__icon')
	const wavingClass = 'raised-hands-counter__icon--waving'
	expect(icon.classes()).not.toContain(wavingClass)

	await wrapper.setProps({ count: 2 })
	expect(icon.classes()).toContain(wavingClass)

	await icon.trigger('animationend')
	expect(icon.classes()).not.toContain(wavingClass)

	await wrapper.setProps({ count: 1 })
	expect(icon.classes()).not.toContain(wavingClass)
})
