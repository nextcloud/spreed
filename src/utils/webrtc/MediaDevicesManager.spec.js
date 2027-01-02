/*!
 * SPDX-FileCopyrightText: 2026 Nextcloud GmbH and Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

import { afterEach, beforeEach, describe, expect, test, vi } from 'vitest'
import MediaDevicesManager from './MediaDevicesManager.js'

describe('MediaDevicesManager', () => {
	const enumerateDevices = vi.fn()
	const getUserMedia = vi.fn()

	beforeEach(() => {
		vi.spyOn(console, 'error').mockImplementation(() => {})
		vi.stubGlobal('navigator', {
			mediaDevices: {
				enumerateDevices,
				getUserMedia,
				addEventListener: vi.fn(),
				removeEventListener: vi.fn(),
			},
		})
		getUserMedia.mockReset()
	})

	afterEach(() => {
		vi.unstubAllGlobals()
		vi.restoreAllMocks()
	})

	test('does not repeat a failed request made while devices are being enumerated', async () => {
		enumerateDevices.mockResolvedValue([])
		const error = new DOMException('Permission dismissed', 'NotAllowedError')
		getUserMedia.mockRejectedValue(error)
		const mediaDevicesManager = new MediaDevicesManager()
		mediaDevicesManager.enableDeviceEvents()

		await expect(mediaDevicesManager.getUserMedia({ audio: true })).rejects.toBe(error)

		expect(getUserMedia).toHaveBeenCalledTimes(1)
	})

	test('requests media even if devices can not be enumerated', async () => {
		enumerateDevices.mockRejectedValue(new Error('failed'))
		const stream = { getTracks: () => [], getAudioTracks: () => [], getVideoTracks: () => [] }
		getUserMedia.mockResolvedValue(stream)
		const mediaDevicesManager = new MediaDevicesManager()
		mediaDevicesManager.enableDeviceEvents()

		await expect(mediaDevicesManager.getUserMedia({ audio: true })).resolves.toBe(stream)

		expect(getUserMedia).toHaveBeenCalledTimes(1)
	})
})
