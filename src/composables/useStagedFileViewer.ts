/*!
 * SPDX-FileCopyrightText: 2026 Nextcloud GmbH and Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

import type { ViewerSaveDetail } from '@nextcloud/viewer'

import { showError } from '@nextcloud/dialogs'
import { File, Permission } from '@nextcloud/files'
import { t } from '@nextcloud/l10n'
import { canView, getViewer } from '@nextcloud/viewer'
import { useCallViewStore } from '../stores/callView.ts'
import { useUploadStore } from '../stores/upload.ts'
import { useIsInCall } from './useIsInCall.js'

// Formats the Viewer edits and saves back in the same format
const EDITABLE_IMAGE_TYPES = ['image/jpeg', 'image/png', 'image/webp']

/**
 * Build a Viewer node for a file staged in the upload editor
 *
 * @param file staged file
 * @param source object URL of the file
 * @param referenceId reference id of the temporary message
 */
function createStagedNode(file: globalThis.File, source: string, referenceId?: string): File {
	return new File({
		source,
		root: '/',
		owner: null,
		displayname: file.name,
		mime: file.type || 'application/octet-stream',
		size: file.size,
		// The Viewer edits an image it may update, and hands the result back
		// with a 'save' event, as it has nowhere to write a blob: source
		permissions: EDITABLE_IMAGE_TYPES.includes(file.type) ? Permission.READ | Permission.UPDATE : Permission.READ,
		attributes: { referenceId },
	})
}

/**
 * Check if the Viewer can show a staged file
 *
 * @param file staged file
 */
export function canViewStagedFile(file: globalThis.File): boolean {
	try {
		// canView() reads only the type and the permissions, not the source
		return canView(createStagedNode(file, 'blob:' + window.location.origin + '/'))
	} catch (error) {
		console.error('Failed to build a Viewer object', error)
		return false
	}
}

/**
 * Composable to show the files staged in the upload editor in the Viewer
 */
export function useStagedFileViewer() {
	const isInCall = useIsInCall()
	const callViewStore = useCallViewStore()
	const uploadStore = useUploadStore()

	/**
	 * Stage the image edited in the Viewer for upload instead of the original
	 *
	 * @param event the save event of the Viewer
	 */
	function onSave(event: CustomEvent<ViewerSaveDetail>) {
		const { file, blob } = event.detail
		const referenceId = file.attributes.referenceId as string | undefined
		if (!referenceId) {
			return
		}
		const editedFile = new globalThis.File([blob], file.displayname, { type: blob.type, lastModified: Date.now() })
		event.detail.waitUntil(Promise.resolve().then(() => uploadStore.replaceStagedFile(referenceId, editedFile)))
	}

	/**
	 * Open the staged files of an upload in the Viewer
	 *
	 * @param uploadId upload id
	 * @param referenceId reference id of the file to show first
	 */
	async function openStagedFileViewer(uploadId: string, referenceId: string) {
		const createdUrls: string[] = []
		const nodes = uploadStore.getInitialisedUploads(uploadId)
			.filter(([, { file }]) => canViewStagedFile(file))
			.map(([, { file, temporaryMessage }]) => {
				let url = uploadStore.getLocalUrl(temporaryMessage.referenceId)
				if (!url) {
					url = URL.createObjectURL(file)
					createdUrls.push(url)
				}
				return createStagedNode(file, url, temporaryMessage.referenceId)
			})
		const releaseUrls = () => createdUrls.forEach((url) => URL.revokeObjectURL(url))

		const node = nodes.find((node) => node.attributes.referenceId === referenceId)
		if (!node) {
			releaseUrls()
			return
		}

		if (isInCall.value) {
			callViewStore.setIsViewerOverlay(true)
		}

		try {
			const session = await getViewer().open(nodes, node, { enableSidebar: false, canLoop: false })
			session.addEventListener('close', () => {
				releaseUrls()
				callViewStore.setIsViewerOverlay(false)
			})
			session.addEventListener('save', onSave)
		} catch (error) {
			console.error('Failed to open the Viewer', error)
			releaseUrls()
			callViewStore.setIsViewerOverlay(false)
			showError(t('spreed', 'Error while opening file'))
		}
	}

	return {
		openStagedFileViewer,
	}
}
