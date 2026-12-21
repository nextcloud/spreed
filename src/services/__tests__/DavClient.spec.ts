/*!
 * SPDX-FileCopyrightText: 2026 Nextcloud GmbH and Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

import { beforeEach, describe, expect, test, vi } from 'vitest'
import { createClient } from 'webdav'
import { ensureFolderExists } from '../DavClient.ts'

vi.mock('webdav', () => ({
	createClient: vi.fn(),
}))

describe('DavClient', () => {
	describe('ensureFolderExists', () => {
		const client = {
			exists: vi.fn(),
			createDirectory: vi.fn(),
		}

		beforeEach(() => {
			vi.clearAllMocks()
			vi.mocked(createClient).mockReturnValue(client as unknown as ReturnType<typeof createClient>)
		})

		test('checks deepest-first and creates missing parents first', async () => {
			client.exists.mockResolvedValue(false)

			await ensureFolderExists('/files/alice', '/Talk/Backgrounds')

			expect(client.exists.mock.calls).toEqual([['/files/alice/Talk/Backgrounds'], ['/files/alice/Talk']])
			expect(client.createDirectory.mock.calls).toEqual([['/files/alice/Talk'], ['/files/alice/Talk/Backgrounds']])
		})

		test('ignores a failed creation when the folder was created in the meantime', async () => {
			client.exists.mockResolvedValueOnce(false).mockResolvedValueOnce(true)
			client.createDirectory.mockRejectedValueOnce(new Error('Method Not Allowed'))

			await expect(ensureFolderExists('/files/alice', '/Talk')).resolves.toBeUndefined()
		})

		test('throws when the creation fails and the folder is still missing', async () => {
			client.exists.mockResolvedValue(false)
			client.createDirectory.mockRejectedValueOnce(new Error('Forbidden'))

			await expect(ensureFolderExists('/files/alice', '/Talk')).rejects.toThrow('Forbidden')
		})

		test('does not touch an existing folder', async () => {
			client.exists.mockResolvedValue(true)

			await ensureFolderExists('/files/alice', '/Talk')

			expect(client.exists).toHaveBeenCalledTimes(1)
			expect(client.createDirectory).not.toHaveBeenCalled()
		})
	})
})
