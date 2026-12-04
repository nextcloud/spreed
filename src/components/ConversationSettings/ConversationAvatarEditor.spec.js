/*!
 * SPDX-FileCopyrightText: 2026 Nextcloud GmbH and Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

import { shallowMount } from '@vue/test-utils'
import { describe, expect, it } from 'vitest'
import ConversationAvatarEditor from './ConversationAvatarEditor.vue'

describe('ConversationAvatarEditor.vue', () => {
	it('disables responsive cropper resizing to survive hidden containers', () => {
		const wrapper = shallowMount(ConversationAvatarEditor, {
			props: {
				conversation: { token: 'TOKEN', displayName: 'Group' },
				editable: true,
			},
		})

		const cropper = wrapper.findComponent({ name: 'VueCropper' })
		expect(cropper.exists()).toBe(true)
		expect(cropper.props('responsive')).toBe(false)
	})
})
