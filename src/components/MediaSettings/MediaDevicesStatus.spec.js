/*!
 * SPDX-FileCopyrightText: 2026 Nextcloud GmbH and Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

import { flushPromises, mount } from '@vue/test-utils'
import { afterEach, beforeEach, describe, expect, test, vi } from 'vitest'
import { reactive, toRefs } from 'vue'
import MediaDevicesStatus from './MediaDevicesStatus.vue'
import MediaDevicesManager from '../../utils/webrtc/MediaDevicesManager.js'

const context = vi.hoisted(() => ({ devices: null }))

vi.mock('../../composables/useDevices.js', () => ({
	useDevices: () => context.devices,
}))

describe('MediaDevicesStatus.vue', () => {
	const enumerateDevices = vi.fn()
	let mediaDevicesManager

	beforeEach(() => {
		vi.stubGlobal('navigator', {
			mediaDevices: {
				enumerateDevices,
				getUserMedia: vi.fn(),
				addEventListener: vi.fn(),
				removeEventListener: vi.fn(),
			},
		})
		mediaDevicesManager = new MediaDevicesManager()
		context.devices = toRefs(reactive({
			audioStream: null,
			videoStream: null,
			audioStreamError: null,
			videoStreamError: null,
			audioStreamPending: false,
			videoStreamPending: false,
			microphonePermission: undefined,
			cameraPermission: undefined,
		}))
		Object.assign(context.devices, toRefs(mediaDevicesManager.attributes))
	})

	afterEach(() => {
		vi.unstubAllGlobals()
		vi.restoreAllMocks()
	})

	test('shows that no devices are available once an empty device list is received', async () => {
		enumerateDevices.mockResolvedValue([])
		const wrapper = mount(MediaDevicesStatus)
		mediaDevicesManager.enableDeviceEvents()
		expect(wrapper.text()).toBe('Configuring devices …')

		await flushPromises()

		expect(wrapper.text()).toBe('No microphone or camera available')
	})

	test('shows that no devices are available if the device list can not be received', async () => {
		vi.spyOn(console, 'error').mockImplementation(() => {})
		enumerateDevices.mockRejectedValue(new Error('failed'))
		const wrapper = mount(MediaDevicesStatus)
		mediaDevicesManager.enableDeviceEvents()

		await flushPromises()

		expect(wrapper.text()).toBe('No microphone or camera available')
	})

	test.each([
		['dismissed', 'NotAllowedError', 'prompt'],
		['error', 'NotAllowedError', 'denied'],
		['error', 'NotReadableError', 'prompt'],
	])('emits %s status for %s with permission state %s', async (status, name, state) => {
		context.devices.microphonePermission.value = state
		enumerateDevices.mockResolvedValue([{ kind: 'audioinput', deviceId: '', groupId: '', label: '' }])
		context.devices.audioStreamError.value = { name }
		const wrapper = mount(MediaDevicesStatus)
		mediaDevicesManager.enableDeviceEvents()

		await flushPromises()

		expect(wrapper.emitted('update:status').at(-1)).toEqual([status])
	})

	test('emits the prompt status until the permission is answered', async () => {
		context.devices.microphonePermission.value = 'prompt'
		enumerateDevices.mockResolvedValue([{ kind: 'audioinput', deviceId: '', groupId: '', label: '' }])
		const wrapper = mount(MediaDevicesStatus)
		mediaDevicesManager.enableDeviceEvents()

		await flushPromises()
		expect(wrapper.emitted('update:status')).toEqual([['prompt']])

		context.devices.microphonePermission.value = 'denied'
		context.devices.audioStreamError.value = { name: 'NotAllowedError' }
		await flushPromises()
		expect(wrapper.emitted('update:status').at(-1)).toEqual(['error'])
	})

	test.each([
		['prompt', 'Access to microphone was denied'],
		['denied', 'Access to microphone was denied. Allow it in the browser settings.'],
	])('explains a denied access with permission state %s', async (state, message) => {
		context.devices.microphonePermission.value = state
		mediaDevicesManager.attributes.audioInputId = ''
		mediaDevicesManager.attributes.videoInputId = null
		context.devices.audioStreamError.value = { name: 'NotAllowedError' }
		const wrapper = mount(MediaDevicesStatus)

		await flushPromises()

		expect(wrapper.text()).toBe(message)
	})

	test('shows that no devices are selected if both are set to none', () => {
		mediaDevicesManager.attributes.audioInputId = null
		mediaDevicesManager.attributes.videoInputId = null

		expect(mount(MediaDevicesStatus).text()).toBe('No microphone or camera selected')
	})

	test('keeps configuring while a found device has no stream yet', async () => {
		enumerateDevices.mockResolvedValue([{ kind: 'audioinput', deviceId: '', groupId: '', label: '' }])
		const wrapper = mount(MediaDevicesStatus)
		mediaDevicesManager.enableDeviceEvents()

		await flushPromises()

		expect(wrapper.text()).toBe('Configuring devices …')
	})
})
