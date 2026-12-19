/*!
 * SPDX-FileCopyrightText: 2026 Nextcloud GmbH and Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

import { loadState } from '@nextcloud/initial-state'
import { shallowMount } from '@vue/test-utils'
import { describe, expect, it } from 'vitest'
import MatterbridgeIntegration from './MatterbridgeIntegration.vue'

describe('MatterbridgeIntegration.vue', () => {
	it.each(['proc_open', 'binary_permissions', 'binary'])('hides installation on %s errors', (error) => {
		loadState.mockImplementation((app, key) => ({
			matterbridge_enable: false,
			matterbridge_version: '',
			matterbridge_error: error,
		}[key]))

		const wrapper = shallowMount(MatterbridgeIntegration)
		const noteCard = wrapper.findComponent({ name: 'NcNoteCard' })
		const installButton = wrapper.findComponent({ name: 'NcButton' })

		expect(noteCard.exists()).toBe(true)
		if (error === 'proc_open') {
			expect(noteCard.props('text')).toContain('proc_open')
		}
		expect(installButton.exists()).toBe(false)
	})
})
