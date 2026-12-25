/*!
 * SPDX-FileCopyrightText: 2020 Nextcloud GmbH and Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

import { getRequestToken } from '@nextcloud/auth'
import { dirname } from '@nextcloud/paths'
import { generateRemoteUrl } from '@nextcloud/router'
import { createClient } from 'webdav'

// init webdav client on default dav endpoint
/**
 *
 */
export function getDavClient() {
	return createClient(
		generateRemoteUrl('dav'),
		{ headers: { requesttoken: getRequestToken() || '' } },
	)
}

/**
 * Create a folder in the user's files, including missing parents
 *
 * @param userRoot DAV path of the user's files (e.g. "/files/alice")
 * @param path Folder path relative to userRoot (e.g. "/Talk")
 */
export async function ensureFolderExists(userRoot: string, path: string) {
	const client = getDavClient()
	const absolutePath = userRoot + path
	if (await client.exists(absolutePath)) {
		return
	}

	// Custom check in direction "child -> parent", less requests for Talk use cases
	// webdav option `{ recursive: true }` does a mandatory check of every level from the DAV root
	const parent = dirname(path)
	if (parent !== '/' && parent !== path) {
		await ensureFolderExists(userRoot, parent)
	}
	try {
		await client.createDirectory(absolutePath)
	} catch (error) {
		// Created in the meantime (e.g. in another tab): MKCOL then fails, but the folder exists
		if (!await client.exists(absolutePath)) {
			throw error
		}
	}
}
