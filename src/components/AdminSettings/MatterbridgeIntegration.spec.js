/*!
 * SPDX-FileCopyrightText: 2026 Nextcloud GmbH and Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

import { loadState } from '@nextcloud/initial-state'
import { flushPromises, shallowMount } from '@vue/test-utils'
import { describe, expect, it, vi } from 'vitest'
import MatterbridgeIntegration from './MatterbridgeIntegration.vue'
import { enableApp } from '../../services/appConfigService.ts'
import { getMatterbridgeVersion } from '../../services/matterbridgeService.js'

vi.mock('../../services/appConfigService.ts', () => ({ enableApp: vi.fn() }))
vi.mock('../../services/matterbridgeService.js')

describe('MatterbridgeIntegration.vue', () => {
	it.each([
		['proc_open', false],
		['binary_permissions', false],
		['binary', true],
	])('on %s error shows a warning and install button visibility is %s', (error, isInstallVisible) => {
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
		expect(installButton.exists()).toBe(isInstallVisible)
	})

	describe('installation', () => {
		/**
		 * Mount the component without the binary and click the install button
		 */
		async function install() {
			loadState.mockImplementation((app, key) => ({
				matterbridge_enable: false,
				matterbridge_version: '',
				matterbridge_error: 'binary',
			}[key]))
			vi.stubGlobal('OCP', { AppConfig: { setValue: vi.fn() } })

			const wrapper = shallowMount(MatterbridgeIntegration)
			await wrapper.findComponent({ name: 'NcButton' }).vm.$emit('click')
			await flushPromises()
			return wrapper
		}

		it('enables the integration after a successful installation', async () => {
			enableApp.mockResolvedValueOnce()
			getMatterbridgeVersion.mockResolvedValueOnce({ data: { ocs: { data: { version: '1.26.0' } } } })

			const wrapper = await install()

			expect(enableApp).toHaveBeenCalledWith('talk_matterbridge')
			expect(OCP.AppConfig.setValue).toHaveBeenCalledWith('spreed', 'enable_matterbridge', '1', expect.anything())
			expect(wrapper.findComponent({ name: 'NcCheckboxRadioSwitch' }).props('modelValue')).toBe(true)
		})

		it('allows to retry after a failed installation', async () => {
			vi.spyOn(console, 'error').mockImplementation(() => {})
			enableApp.mockRejectedValueOnce(new Error('Failed'))

			const wrapper = await install()

			expect(OCP.AppConfig.setValue).not.toHaveBeenCalled()
			expect(wrapper.findComponent({ name: 'NcButton' }).props('disabled')).toBe(false)
		})
	})
})
