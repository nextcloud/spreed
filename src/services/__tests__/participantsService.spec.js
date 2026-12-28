/*!
 * SPDX-FileCopyrightText: 2026 Nextcloud GmbH and Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

import axios from '@nextcloud/axios'
import { afterEach, beforeEach, describe, expect, it, vi } from 'vitest'
import { leaveConversationSync } from '../participantsService.js'

describe('participantsService', () => {
	describe('leaveConversationSync', () => {
		const fetchMock = vi.fn(() => Promise.resolve(new Response('{}')))
		let interceptor

		beforeEach(() => {
			vi.stubGlobal('fetch', fetchMock)
			interceptor = axios.interceptors.request.use((config) => {
				config.headers['x-custom'] = 'custom'
				return config
			})
		})

		afterEach(() => {
			axios.interceptors.request.eject(interceptor)
			vi.unstubAllGlobals()
			vi.clearAllMocks()
		})

		it('sends a request which outlives the page, with headers readable by the fetch wrapper in server', async () => {
			leaveConversationSync('XXTOKENXX')
			await vi.waitFor(() => expect(fetchMock).toHaveBeenCalledTimes(1))

			const [url, options] = fetchMock.mock.calls[0]
			expect(url).toContain('/room/XXTOKENXX/participants/active')
			expect(options).toMatchObject({ method: 'DELETE', keepalive: true })
			expect(options.headers).toHaveProperty('requesttoken')
			expect(options.headers).toHaveProperty('x-custom', 'custom')
		})
	})
})
