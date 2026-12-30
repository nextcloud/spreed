/*!
 * SPDX-FileCopyrightText: 2019 Nextcloud GmbH and Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

import type {
	ChatMessage,
	createFileFromTemplateParams,
	TemplateFile,
	UploadEntry,
	UploadFile,
} from '../types/index.ts'
import type { TempChatMessageWithFile } from '../utils/prepareTemporaryMessage.ts'
import type { PROPFINDException } from '../utils/propfindErrorParse.ts'

import { showError } from '@nextcloud/dialogs'
import { t } from '@nextcloud/l10n'
import { getUploader } from '@nextcloud/upload'
import { defineStore } from 'pinia'
import { v4 as uuidv4 } from 'uuid'
import { reactive, ref } from 'vue'
import { useStore } from 'vuex'
import { useTemporaryMessage } from '../composables/useTemporaryMessage.ts'
import { MESSAGE, SHARED_ITEM } from '../constants.ts'
import BrowserStorage from '../services/BrowserStorage.js'
import { getTalkConfig } from '../services/CapabilitiesManager.ts'
import { ensureFolderExists, getDavClient } from '../services/DavClient.ts'
import { EventBus } from '../services/EventBus.ts'
import {
	createNewFile,
	postAttachment,
	probeAttachmentFolder,
	shareFile as shareFileApi,
	uploadToLink,
} from '../services/filesSharingServices.ts'
import { isAxiosErrorResponse } from '../types/guards.ts'
import {
	findUniquePath,
	getFileExtension,
	getFileNamePrompt,
	hasDuplicateUploadNames,
	separateDuplicateUploads,
} from '../utils/fileUpload.ts'
import { compressImage, supportImageCompression } from '../utils/imageCompression.ts'
import { parseUploadError } from '../utils/propfindErrorParse.ts'
import { useActorStore } from './actor.ts'
import { useChatExtrasStore } from './chatExtras.ts'
import { useSettingsStore } from './settings.ts'

type UploadsState = {
	[uploadId: string]: {
		token: string
		draftFolderPath?: string | null
		uploadLink?: { uploadToken: string, uploadPassword: string, fileNames: string[] } | null
		allowUpdate?: boolean
		files: {
			[index: string]: UploadFile
		}
	}
}

type UploadFilesPayload = {
	token: string
	uploadId: string
	caption?: string
	options: Pick<ChatMessage, | 'threadId' | 'threadTitle' | 'silent' | 'parent'> | null
	allowUpdate?: boolean
	compressImages?: boolean
}

type PerformSharePayload = {
	token: string
	path: string
	index?: string
	uploadId?: string
	id?: number
	referenceId?: string
	talkMetaData?: string
	fileName?: string
	allowUpdate?: boolean
}

/**
 * Get the share permission choice: browser storage, then admin config, then view-only
 */
function getAllowEdit(): boolean {
	const storedValue = BrowserStorage.getItem('allowEdit')
	if (storedValue !== null) {
		return storedValue === 'true'
	}
	return getTalkConfig('local', 'attachments', 'default-allow-edit') ?? false
}

/**
 * Get the image quality choice: browser storage, then admin config, then standard quality
 */
function getOriginalQuality(): boolean {
	const storedValue = BrowserStorage.getItem('originalQuality')
	if (storedValue !== null) {
		return storedValue === 'true'
	}
	return getTalkConfig('local', 'attachments', 'default-original-quality') ?? false
}

export const useUploadStore = defineStore('upload', () => {
	const actorStore = useActorStore()
	const chatExtrasStore = useChatExtrasStore()
	const settingsStore = useSettingsStore()
	const vuexStore = useStore()

	const { createTemporaryMessage } = useTemporaryMessage()

	const uploads = reactive<UploadsState>({})
	const currentUploadId = ref<string | undefined>(undefined)
	const localUrls = reactive<Record<string, string>>({})
	const compressionJobs: Record<string, Promise<File | null> | undefined> = {}
	const compressedFileSizes = reactive<Record<string, number>>({})

	/**
	 * The user's choices for uploads, kept in browser storage across uploads
	 */
	const allowEdit = ref(getAllowEdit())
	const originalQuality = ref(getOriginalQuality())

	/**
	 * Update the share permission choice and keep it in storage
	 *
	 * @param value new 'allowEdit' value
	 */
	function updateAllowEdit(value: boolean) {
		allowEdit.value = value
		BrowserStorage.setItem('allowEdit', value.toString())
	}

	/**
	 * Update the image quality choice and keep it in storage
	 *
	 * @param value new 'originalQuality' value
	 */
	function updateOriginalQuality(value: boolean) {
		originalQuality.value = value
		BrowserStorage.setItem('originalQuality', value.toString())
	}

	/**
	 * Closes the current upload
	 */
	function resetCurrentUpload() {
		currentUploadId.value = undefined
	}

	/**
	 * Returns an array of uploads for a given upload id
	 *
	 * @param uploadId unique identifier
	 */
	function getUploadsArray(uploadId: string): UploadEntry[] {
		if (uploads[uploadId]) {
			return Object.entries(uploads[uploadId].files)
		} else {
			return []
		}
	}

	/**
	 * Returns all the files that are initialised for a given upload id
	 *
	 * @param uploadId unique identifier
	 */
	function getInitialisedUploads(uploadId: string): UploadEntry[] {
		return getUploadsArray(uploadId)
			.filter(([_index, uploadedFile]) => uploadedFile.status === 'initialised')
	}

	/**
	 * Returns all the files that are pending upload for a given upload id
	 *
	 * @param uploadId unique identifier
	 */
	function getPendingUploads(uploadId: string): UploadEntry[] {
		return getUploadsArray(uploadId)
			.filter(([_index, uploadedFile]) => uploadedFile.status === 'pendingUpload')
	}

	/**
	 * Returns all the files that are failed to upload for a given upload id
	 *
	 * @param uploadId unique identifier
	 */
	function getFailedUploads(uploadId: string): UploadEntry[] {
		return getUploadsArray(uploadId)
			.filter(([_index, uploadedFile]) => uploadedFile.status === 'failedUpload')
	}

	/**
	 * Returns all the files that are currently uploading for a given upload id
	 *
	 * @param uploadId unique identifier
	 */
	function getUploadingFiles(uploadId: string): UploadEntry[] {
		return getUploadsArray(uploadId)
			.filter(([_index, uploadedFile]) => uploadedFile.status === 'uploading')
	}

	/**
	 * Returns all the files that have been successfully uploaded for a given upload id
	 *
	 * @param uploadId unique identifier
	 */
	function getShareableFiles(uploadId: string): UploadEntry[] {
		return getUploadsArray(uploadId)
			.filter(([_index, uploadedFile]) => uploadedFile.status === 'successUpload')
	}

	/**
	 * Returns the local URL of uploaded image
	 *
	 * @param referenceId the temporary message's reference id
	 */
	function getLocalUrl(referenceId: string): string | undefined {
		return localUrls[referenceId]
	}

	/**
	 * Returns a specific upload file
	 *
	 * @param uploadId unique identifier
	 * @param index
	 */
	function getUploadFile(uploadId: string, index: number): UploadFile | undefined {
		return uploads[uploadId]?.files[index]
	}

	/**
	 * Adds a "file to be shared" to the store
	 *
	 * @param payload wrapping object
	 * @param payload.file the file to be uploaded
	 * @param payload.temporaryMessage the temporary message associated to the file
	 * @param payload.localUrl the local URL of the file (for image previews)
	 * @param payload.token the conversation token
	 */
	function addFileToBeUploaded({ file, temporaryMessage, localUrl, token }: { file: File, temporaryMessage: TempChatMessageWithFile, localUrl?: string, token: string }) {
		const uploadId = temporaryMessage.messageParameters.file.uploadId
		const index = temporaryMessage.messageParameters.file.index
		// Create upload id if not present
		if (!uploads[uploadId]) {
			uploads[uploadId] = {
				token,
				files: {},
			}
		}
		uploads[uploadId].files[index] = {
			file,
			status: 'initialised',
			totalSize: file.size,
			temporaryMessage,
		}
		if (localUrl) {
			localUrls[temporaryMessage.referenceId] = localUrl
		}
		if (supportImageCompression(file.type) && file.size > 0) {
			void initCompressImage(temporaryMessage.referenceId, file)
		}
	}

	/**
	 * Marks a given file as initialized (for retry)
	 *
	 * @param payload wrapping object
	 * @param payload.uploadId unique identifier
	 * @param payload.index file index
	 */
	function markFileAsInitializedUpload({ uploadId, index }: { uploadId: string, index: string }) {
		uploads[uploadId].files[index].status = 'initialised'
	}

	/**
	 * Marks a given file as ready to be uploaded (after PROPFIND)
	 *
	 * @param payload wrapping object
	 * @param payload.uploadId unique identifier
	 * @param payload.index file index
	 * @param payload.sharePath the unique path where to upload the file
	 */
	function markFileAsPendingUpload({ uploadId, index, sharePath }: { uploadId: string, index: string, sharePath: string }) {
		uploads[uploadId].files[index].status = 'pendingUpload'
		uploads[uploadId].files[index].sharePath = sharePath
	}

	/**
	 * Marks a given file as failed upload
	 *
	 * @param payload wrapping object
	 * @param payload.uploadId unique identifier
	 * @param payload.index file index
	 */
	function markFileAsFailedUpload({ uploadId, index }: { uploadId: string, index: string }) {
		uploads[uploadId].files[index].status = 'failedUpload'
	}

	/**
	 * Marks a given file as uploaded
	 *
	 * @param payload wrapping object
	 * @param payload.uploadId unique identifier
	 * @param payload.index file index
	 */
	function markFileAsSuccessUpload({ uploadId, index }: { uploadId: string, index: string }) {
		uploads[uploadId].files[index].status = 'successUpload'
	}

	/**
	 * Marks a given file as uploading
	 *
	 * @param payload wrapping object
	 * @param payload.uploadId unique identifier
	 * @param payload.index file index
	 */
	function markFileAsUploading({ uploadId, index }: { uploadId: string, index: string }) {
		uploads[uploadId].files[index].status = 'uploading'
	}

	/**
	 * Marks a given file as sharing
	 *
	 * @param payload wrapping object
	 * @param payload.uploadId unique identifier
	 * @param payload.index file index
	 */
	function markFileAsSharing({ uploadId, index }: { uploadId: string, index: string }) {
		if (uploads[uploadId].files[index].status !== 'successUpload') {
			throw new Error('Item is already being shared')
		}
		uploads[uploadId].files[index].status = 'sharing'
	}

	/**
	 * Marks a given file as shared
	 *
	 * @param payload wrapping object
	 * @param payload.uploadId unique identifier
	 * @param payload.index file index
	 */
	function markFileAsShared({ uploadId, index }: { uploadId: string, index: string }) {
		uploads[uploadId].files[index].status = 'shared'
	}

	/**
	 * Removes a file from the current selection
	 *
	 * @param temporaryMessageId message id of the temporary message associated to the file
	 */
	function removeFileFromSelection(temporaryMessageId: number) {
		const uploadId = currentUploadId.value!
		for (const index in uploads[uploadId].files) {
			if (uploads[uploadId].files[index].temporaryMessage!.id === temporaryMessageId) {
				dismissCompressImage(uploads[uploadId].files[index].temporaryMessage!.referenceId)
				delete uploads[uploadId].files[index]
			}
		}
	}

	/**
	 * Replaces a staged file with an edited version of it (e.g. from the image editor).
	 * The preview and the eager compression follow the new file
	 *
	 * @param referenceId the temporary message's reference id
	 * @param editedFile the file to upload instead
	 */
	function replaceStagedFile(referenceId: string, editedFile: File) {
		const uploadId = currentUploadId.value
		const entry = uploadId
			? getUploadsArray(uploadId).find(([, uploadedFile]) => uploadedFile.temporaryMessage.referenceId === referenceId)
			: undefined
		if (!uploadId || !entry) {
			return
		}

		const [index, uploadedFile] = entry
		dismissCompressImage(referenceId)
		if (localUrls[referenceId]) {
			URL.revokeObjectURL(localUrls[referenceId])
		}
		const localUrl = URL.createObjectURL(editedFile)
		localUrls[referenceId] = localUrl

		const { messageParameters } = uploadedFile.temporaryMessage
		uploads[uploadId].files[index] = {
			...uploadedFile,
			file: editedFile,
			totalSize: editedFile.size,
			temporaryMessage: {
				...uploadedFile.temporaryMessage,
				messageParameters: {
					...messageParameters,
					file: {
						...messageParameters.file,
						// @ts-expect-error: 'file' does not exist in type RichObjectParameter
						file: editedFile,
						mimetype: editedFile.type,
						localUrl,
					},
				},
			},
		}

		if (supportImageCompression(editedFile.type) && editedFile.size > 0) {
			void initCompressImage(referenceId, editedFile)
		}
	}

	/**
	 * Initialises uploads and shares files to a conversation
	 *
	 * @param payload the wrapping object
	 * @param payload.files the files to be processed
	 * @param payload.token the conversation's token where to share the files
	 * @param payload.threadId the thread id where to share the files
	 * @param payload.uploadId unique identifier
	 * @param payload.rename whether to rename the files (usually after pasting)
	 * @param payload.isVoiceMessage whether the file is a voice recording
	 */
	function initialiseUpload({ uploadId, token, threadId, files, rename = false, isVoiceMessage }: { uploadId: string, token: string, threadId?: number, files: File[], rename?: boolean, isVoiceMessage?: boolean }) {
		// Set last upload id
		currentUploadId.value = uploadId
		const stagedFilesMaxIndex = Math.max(
			0,
			...getUploadsArray(uploadId).map(([index, _uploadedFile]) => Number(index.split('_').pop())),
		)
		for (let i = 0; i < files.length; i++) {
			let file = files[i]

			if (rename) {
				// 'YYYY-MM-DDTHH:mm:ss.sssZ' -> 'YYYYMMDD_HHmmss.ext'
				const newName = new Date(file.lastModified)
					.toISOString().replace('T', '_').replace(/[:-]/g, '').split('.')[0]
					+ getFileExtension(file.name)
				// The name attribute is read-only, so a new File has to be created instead
				file = new File([file], newName, { type: file.type, lastModified: file.lastModified })
			}

			// Get localUrl for allowed image previews and voice messages uploads
			const localUrl = (isVoiceMessage || SHARED_ITEM.MEDIA_ALLOWED_PREVIEW.includes(file.type))
				? URL.createObjectURL(file)
				: undefined

			// Create a unique index for each file (append _1, _2, ... at the end to track file order)
			const index = `temp_${uploadId}_${stagedFilesMaxIndex + 1 + i}`

			// Create temporary message for the file and add it to the message list
			const temporaryMessage = createTemporaryMessage({
				message: '{file}',
				token,
				threadId,
				uploadId,
				index,
				// @ts-expect-error: Type File is not assignable to type
				file,
				localUrl,
				isThread: threadId ? true : undefined,
				messageType: isVoiceMessage ? MESSAGE.TYPE.VOICE_MESSAGE : MESSAGE.TYPE.COMMENT,
			}) as TempChatMessageWithFile
			console.debug('temporarymessage: ', temporaryMessage, 'uploadId', uploadId)
			addFileToBeUploaded({ file, temporaryMessage, localUrl, token })
		}
	}

	/**
	 * Discards an upload
	 *
	 * @param uploadId unique identifier
	 */
	function discardUpload(uploadId: string) {
		if (currentUploadId.value === uploadId) {
			resetCurrentUpload()
		}
		EventBus.emit('upload-discard')

		for (const [_index, uploadedFile] of getUploadsArray(uploadId)) {
			dismissCompressImage(uploadedFile.temporaryMessage.referenceId)
		}

		delete uploads[uploadId]
	}

	/**
	 * Compresses a staged image eagerly, exposing resulting preview size.
	 * The job output is kept, so compressUploadedImage() can reuse it.
	 * Starts a job only once per file, and returns the pending or finished one.
	 *
	 * @param referenceId the temporary message's reference id
	 * @param file the staged file
	 */
	function initCompressImage(referenceId: string, file: File): Promise<File | null> {
		const startedJob = compressionJobs[referenceId]
		if (startedJob) {
			return startedJob
		}
		const newJob = async () => {
			try {
				const compressed = await compressImage(file)
				compressedFileSizes[referenceId] = compressed?.size ?? file.size
				return compressed
			} catch (error) {
				console.error('Failed to compress image, uploading original: ', error)
				return null
			}
		}
		compressionJobs[referenceId] = newJob()
		return compressionJobs[referenceId]
	}

	/**
	 * Drops the job and size preview, release resources
	 *
	 * @param referenceId the temporary message's reference id
	 */
	function dismissCompressImage(referenceId: string) {
		delete compressionJobs[referenceId]
		delete compressedFileSizes[referenceId]
	}

	/**
	 * Re-encodes an initialised image upload in place, replacing the staged file
	 * and its local preview URL.
	 *
	 * Returns the compressed file, or null when the original was kept
	 * (unsupported type, no size gain, or a failed encode). Callers use the
	 * return value to update the temporary message parameters.
	 *
	 * @param uploadId unique identifier
	 * @param index the index of the file within the upload
	 */
	async function compressUploadedImage(uploadId: string, index: string): Promise<File | null> {
		const uploadedFile = uploads[uploadId].files[index]
		const currentFile = uploadedFile.file
		if (!supportImageCompression(currentFile.type) || currentFile.size < 1) {
			return null
		}

		const referenceId = uploadedFile.temporaryMessage.referenceId
		try {
			const compressed = await initCompressImage(referenceId, currentFile)
			if (!compressed) {
				// Compression was not beneficial, the original file is kept
				return null
			}

			uploads[uploadId].files[index].file = compressed
			uploads[uploadId].files[index].totalSize = compressed.size

			if (localUrls[referenceId]) {
				URL.revokeObjectURL(localUrls[referenceId])
			}
			localUrls[referenceId] = URL.createObjectURL(compressed)

			return compressed
		} catch (error) {
			console.error('Failed to compress image, uploading original: ', error)
			return null
		}
	}

	/**
	 * Uploads the files to the root directory of the user
	 *
	 * @param payload the wrapping object
	 * @param payload.token The conversation token
	 * @param payload.uploadId unique identifier
	 * @param payload.caption The text caption to the media
	 * @param payload.options The share options
	 * @param payload.allowUpdate Whether to grant update permissions
	 * @param payload.compressImages Whether to re-encode uploaded images
	 */
	async function uploadFiles({ token, uploadId, caption, options, allowUpdate, compressImages }: UploadFilesPayload) {
		if (currentUploadId.value === uploadId) {
			// The caller has read the user's choices into the payload already
			resetCurrentUpload()
		}

		EventBus.emit('upload-start')

		// Tag previously indexed files and add temporary messages to the MessagesList
		// If caption is provided, attach to the last temporary message
		const initialisedUploads = getInitialisedUploads(uploadId)
		const lastIndex = initialisedUploads.at(-1)![0]

		// Compress all images in parallel first, then build each temporary message in a
		// single pass over the precompressed results, so that the caption, the parent and
		// the final file parameters are applied consistently and the backend receives the
		// final file names (e.g. .webp instead of .png).
		const compressedFiles = compressImages
			? await Promise.all(initialisedUploads.map(([index]) => compressUploadedImage(uploadId, index)))
			: []

		for (const [key, [index, uploadedFile]] of initialisedUploads.entries()) {
			const compressed = compressedFiles[key] ?? null
			dismissCompressImage(uploadedFile.temporaryMessage.referenceId)

			// Store the previously created temporary message
			const message = {
				...uploadedFile.temporaryMessage,
				parent: options?.parent ? options.parent : uploadedFile.temporaryMessage.parent,
				message: index === lastIndex && caption ? caption : '{file}',
				messageParameters: compressed
					? {
							...uploadedFile.temporaryMessage.messageParameters,
							file: {
								...uploadedFile.temporaryMessage.messageParameters.file,
								file: compressed,
								name: compressed.name,
								mimetype: compressed.type,
								localUrl: localUrls[uploadedFile.temporaryMessage.referenceId],
							},
						}
					: uploadedFile.temporaryMessage.messageParameters,
			}
			// FIXME use a single source of truth, only create temp.message at this step
			// Keep the caption and parent in sync between uploadStore and messagesStore
			uploads[uploadId].files[index].temporaryMessage = message
			// Add temporary messages (files) to the messages list
			vuexStore.dispatch('addTemporaryMessage', { token, message })
		}
		// Scroll the message list
		EventBus.emit('scroll-chat-to-bottom', { smooth: true, force: true })

		// With the conversation-subfolders feature enabled,
		// stage uploads inside the backend-provided Draft folder and
		// post them via the dedicated attachment endpoint.  The probe call
		// lazily creates the conversation subfolder hierarchy and the
		// folder-level TYPE_ROOM share server-side.
		if (getTalkConfig(token, 'attachments', 'conversation-subfolders') === true) {
			const initialisedUploads = getInitialisedUploads(uploadId)
			const fileNames = initialisedUploads
				.map(([, uploadedFile]) => uploadedFile.file.name)
			uploads[uploadId].draftFolderPath = null
			uploads[uploadId].uploadLink = null
			try {
				const response = await probeAttachmentFolder({ token, fileNames, allowUpdate })
				const { folder, renames, uploadToken, uploadPassword } = response.data.ocs.data
				uploads[uploadId].draftFolderPath = folder
				uploads[uploadId].uploadLink = uploadToken && uploadPassword
					? { uploadToken, uploadPassword, fileNames: fileNames.map((fileName, index) => renames[index]?.[fileName] ?? fileName) }
					: null
				uploads[uploadId].allowUpdate = allowUpdate

				// Update temporary messages with predicted rename-on-conflict
				// names so the user sees the expected final name while uploading.
				// Uses positional index instead of assigned 'temp_*.*'
				for (const [index, [, uploadedFile]] of initialisedUploads.entries()) {
					const renameEntry = response.data.ocs.data.renames[+index]
					if (!renameEntry) {
						continue
					}
					const originalName = fileNames[+index]
					const predictedName = renameEntry[originalName]
					if (predictedName && predictedName !== originalName) {
						const message = uploadedFile.temporaryMessage
						const updatedMessage = {
							...message,
							messageParameters: {
								...message.messageParameters,
								file: {
									...message.messageParameters.file,
									name: predictedName,
								},
							},
						}
						vuexStore.dispatch('addTemporaryMessage', { token, message: updatedMessage })
					}
				}
			} catch (error) {
				const message = isAxiosErrorResponse(error) && error.response
					? {
							403: t('spreed', 'You are not allowed to upload files in this conversation'),
							429: t('spreed', 'Too many uploads, please try again later'),
							507: t('spreed', 'Storage quota exceeded'),
						}[error.response.status]
					: undefined
				if (message) {
					showError(message)
					for (const [index, uploadedFile] of getInitialisedUploads(uploadId)) {
						markFileAsFailedUpload({ uploadId, index })
						vuexStore.dispatch('markTemporaryMessageAsFailed', { token, id: uploadedFile.temporaryMessage.id, uploadId, reason: 'failed-upload' })
					}
					EventBus.emit('upload-finished')
					return
				}
				console.error('Error while creating conversation attachment folder, falling back to flat upload: ', error)
			}
		}

		await prepareUploadPaths({ token, uploadId })

		await processUpload({ token, uploadId })

		await shareFiles({ token, uploadId, lastIndex, caption, options, allowUpdate })

		EventBus.emit('upload-finished')
	}

	/**
	 * Prepare unique paths to upload for each file.
	 *
	 * For Draft-folder uploads the backend handles rename-on-conflict when
	 * {@link postAttachment} moves the file out of Draft, so we skip the
	 * PROPFIND round-trip and assign a guaranteed-unique temp name
	 * (random UUID plus the original extension, so the server detects the
	 * correct mimetype) inside the Draft folder instead.  The
	 * original file name is passed separately to `postAttachment` so the
	 * backend can name the final file correctly (with ` (1)` / ` (2)`
	 * suffixes if needed).
	 *
	 * For regular attachment-folder uploads the existing PROPFIND uniqueness
	 * logic is kept unchanged.
	 *
	 * @param payload the wrapping object
	 * @param payload.token The conversation token
	 * @param payload.uploadId unique identifier
	 */
	async function prepareUploadPaths({ token, uploadId }: { token: string, uploadId: string }) {
		const draftFolderPath = uploads[uploadId]?.draftFolderPath
		const uploadLink = uploads[uploadId]?.uploadLink
		if (draftFolderPath || uploadLink) {
			// Upload to a random temp name inside the Draft folder, or with the
			// predicted name into the folder of the upload link; the backend
			// resolves the final name (and any conflicts) when postAttachment
			// moves the file out of Draft.
			for (const [position, [index, uploadedFile]] of getInitialisedUploads(uploadId).entries()) {
				// crypto.randomUUID() is not available in insecure context
				const tempName = (crypto.randomUUID ? crypto.randomUUID() : uuidv4()) + getFileExtension(uploadedFile.file.name)
				const sharePath = uploadLink ? uploadLink.fileNames[position]! : '/' + draftFolderPath + '/' + tempName
				markFileAsPendingUpload({ uploadId, index, sharePath })
			}
			return
		}

		// Regular attachment-folder upload: use PROPFIND to find unique paths.
		const userRoot = '/files/' + actorStore.userId
		try {
			await ensureFolderExists(userRoot, settingsStore.attachmentFolder)
		} catch (error) {
			// The folder may exist anyway (e.g. created by a parallel upload); if not, each file upload fails with its own error
			console.error('Error while creating the attachment folder: ', error)
		}

		const client = getDavClient()

		// Store propfind attempts within one action to reduce amount of requests for duplicates
		const knownPaths: Record<string, number> = {}

		const performPropFind = async (uploadEntry: UploadEntry) => {
			const [index, uploadedFile] = uploadEntry
			const fileName = uploadedFile.file.name
			const path = settingsStore.attachmentFolder + '/' + fileName

			try {
				// Check if previous propfind attempt was stored
				const promptPath = getFileNamePrompt(path)
				const knownSuffix = knownPaths[promptPath]
				// Get a unique relative path based on the previous path variable
				const { uniquePath, suffix } = await findUniquePath(client, userRoot, path, knownSuffix)
				knownPaths[promptPath] = suffix
				markFileAsPendingUpload({ uploadId, index, sharePath: uniquePath })
			} catch (exception: unknown) {
				// FIXME add a type guard
				const propfindError = exception as PROPFINDException
				console.error('Error while uploading file "%s": %s', fileName, propfindError.message)
				if ('response' in propfindError) {
					const message = await parseUploadError(propfindError)
					if (message) {
						showError(message)
					} else {
						showError(t('spreed', 'Error while uploading file "{fileName}"', { fileName }))
					}
				}
				// Mark the upload as failed in the store
				markFileAsFailedUpload({ uploadId, index })
				const { id } = uploadedFile.temporaryMessage
				vuexStore.dispatch('markTemporaryMessageAsFailed', { token, id, uploadId, reason: 'failed-upload' })
			}
		}

		const initialisedUploads = getInitialisedUploads(uploadId)
		// Check for duplicate names in the uploads array
		if (hasDuplicateUploadNames(initialisedUploads)) {
			const { uniques, duplicates } = separateDuplicateUploads(initialisedUploads)
			await Promise.all(uniques.map(performPropFind))
			// Search for uniquePath one by one
			for (const duplicate of duplicates) {
				await performPropFind(duplicate)
			}
		} else {
			// All original names are unique, prepare files in parallel
			await Promise.all(initialisedUploads.map(performPropFind))
		}
	}

	/**
	 * Upload all pending files to the server
	 *
	 * @param payload the wrapping object
	 * @param payload.token The conversation token
	 * @param payload.uploadId unique identifier
	 */
	async function processUpload({ token, uploadId }: { token: string, uploadId: string }) {
		const performUpload = async (uploadEntry: UploadEntry) => {
			const [index, uploadedFile] = uploadEntry
			const currentFile = uploadedFile.file
			const fileName = currentFile.name

			try {
				markFileAsUploading({ uploadId, index })
				const uploadLink = uploads[uploadId]?.uploadLink
				if (uploadLink) {
					await uploadToLink({
						uploadToken: uploadLink.uploadToken,
						uploadPassword: uploadLink.uploadPassword,
						fileName: uploadedFile.sharePath!,
						file: currentFile,
						onProgress: (percent) => {
							uploads[uploadId].files[index].uploadProgress = percent
						},
					})
				} else {
					const uploader = getUploader()
					const promise = uploader.upload(uploadedFile.sharePath!, currentFile)
					// The uploader rejects with a plain string, the failed response is only kept on its queue entry
					const upload = uploader.queue.at(-1)
					await promise.catch((error) => {
						throw upload?.response ? { response: upload.response } : error
					})
				}
				markFileAsSuccessUpload({ uploadId, index })
			} catch (exception) {
				let reason = 'failed-upload'
				if (isAxiosErrorResponse(exception) && exception.response) {
					console.error('Error while uploading file "%s": %s', fileName, exception.message)
					if (exception.response.status === 507) {
						reason = 'quota'
						showError(t('spreed', 'Not enough free space to upload file "{fileName}"', { fileName }))
					} else if (exception.response.status === 403) {
						showError(t('spreed', 'You are not allowed to upload file "{fileName}"', { fileName }))
					} else {
						showError(t('spreed', 'Error while uploading file "{fileName}"', { fileName }))
					}
				} else {
					console.error('Error while uploading file "%s": %s', fileName, (exception as Error).message)
					showError(t('spreed', 'Error while uploading file "{fileName}"', { fileName }))
				}

				// Mark the upload as failed in the store
				markFileAsFailedUpload({ uploadId, index })
				const { id } = uploadedFile.temporaryMessage
				vuexStore.dispatch('markTemporaryMessageAsFailed', { token, id, uploadId, reason })
			}
		}

		const pendingUploads = getPendingUploads(uploadId)
		await Promise.all(pendingUploads.map(performUpload))
	}

	/**
	 * Shares the files to the conversation
	 *
	 * @param payload the wrapping object
	 * @param payload.token The conversation token
	 * @param payload.uploadId unique identifier
	 * @param payload.lastIndex The index of last uploaded file
	 * @param payload.caption The text caption to the media
	 * @param payload.options The share options
	 * @param payload.allowUpdate Whether to grant update permissions
	 */
	async function shareFiles({ token, uploadId, lastIndex, caption, options, allowUpdate }: UploadFilesPayload & { lastIndex: string }) {
		const shares = getShareableFiles(uploadId)
		for await (const share of shares) {
			if (!share) {
				continue
			}
			const [index, shareableFile] = share
			const { id, messageType, referenceId } = shareableFile.temporaryMessage || {}

			const talkMetaData = JSON.stringify(Object.assign(
				messageType !== MESSAGE.TYPE.COMMENT ? { messageType } : {},
				caption && index === lastIndex ? { caption } : {},
				options?.silent ? { silent: options.silent } : {},
				options?.threadId ? { threadId: options.threadId } : {},
				options?.threadTitle ? { threadTitle: options.threadTitle } : {},
				options?.parent ? { replyTo: options.parent.id } : {},
			))

			// Persist talkMetaData on the file so retryShareFiles can reuse it
			uploads[uploadId].files[index].talkMetaData = talkMetaData

			const fileName = shareableFile.file.name
			await performShare({ token, path: shareableFile.sharePath!, index, uploadId, id, referenceId, talkMetaData, fileName, allowUpdate })
		}
	}

	/**
	 * Share or post a single file to a conversation.
	 *
	 * When the upload has a draftFolderPath (conversation-subfolder flow) and
	 * a fileName is provided, the file is posted via the Talk attachment
	 * endpoint.  Otherwise it falls back to the classic files_sharing API.
	 *
	 * @param payload the wrapping object
	 * @param payload.token The conversation token
	 * @param payload.path The file path (with leading slash for draft files,
	 *        relative to user root for classic shares)
	 * @param [payload.index] The index of uploaded file
	 * @param [payload.uploadId] unique identifier
	 * @param [payload.id] Id of temporary message
	 * @param [payload.referenceId] A reference id to recognize the message later
	 * @param [payload.talkMetaData] The metadata JSON-encoded object
	 * @param [payload.fileName] Original file name — when present together
	 *        with a stored draftFolderPath, the attachment endpoint is used
	 * @param payload.allowUpdate Whether to grant update permissions
	 */
	async function performShare({ token, path, index, uploadId, id, referenceId, talkMetaData, fileName, allowUpdate }: PerformSharePayload) {
		try {
			if (!uploadId || !index) {
				throw new Error('Missing uploadId or index for sharing file')
			}
			markFileAsSharing({ uploadId, index })

			const draftFolderPath = uploads[uploadId]?.draftFolderPath
			const uploadLink = uploads[uploadId]?.uploadLink
			if ((draftFolderPath || uploadLink) && fileName) {
				// Draft-folder flow: post via the Talk attachment endpoint
				const filePath = path.replace(/^\//, '')
				await postAttachment({ token, filePath, fileName, referenceId: referenceId!, talkMetaData: talkMetaData!, allowUpdate, uploadToken: uploadLink?.uploadToken })
			} else {
				await shareFileApi({ path, shareWith: token, referenceId, talkMetaData })
			}

			markFileAsShared({ uploadId, index })
		} catch (error) {
			console.error('Error while sharing file: ', error)

			if (isAxiosErrorResponse(error) && error.response?.status === 403) {
				showError(t('spreed', 'You are not allowed to share files'))
			} else if (isAxiosErrorResponse(error) && error.response?.data?.ocs?.meta?.message) {
				showError(error.response.data.ocs.meta.message)
			} else {
				showError(t('spreed', 'Error while sharing file'))
			}

			if (uploadId) {
				vuexStore.dispatch('markTemporaryMessageAsFailed', { token, id, uploadId, reason: 'failed-share' })
			}
		}
	}

	/**
	 * Public wrapper — shares a file via the classic files_sharing API.
	 * Used by external callers (NewMessage) that don't
	 * participate in the upload-store lifecycle.
	 *
	 * @param payload
	 * @param payload.token The conversation token
	 * @param payload.path The file path (relative to user root)
	 * @param payload.talkMetaData The metadata JSON-encoded object to attach to the share
	 */
	async function shareFile({ token, path, talkMetaData }: { token: string, path: string, talkMetaData?: string }) {
		await shareFileApi({ path, shareWith: token, talkMetaData })
	}

	/**
	 * Create a file from a template and share it to a conversation.
	 * With conversation subfolders, the file is created in the Draft folder
	 * and moved into the conversation subfolder when it is posted.
	 *
	 * @param payload the wrapping object
	 * @param payload.token The conversation token
	 * @param payload.fileName Name of the new file, with extension
	 * @param [payload.templatePath] Source path of the template file
	 * @param [payload.templateType] Type of the template (e.g 'user')
	 * @return The created file with its final path, to open in the Viewer
	 */
	async function createFileFromTemplate({ token, fileName, templatePath, templateType }: { token: string, fileName: string } & Omit<createFileFromTemplateParams, 'filePath'>): Promise<TemplateFile> {
		if (getTalkConfig(token, 'attachments', 'conversation-subfolders') !== true) {
			await ensureFolderExists('/files/' + actorStore.userId, settingsStore.attachmentFolder)
			const filePath = settingsStore.attachmentFolder + '/' + fileName
			const response = await createNewFile({ filePath, templatePath, templateType })
			await shareFileApi({ path: filePath, shareWith: token })
			return response.data.ocs.data
		}

		// Editable by everyone, regardless of the files_sharing default permissions
		const probeResponse = await probeAttachmentFolder({ token, allowUpdate: true })
		const { folder, targetFolder } = probeResponse.data.ocs.data
		// Random name, so leftovers of aborted attempts in Draft can't block it
		const filePath = folder + '/' + uuidv4() + getFileExtension(fileName)
		const response = await createNewFile({ filePath, templatePath, templateType })
		const postResponse = await postAttachment({ token, filePath, fileName, referenceId: '', allowUpdate: true })
		const finalName = postResponse.data.ocs.data.renames[0]![fileName]!
		// The file was created under its temporary name and moved out of Draft when posted
		return {
			...response.data.ocs.data,
			basename: finalName,
			filename: '/' + targetFolder + '/' + finalName,
		}
	}

	/**
	 * Re-initialize failed uploads and open UploadEditor dialog
	 * Insert caption if was provided
	 *
	 * @param payload payload;
	 * @param payload.token the conversation token;
	 * @param payload.uploadId unique identifier
	 * @param [payload.caption] the message caption;
	 */
	function retryUploadFiles({ token, uploadId, caption }: { token: string, uploadId: string, caption?: string }) {
		getFailedUploads(uploadId).forEach(([index, file]) => {
			vuexStore.dispatch('removeTemporaryMessageFromStore', { token, id: file.temporaryMessage.id })
			markFileAsInitializedUpload({ uploadId, index })
		})

		if (caption) {
			chatExtrasStore.setChatInput({ token, text: caption })
		}

		currentUploadId.value = uploadId
	}

	/**
	 * Retry sharing files that failed at the share/post step.
	 * The files are already uploaded; only the share API call is re-attempted.
	 *
	 * @param payload payload
	 * @param payload.token the conversation token
	 * @param payload.uploadId unique identifier
	 */
	async function retryShareFiles({ token, uploadId }: { token: string, uploadId: string }) {
		if (!uploads[uploadId]) {
			return
		}

		// Find files stuck in 'sharing' status (share was attempted but failed)
		const failedShares = getUploadsArray(uploadId)
			.filter(([, file]) => file.status === 'sharing')

		// User was not asked again via dialog, so keep the initial choice
		const allowUpdate = uploads[uploadId].allowUpdate
		for (const [index, shareableFile] of failedShares) {
			// Reset status so markFileAsSharing (called inside performShare) can proceed
			uploads[uploadId].files[index].status = 'successUpload'

			const { id, referenceId } = shareableFile.temporaryMessage || {}
			const talkMetaData = shareableFile.talkMetaData || '{}'
			const fileName = shareableFile.file.name

			await performShare({ token, path: shareableFile.sharePath!, index, uploadId, id, referenceId, talkMetaData, fileName, allowUpdate })
		}
	}

	return {
		uploads,
		currentUploadId,
		localUrls,
		compressedFileSizes,
		allowEdit,
		originalQuality,

		updateAllowEdit,
		updateOriginalQuality,

		getUploadsArray,
		getInitialisedUploads,
		getPendingUploads,
		getFailedUploads,
		getUploadingFiles,
		getShareableFiles,
		getLocalUrl,
		getUploadFile,

		addFileToBeUploaded,
		markFileAsInitializedUpload,
		markFileAsPendingUpload,
		markFileAsFailedUpload,
		markFileAsSuccessUpload,
		markFileAsUploading,
		markFileAsSharing,
		markFileAsShared,
		removeFileFromSelection,
		replaceStagedFile,

		initialiseUpload,
		discardUpload,
		uploadFiles,
		prepareUploadPaths,
		processUpload,
		shareFiles,
		shareFile,
		createFileFromTemplate,
		retryUploadFiles,
		retryShareFiles,
	}
})
