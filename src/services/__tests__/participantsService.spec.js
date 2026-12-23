/*!
 * SPDX-FileCopyrightText: 2026 Nextcloud GmbH and Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

import { afterEach, beforeEach, describe, expect, it, vi } from 'vitest'
import { leaveConversationSync } from '../participantsService.js'

describe('participantsService', () => {
	describe('leaveConversationSync', () => {
		beforeEach(() => {
			// Never resolves, like on a page which is being closed
			vi.stubGlobal('cookieStore', { get: vi.fn(() => new Promise(() => {})) })
		})

		afterEach(() => {
			vi.unstubAllGlobals()
			vi.restoreAllMocks()
		})

		it('sends the request without reading the XSRF cookie', async () => {
			const open = vi.spyOn(XMLHttpRequest.prototype, 'open')
			const send = vi.spyOn(XMLHttpRequest.prototype, 'send').mockImplementation(() => {})
			const readCookie = vi.spyOn(document, 'cookie', 'get')

			leaveConversationSync('XXTOKENXX')
			await new Promise((resolve) => setTimeout(resolve))

			expect(open).toHaveBeenCalledWith('DELETE', expect.stringContaining('/room/XXTOKENXX/participants/active'), true)
			expect(send).toHaveBeenCalledTimes(1)
			expect(window.cookieStore.get).not.toHaveBeenCalled()
			expect(readCookie).not.toHaveBeenCalled()
		})
	})
})
