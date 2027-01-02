/*!
 * SPDX-FileCopyrightText: 2026 Nextcloud GmbH and Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

import { flushPromises } from '@vue/test-utils'
import { createPinia, setActivePinia } from 'pinia'
import { afterEach, beforeEach, describe, expect, test, vi } from 'vitest'
import { effectScope } from 'vue'
import { mediaDevicesManager } from '../../utils/webrtc/index.js'
import { useDevices } from '../useDevices.js'

vi.mock('hark', () => ({ default: () => ({ on() {}, off() {}, stop() {} }) }))
vi.mock('../../utils/media/pipeline/VirtualBackground.js', () => ({
	default: class {
		setEnabled() {}
		connectTrackSink() {}
		_setInputTrack() {}
		destroy() {}
	},
}))
vi.mock('../../utils/media/pipeline/TrackToStream.js', () => ({
	default: class {
		addInputTrackSlot() {}
	},
}))

describe('useDevices', () => {
	let scope
	let permissions

	beforeEach(() => {
		setActivePinia(createPinia())
		vi.spyOn(console, 'error').mockImplementation(() => {})

		permissions = {
			microphone: { state: 'prompt', onchange: null },
			camera: { state: 'prompt', onchange: null },
		}
		vi.stubGlobal('navigator', { permissions: { query: vi.fn(async ({ name }) => permissions[name]) } })

		vi.spyOn(mediaDevicesManager, 'isSupported').mockReturnValue(true)
		vi.spyOn(mediaDevicesManager, 'enableDeviceEvents').mockImplementation(() => {})
		vi.spyOn(mediaDevicesManager, 'disableDeviceEvents').mockImplementation(() => {})
		vi.spyOn(mediaDevicesManager, 'getUserMedia').mockRejectedValue(new DOMException('Permission dismissed', 'NotAllowedError'))
		mediaDevicesManager.attributes.audioInputId = ''
		mediaDevicesManager.attributes.videoInputId = ''

		scope = effectScope()
	})

	afterEach(() => {
		scope.stop()
		vi.unstubAllGlobals()
		vi.restoreAllMocks()
	})

	/**
	 * Simulate a permission granted in the browser settings
	 *
	 * @param {string} name permission name
	 */
	async function grantPermission(name) {
		permissions[name].state = 'granted'
		permissions[name].onchange?.()
		await flushPromises()
	}

	test('requests both devices with a single prompt', async () => {
		const audioTrack = { kind: 'audio', stop: vi.fn(), getSettings: () => ({ deviceId: '' }) }
		const videoTrack = { kind: 'video', stop: vi.fn(), getSettings: () => ({ deviceId: '' }) }
		vi.stubGlobal('MediaStream', class {
			constructor(tracks) {
				this.getTracks = () => tracks
				this.getAudioTracks = () => tracks.filter((track) => track.kind === 'audio')
				this.getVideoTracks = () => tracks.filter((track) => track.kind === 'video')
			}
		})
		mediaDevicesManager.getUserMedia.mockResolvedValue(new MediaStream([audioTrack, videoTrack]))
		const devices = scope.run(() => useDevices())
		devices.subscribeToDevices()
		await flushPromises()

		expect(mediaDevicesManager.getUserMedia).toHaveBeenCalledExactlyOnceWith({ audio: true, video: true })
		expect(devices.audioStream.value.getTracks()).toEqual([audioTrack])
		expect(devices.videoStream.value.getTracks()).toEqual([videoTrack])
		devices.unsubscribeFromDevices()
	})

	test('does not prompt again if the single prompt is not allowed', async () => {
		const devices = scope.run(() => useDevices())
		devices.subscribeToDevices()
		await flushPromises()

		expect(mediaDevicesManager.getUserMedia).toHaveBeenCalledTimes(1)
		expect(devices.audioStreamError.value.name).toBe('NotAllowedError')
		expect(devices.videoStreamError.value.name).toBe('NotAllowedError')
		devices.unsubscribeFromDevices()
	})

	test('requests devices separately if they are not available together', async () => {
		mediaDevicesManager.getUserMedia.mockRejectedValue(new DOMException('Requested device not found', 'NotFoundError'))
		const devices = scope.run(() => useDevices())
		devices.subscribeToDevices()
		await flushPromises()

		expect(mediaDevicesManager.getUserMedia.mock.calls).toEqual([[{ audio: true, video: true }], [{ audio: true }], [{ video: true }]])
		devices.unsubscribeFromDevices()
	})

	test('requests devices separately if one of them is already granted', async () => {
		permissions.camera.state = 'granted'
		const devices = scope.run(() => useDevices())
		devices.subscribeToDevices()
		await flushPromises()

		expect(mediaDevicesManager.getUserMedia.mock.calls).toEqual([[{ audio: true }], [{ video: true }]])
		devices.unsubscribeFromDevices()
	})

	test('requests only the failed device again once its permission is granted', async () => {
		const devices = scope.run(() => useDevices())
		devices.subscribeToDevices()
		await flushPromises()
		mediaDevicesManager.getUserMedia.mockClear()

		await grantPermission('microphone')

		expect(devices.microphonePermission.value).toBe('granted')
		expect(mediaDevicesManager.getUserMedia).toHaveBeenCalledExactlyOnceWith({ audio: true })
		devices.unsubscribeFromDevices()
	})

	test('does not request a device when nothing is subscribed to devices', async () => {
		const devices = scope.run(() => useDevices())
		devices.subscribeToDevices()
		await flushPromises()
		devices.unsubscribeFromDevices()
		mediaDevicesManager.getUserMedia.mockClear()

		await grantPermission('microphone')

		expect(mediaDevicesManager.getUserMedia).not.toHaveBeenCalled()
	})

	test('stops listening to permission changes once disposed', async () => {
		scope.run(() => useDevices())
		await flushPromises()
		expect(permissions.microphone.onchange).not.toBeNull()

		scope.stop()

		expect(permissions.microphone.onchange).toBeNull()
		expect(permissions.camera.onchange).toBeNull()
	})
})
