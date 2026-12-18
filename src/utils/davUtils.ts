/*!
 * SPDX-FileCopyrightText: 2024 Nextcloud GmbH and Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

import { getCurrentUser } from '@nextcloud/auth'
import { defaultRemoteURL } from '@nextcloud/files/dav'
import { encodePath } from '@nextcloud/paths'
import { generateOcsUrl, generateUrl, getBaseUrl } from '@nextcloud/router'

/**
 * Generate a WebDAV url to a user files
 *
 * @param filepath - The path to the user's file, e.g., Talk/20240101-000102.png
 * @param userid - The user id, e.g., 'admin'. Defaults to the current user id
 * @return The WebDAV URL to the file, e.g., https://nextcloud.ltd/remote.php/dav/files/admin/Talk/20240101-000102.png
 */
export function generateUserFileUrl(filepath: string, userid: string | undefined = getCurrentUser()?.uid) {
	if (!userid) {
		throw new TypeError('Cannot generate /files/<user>/ URL without a user')
	}
	return defaultRemoteURL + '/files/' + encodeURI(userid) + '/' + encodeURI(filepath)
}

/**
 * Generate a WebDAV url to a user folder (to download as a ZIP archive).
 * Mirrors Files app behaviour (appends trailing slash and `accept=zip` to the DAV URL).
 *
 * @param filepath - The path to the user's folder, e.g., Talk/Media
 * @param userid - The user id, e.g., 'admin'. Defaults to the current user id
 * @return The WebDAV URL to download the folder as ZIP, e.g., https://nextcloud.ltd/remote.php/dav/files/admin/Talk/Media/?accept=zip
 */
export function generateUserFolderUrl(filepath: string, userid: string | undefined = getCurrentUser()?.uid) {
	const url = new URL(generateUserFileUrl(filepath, userid))
	url.searchParams.append('accept', 'zip')
	if (!url.pathname.endsWith('/')) {
		url.pathname = `${url.pathname}/`
	}
	return url.href
}

const FEDERATION_AUTH_PARAMETER = 'talkFederationAuth'

/**
 * Parse a public share link
 * Links of federated conversations point to the host server and carry an authentication parameter
 *
 * @param shareLink - The public share link, e.g., https://nextcloud.ltd/s/CBeNTiJz5JeT2CH?path=/Media
 */
function parsePublicShareLink(shareLink: string) {
	const url = new URL(shareLink)
	const token = url.pathname.split('/').filter(Boolean).at(-1)!
	const federationAuth = url.searchParams.get(FEDERATION_AUTH_PARAMETER)
	const baseUrl = federationAuth
		? url.origin + url.pathname.slice(0, url.pathname.lastIndexOf('/s/')).replace(/\/index\.php$/, '')
		: undefined
	return { token, federationAuth, baseUrl }
}

/**
 * Whether the link is a public share link of a federated conversation
 *
 * @param shareLink - The public share link
 */
export function isFederatedShareLink(shareLink: string | undefined): boolean {
	return !!shareLink && new URL(shareLink).searchParams.has(FEDERATION_AUTH_PARAMETER)
}

/**
 * Generate the link that opens a file of a federated share in the file viewer of the host server
 *
 * @param shareLink - The public share link of the federated file, with the auth parameter
 * @param fileId - The file ID on the host server
 * @param path - The file path relative to the share, e.g., /Media/photo.jpg
 */
export function generateFederatedFileViewerUrl(shareLink: string, fileId: string | number, path: string = ''): string {
	const url = new URL(shareLink)
	url.pathname = url.pathname.replace(/\/$/, '') + '/' + fileId
	url.searchParams.set('dir', path.substring(0, path.lastIndexOf('/')) || '/')
	url.searchParams.set('openfile', 'true')
	return url.href
}

/**
 * Generate a public WebDAV download link for a public share
 *
 * @param shareLink - The public share link, e.g., https://nextcloud.ltd/s/CBeNTiJz5JeT2CH?path=/Media
 * @param path - The file path, only used when starting with a slash (relative to a folder share), e.g., /Media/photo.jpg
 * @return The download link, e.g., https://nextcloud.ltd/public.php/dav/files/CBeNTiJz5JeT2CH/Media/photo.jpg
 */
export function generatePublicShareDownloadUrl(shareLink: string, path: string = '') {
	const { token, federationAuth, baseUrl } = parsePublicShareLink(shareLink)
	const url = generatePublicShareFileUrl(token, path, baseUrl)
	return federationAuth ? url + '?' + FEDERATION_AUTH_PARAMETER + '=' + encodeURIComponent(federationAuth) : url
}

/**
 * Generate a public WebDAV url to a file of a public share
 *
 * @param token - The share token, e.g., CBeNTiJz5JeT2CH
 * @param path - The file path, only used when starting with a slash (relative to a folder share), e.g., /Media/photo.jpg
 * @param baseUrl - The server base URL, defaults to the current server
 * @return The WebDAV URL, e.g., https://nextcloud.ltd/public.php/dav/files/CBeNTiJz5JeT2CH/Media/photo.jpg
 */
export function generatePublicShareFileUrl(token: string, path: string = '', baseUrl: string = getBaseUrl()) {
	return baseUrl + '/public.php/dav/files/' + token + (path.startsWith('/') ? encodePath(path) : '')
}

/**
 * Generate a preview link for a file of the current user
 *
 * @param fileId - The file id, e.g., 123
 * @param size - The preview size, both -1 for the largest preview
 * @param size.x - The preview width, -1 to keep the aspect ratio
 * @param size.y - The preview height, -1 to keep the aspect ratio
 * @param size.etag - The file etag, changes the URL when the file changes
 * @return The preview link, e.g., https://nextcloud.ltd/index.php/core/preview?fileId=123&x=-1&y=384&a=true&etag=abc
 */
export function generatePreviewUrl(fileId: string | number, { x, y, etag }: { x: number, y: number, etag?: string }) {
	return generateUrl('/core/preview?fileId={fileId}&x={x}&y={y}&a=true' + (etag ? '&etag={etag}' : ''), {
		fileId,
		x,
		y,
		etag,
	})
}

/**
 * Generate a preview link for a file in a public share
 *
 * @param shareLink - The public share link, e.g., https://nextcloud.ltd/s/CBeNTiJz5JeT2CH?path=/Media
 * @param path - The file path, only used when starting with a slash (relative to a folder share), e.g., /Media/photo.jpg
 * @param size - The preview size, both -1 for the largest preview
 * @param size.x - The preview width, -1 to keep the aspect ratio
 * @param size.y - The preview height, -1 to keep the aspect ratio
 * @param size.etag - The file etag, changes the URL when the file changes
 * @return The preview link, e.g., https://nextcloud.ltd/index.php/apps/files_sharing/publicpreview/CBeNTiJz5JeT2CH?file=%2FMedia%2Fphoto.jpg&x=-1&y=384&a=true&etag=abc
 */
export function generatePublicSharePreviewUrl(shareLink: string, path: string, { x, y, etag }: { x: number, y: number, etag?: string }) {
	const { token, federationAuth, baseUrl } = parsePublicShareLink(shareLink)
	const url = generateUrl('/apps/files_sharing/publicpreview/{token}?file={file}&x={x}&y={y}&a=true' + (etag ? '&etag={etag}' : ''), {
		token,
		file: path.startsWith('/') ? path : '',
		x,
		y,
		etag,
	}, baseUrl ? { baseURL: baseUrl } : undefined)
	return federationAuth ? url + '&' + FEDERATION_AUTH_PARAMETER + '=' + encodeURIComponent(federationAuth) : url
}

/**
 * Generate a preview link for the file of a chat message
 * Used in federated conversations, where the own server proxies the preview from the host
 *
 * @param token - The conversation token
 * @param messageId - The message id
 * @param size - The preview size, both -1 for the largest preview
 * @param size.x - The preview width, -1 to keep the aspect ratio
 * @param size.y - The preview height, -1 to keep the aspect ratio
 */
export function generateMessageFilePreviewUrl(token: string, messageId: string | number, { x, y }: { x: number, y: number }) {
	return generateOcsUrl('/apps/spreed/api/v1/chat/{token}/{messageId}/file/preview?x={x}&y={y}', { token, messageId, x, y })
}

/**
 * Generate a content link for the media file of a chat message
 * Used in federated conversations, where the own server proxies the file from the host
 *
 * @param token - The conversation token
 * @param messageId - The message id
 */
export function generateMessageFileContentUrl(token: string, messageId: string | number) {
	return generateOcsUrl('/apps/spreed/api/v1/chat/{token}/{messageId}/file/content', { token, messageId })
}
