/*!
 * SPDX-FileCopyrightText: 2026 Nextcloud GmbH and Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

import { loadState } from '@nextcloud/initial-state'
import { shallowMount } from '@vue/test-utils'
import { describe, expect, it } from 'vitest'
import MatterbridgeIntegration from './MatterbridgeIntegration.vue'

describe('MatterbridgeIntegration.vue', () => {
	it('warns and disables installation when proc_open is unavailable', () => {
		loadState.mockImplementation((app, key) => ({
			matterbridge_enable: false,
			matterbridge_version: '',
			matterbridge_error: 'proc_open',
		}[key]))

		const wrapper = shallowMount(MatterbridgeIntegration)
		const noteCard = wrapper.findComponent({ name: 'NcNoteCard' })
		const installButton = wrapper.findComponent({ name: 'NcButton' })

		expect(noteCard.exists()).toBe(true)
		expect(noteCard.props('text')).toContain('proc_open')
		expect(installButton.props('disabled')).toBe(true)
	})
})
