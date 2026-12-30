/*!
 * SPDX-FileCopyrightText: 2021 Nextcloud GmbH and Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

import { showError } from '@nextcloud/dialogs'
import { getUploader } from '@nextcloud/upload'
import { createPinia, setActivePinia } from 'pinia'
import { afterEach, beforeEach, describe, expect, test, vi } from 'vitest'
import { ATTENDEE } from '../../constants.ts'
import BrowserStorage from '../../services/BrowserStorage.js'
import { getTalkConfig } from '../../services/CapabilitiesManager.ts'
import { ensureFolderExists, getDavClient } from '../../services/DavClient.ts'
import { createNewFile, postAttachment, probeAttachmentFolder, shareFile } from '../../services/filesSharingServices.ts'
import { generateOCSResponse } from '../../test-helpers.js'
import { findUniquePath } from '../../utils/fileUpload.ts'
import { compressImage } from '../../utils/imageCompression.ts'
import { useActorStore } from '../actor.ts'
import { useSettingsStore } from '../settings.ts'
import { useUploadStore } from '../upload.ts'

// conversationGetter must be defined before vi.mock so the factory can close over it.
// Vitest evaluates the factory lazily (after module-level init), so this works.
const conversationGetter = vi.fn().mockReturnValue(null)
const vuexStoreDispatch = vi.fn()
vi.mock('vuex', () => ({
	useStore: vi.fn(() => ({
		getters: { conversation: conversationGetter },
		dispatch: vuexStoreDispatch,
	})),
}))

vi.mock('../../services/DavClient.ts', () => ({
	ensureFolderExists: vi.fn(),
	getDavClient: vi.fn(),
}))
vi.mock('../../utils/fileUpload.ts', async () => {
	const fileUpload = await vi.importActual('../../utils/fileUpload.ts')
	return {
		...fileUpload,
		findUniquePath: vi.fn(),
	}
})
vi.mock('../../services/filesSharingServices.ts', () => ({
	createNewFile: vi.fn(),
	postAttachment: vi.fn(),
	probeAttachmentFolder: vi.fn(),
	shareFile: vi.fn(),
}))
// Only the re-encoding itself is mocked; it has its own unit test
vi.mock('../../utils/imageCompression.ts', async (importOriginal) => {
	const imageCompression = await importOriginal()
	return {
		...imageCompression,
		compressImage: vi.fn(),
	}
})
vi.mock('../../services/CapabilitiesManager.ts', async (importOriginal) => {
	const actual = await importOriginal()
	return {
		...actual,
		getTalkConfig: vi.fn().mockReturnValue(true),
	}
})

describe('fileUploadStore', () => {
	let actorStore
	let settingsStore
	let uploadStore

	beforeEach(() => {
		BrowserStorage.clear()
		setActivePinia(createPinia())
		actorStore = useActorStore()
		settingsStore = useSettingsStore()
		uploadStore = useUploadStore()

		global.URL.createObjectURL = vi.fn().mockImplementation((file) => 'local-url:' + file.name)

		actorStore.userId = 'current-user'
		actorStore.actorId = 'current-user'
		actorStore.actorType = ATTENDEE.ACTOR_TYPE.USERS
		actorStore.displayName = 'Current User'
		settingsStore.attachmentFolder = '/Talk'
	})

	afterEach(() => {
		vi.clearAllMocks()
	})

	describe('uploading', () => {
		const uploadMock = vi.fn()
		const uploaderQueue = []
		const client = {
			createDirectory: vi.fn().mockResolvedValue(undefined),
			exists: vi.fn(),
		}

		beforeEach(() => {
			getDavClient.mockReturnValue(client)
			uploaderQueue.length = 0
			getUploader.mockReturnValue({ upload: uploadMock, queue: uploaderQueue })
			console.error = vi.fn()
			// Default: ONE_TO_ONE room — no conversation folder used
			conversationGetter.mockReturnValue({ type: 1, displayName: 'Direct message' })
		})

		afterEach(() => {
			vi.clearAllMocks()
		})

		test('initialises upload for given files', () => {
			const files = [
				{
					name: 'pngimage.png',
					type: 'image/png',
					size: 123,
					lastModified: Date.UTC(2021, 3, 27, 15, 30, 0),
				},
				{
					name: 'jpgimage.jpg',
					type: 'image/jpeg',
					size: 456,
					lastModified: Date.UTC(2021, 3, 26, 15, 30, 0),
				},
				{
					name: 'textfile.txt',
					type: 'text/plain',
					size: 111,
					lastModified: Date.UTC(2021, 3, 25, 15, 30, 0),
				},
			]
			const localUrls = ['local-url:pngimage.png', 'local-url:jpgimage.jpg', undefined]

			uploadStore.initialiseUpload({
				uploadId: 'upload-id1',
				token: 'XXTOKENXX',
				files,
			})

			const uploads = uploadStore.getInitialisedUploads('upload-id1')
			expect(uploads).toHaveLength(files.length)

			for (const index in uploads) {
				expect(uploads[index][1].temporaryMessage).toMatchObject({
					message: '{file}',
					token: 'XXTOKENXX',
				})
				expect(uploads[index][1].temporaryMessage.messageParameters.file).toMatchObject({
					type: 'file',
					mimetype: files[index].type,
					id: uploads[index][1].temporaryMessage.id,
					name: files[index].name,
					uploadId: 'upload-id1',
					index: expect.anything(),
					file: files[index],
					localUrl: localUrls[index],
				})
			}
		})

		test('performs silent upload and sharing of single file with caption', async () => {
			const file = {
				name: 'pngimage.png',
				type: 'image/png',
				size: 123,
				lastModified: Date.UTC(2021, 3, 27, 15, 30, 0),
			}

			uploadStore.initialiseUpload({
				uploadId: 'upload-id1',
				token: 'XXTOKENXX',
				files: [file],
			})

			expect(uploadStore.currentUploadId).toBe('upload-id1')

			const uniqueFileName = '/Talk/' + file.name + 'uniq'
			const referenceId = uploadStore.getUploadsArray('upload-id1')[0][1].temporaryMessage.referenceId
			findUniquePath.mockResolvedValueOnce({ uniquePath: uniqueFileName, suffix: 1 })
			uploadMock.mockResolvedValue()
			shareFile.mockResolvedValue()

			await uploadStore.uploadFiles({ token: 'XXTOKENXX', uploadId: 'upload-id1', caption: 'text-caption', options: { silent: true } })

			expect(findUniquePath).toHaveBeenCalledTimes(1)
			expect(findUniquePath).toHaveBeenCalledWith(client, '/files/current-user', '/Talk/' + file.name, undefined)

			expect(uploadMock).toHaveBeenCalledTimes(1)
			expect(uploadMock).toHaveBeenCalledWith(uniqueFileName, file)

			expect(shareFile).toHaveBeenCalledTimes(1)
			expect(shareFile).toHaveBeenCalledWith({
				path: uniqueFileName,
				shareWith: 'XXTOKENXX',
				referenceId,
				talkMetaData: '{"caption":"text-caption","silent":true}',
			})

			expect(vuexStoreDispatch).toHaveBeenCalledWith('addTemporaryMessage', expect.anything())
			expect(uploadStore.currentUploadId).not.toBeDefined()
		})

		test('performs upload and sharing of multiple files with caption', async () => {
			const file1 = {
				name: 'pngimage.png',
				type: 'image/png',
				size: 123,
				lastModified: Date.UTC(2021, 3, 27, 15, 30, 0),
			}
			const file2 = {
				name: 'textfile.txt',
				type: 'text/plain',
				size: 111,
				lastModified: Date.UTC(2021, 3, 25, 15, 30, 0),
			}
			const files = [file1, file2]

			uploadStore.initialiseUpload({
				uploadId: 'upload-id1',
				token: 'XXTOKENXX',
				files,
			})

			expect(uploadStore.currentUploadId).toBe('upload-id1')

			findUniquePath
				.mockResolvedValueOnce({ uniquePath: '/Talk/' + files[0].name + 'uniq', suffix: 1 })
				.mockResolvedValueOnce({ uniquePath: '/Talk/' + files[1].name + 'uniq', suffix: 1 })
			shareFile
				.mockResolvedValueOnce({ data: { ocs: { data: { id: '1' } } } })
				.mockResolvedValueOnce({ data: { ocs: { data: { id: '2' } } } })

			await uploadStore.uploadFiles({ token: 'XXTOKENXX', uploadId: 'upload-id1', caption: 'text-caption', options: { silent: false } })

			expect(findUniquePath).toHaveBeenCalledTimes(2)
			expect(uploadMock).toHaveBeenCalledTimes(2)
			for (const index in files) {
				expect(findUniquePath).toHaveBeenNthCalledWith(+index + 1, client, '/files/current-user', '/Talk/' + files[index].name, undefined)
				expect(uploadMock).toHaveBeenNthCalledWith(+index + 1, `/Talk/${files[index].name}uniq`, files[index])
			}
			const referenceIds = uploadStore.getUploadsArray('upload-id1').map((entry) => entry[1].temporaryMessage.referenceId)

			expect(shareFile).toHaveBeenCalledTimes(2)
			expect(shareFile).toHaveBeenNthCalledWith(1, {
				path: '/Talk/' + files[0].name + 'uniq',
				shareWith: 'XXTOKENXX',
				referenceId: referenceIds[0],
				talkMetaData: '{}',
			})
			expect(shareFile).toHaveBeenNthCalledWith(2, {
				path: '/Talk/' + files[1].name + 'uniq',
				shareWith: 'XXTOKENXX',
				referenceId: referenceIds[1],
				talkMetaData: '{"caption":"text-caption"}',
			})

			expect(vuexStoreDispatch).toHaveBeenNthCalledWith(1, 'addTemporaryMessage', expect.anything())
			expect(vuexStoreDispatch).toHaveBeenNthCalledWith(2, 'addTemporaryMessage', expect.anything())
			expect(uploadStore.currentUploadId).not.toBeDefined()
		})

		test('marks temporary message as failed in case of upload error', async () => {
			const files = [
				{
					name: 'pngimage.png',
					type: 'image/png',
					size: 123,
					lastModified: Date.UTC(2021, 3, 27, 15, 30, 0),
				},
			]

			uploadStore.initialiseUpload({
				uploadId: 'upload-id1',
				token: 'XXTOKENXX',
				files,
			})

			findUniquePath
				.mockResolvedValueOnce({ uniquePath: '/Talk/' + files[0].name + 'uniq', suffix: 1 })
			uploadMock.mockImplementationOnce(() => {
				uploaderQueue.push({ response: { status: 403 } })
				return Promise.reject('Failed to upload the file')
			})
			await uploadStore.uploadFiles({ token: 'XXTOKENXX', uploadId: 'upload-id1', options: { silent: false } })

			expect(uploadMock).toHaveBeenCalledTimes(1)
			expect(shareFile).not.toHaveBeenCalled()

			expect(vuexStoreDispatch).toHaveBeenCalledTimes(2)
			expect(vuexStoreDispatch).toHaveBeenNthCalledWith(1, 'addTemporaryMessage', expect.anything())
			expect(vuexStoreDispatch).toHaveBeenNthCalledWith(2, 'markTemporaryMessageAsFailed', {
				token: 'XXTOKENXX',
				id: uploadStore.getUploadsArray('upload-id1')[0][1].temporaryMessage.id,
				uploadId: 'upload-id1',
				reason: 'failed-upload',
			})
			expect(showError).toHaveBeenCalledWith('You are not allowed to upload file "pngimage.png"')
			expect(console.error).toHaveBeenCalled()
		})

		test('marks temporary message as failed in case of sharing error', async () => {
			const files = [
				{
					name: 'pngimage.png',
					type: 'image/png',
					size: 123,
					lastModified: Date.UTC(2021, 3, 27, 15, 30, 0),
				},
			]

			uploadStore.initialiseUpload({
				uploadId: 'upload-id1',
				token: 'XXTOKENXX',
				files,
			})

			findUniquePath
				.mockResolvedValueOnce('/Talk/' + files[0].name + 'uniq')
			shareFile.mockRejectedValueOnce({
				response: {
					status: 403,
				},
			})

			await uploadStore.uploadFiles({ token: 'XXTOKENXX', uploadId: 'upload-id1', options: { silent: false } })

			expect(uploadMock).toHaveBeenCalledTimes(1)
			expect(shareFile).toHaveBeenCalledTimes(1)

			expect(vuexStoreDispatch).toHaveBeenCalledTimes(2)
			expect(vuexStoreDispatch).toHaveBeenNthCalledWith(1, 'addTemporaryMessage', expect.anything())
			expect(vuexStoreDispatch).toHaveBeenNthCalledWith(2, 'markTemporaryMessageAsFailed', {
				token: 'XXTOKENXX',
				id: uploadStore.getUploadsArray('upload-id1')[0][1].temporaryMessage.id,
				uploadId: 'upload-id1',
				reason: 'failed-share',
			})
			expect(showError).toHaveBeenCalled()
			expect(console.error).toHaveBeenCalled()
		})

		test('removes file from selection', async () => {
			const files = [
				{
					name: 'pngimage.png',
					type: 'image/png',
					size: 123,
					lastModified: Date.UTC(2021, 3, 27, 15, 30, 0),
				},
				{
					name: 'textfile.txt',
					type: 'text/plain',
					size: 111,
					lastModified: Date.UTC(2021, 3, 25, 15, 30, 0),
				},
			]

			uploadStore.initialiseUpload({
				uploadId: 'upload-id1',
				token: 'XXTOKENXX',
				files,
			})

			const fileIds = uploadStore.getUploadsArray('upload-id1').map((entry) => entry[1].temporaryMessage.id)
			await uploadStore.removeFileFromSelection(fileIds[1])

			const uploads = uploadStore.getInitialisedUploads('upload-id1')
			expect(uploads).toHaveLength(1)

			expect(uploads[0][1].file).toStrictEqual(files[0])
		})

		test('replaces a staged file with an edited one', async () => {
			global.URL.revokeObjectURL = vi.fn()
			const original = new File([new Uint8Array(4096)], 'pngimage.png', { type: 'image/png' })
			uploadStore.initialiseUpload({
				uploadId: 'upload-id1',
				token: 'XXTOKENXX',
				files: [original],
			})
			const [[index, staged]] = uploadStore.getInitialisedUploads('upload-id1')
			const referenceId = staged.temporaryMessage.referenceId

			const edited = new File([new Uint8Array(2048)], 'pngimage.png', { type: 'image/png' })
			URL.createObjectURL.mockReturnValueOnce('local-url:edited')
			uploadStore.replaceStagedFile(referenceId, edited)

			const replaced = uploadStore.getUploadFile('upload-id1', index)
			expect(replaced.file).toBe(edited)
			expect(replaced.totalSize).toBe(2048)
			expect(replaced.temporaryMessage.referenceId).toBe(referenceId)
			expect(replaced.temporaryMessage.messageParameters.file).toMatchObject({
				file: edited,
				mimetype: 'image/png',
				name: 'pngimage.png',
				localUrl: 'local-url:edited',
			})
			expect(uploadStore.getLocalUrl(referenceId)).toBe('local-url:edited')
			expect(URL.revokeObjectURL).toHaveBeenCalledWith('local-url:pngimage.png')
			// The compression runs again for the edited file
			expect(compressImage).toHaveBeenLastCalledWith(edited)
		})

		test('discard an entire upload', async () => {
			const files = [
				{
					name: 'pngimage.png',
					type: 'image/png',
					size: 123,
					lastModified: Date.UTC(2021, 3, 27, 15, 30, 0),
				},
				{
					name: 'textfile.txt',
					type: 'text/plain',
					size: 111,
					lastModified: Date.UTC(2021, 3, 25, 15, 30, 0),
				},
			]

			uploadStore.initialiseUpload({
				uploadId: 'upload-id1',
				token: 'XXTOKENXX',
				files,
			})

			await uploadStore.discardUpload('upload-id1')

			const uploads = uploadStore.getInitialisedUploads('upload-id1')
			expect(uploads).toStrictEqual([])

			expect(uploadStore.currentUploadId).not.toBeDefined()
		})

		describe('conversation folder (group/public rooms)', () => {
			const TOKEN = 'XXTOKENXX'
			const DRAFT_PATH = 'Talk/My Room-XXTOKENXX/Draft'

			beforeEach(() => {
				uploadMock.mockResolvedValue()
				postAttachment.mockResolvedValue()
				probeAttachmentFolder.mockResolvedValue(generateOCSResponse({ payload: { folder: DRAFT_PATH, renames: [] } }))
			})

			test('probes the attachment folder and posts via postAttachment for a group room', async () => {
				conversationGetter.mockReturnValue({ type: 2, displayName: 'My Room' })

				const file = {
					name: 'pngimage.png',
					type: 'image/png',
					size: 123,
					lastModified: Date.UTC(2021, 3, 27, 15, 30, 0),
				}

				uploadStore.initialiseUpload({ uploadId: 'upload-id1', token: TOKEN, files: [file] })

				await uploadStore.uploadFiles({ token: TOKEN, uploadId: 'upload-id1', options: { silent: false } })

				// Probe endpoint is called with the desired file names;
				// folder creation and the TYPE_ROOM share happen server-side.
				expect(probeAttachmentFolder).toHaveBeenCalledTimes(1)
				expect(probeAttachmentFolder).toHaveBeenCalledWith({
					token: TOKEN,
					fileNames: [file.name],
				})

				// No client-side MKCOL and no PROPFIND round-trip.
				expect(ensureFolderExists).not.toHaveBeenCalled()
				expect(findUniquePath).not.toHaveBeenCalled()

				// File is uploaded under a random UUID temp name with the original extension inside the Draft folder.
				expect(uploadMock).toHaveBeenCalledTimes(1)
				const uploadedPath = uploadMock.mock.calls[0][0]
				const uuidRe = '[0-9a-f]{8}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{12}'
				expect(uploadedPath).toMatch(new RegExp('^/' + DRAFT_PATH + '/' + uuidRe + '\\.png$'))

				// File is posted via the Talk attachment endpoint with the
				// original name for rename-on-conflict on the backend.
				expect(postAttachment).toHaveBeenCalledTimes(1)
				expect(postAttachment).toHaveBeenCalledWith(expect.objectContaining({
					token: TOKEN,
					fileName: file.name,
					filePath: expect.stringMatching(new RegExp('^' + DRAFT_PATH + '/' + uuidRe + '\\.png$')),
				}))
				expect(shareFile).not.toHaveBeenCalled()
			})

			test('probes with all file names and posts each file in a multi-file upload', async () => {
				conversationGetter.mockReturnValue({ type: 2, displayName: 'Room' })

				const file1 = { name: 'photo.jpg', type: 'image/jpeg', size: 100, lastModified: 0 }
				const file2 = { name: 'doc.pdf', type: 'application/pdf', size: 200, lastModified: 0 }

				uploadStore.initialiseUpload({ uploadId: 'upload-id1', token: TOKEN, files: [file1, file2] })

				await uploadStore.uploadFiles({ token: TOKEN, uploadId: 'upload-id1', options: null })

				expect(probeAttachmentFolder).toHaveBeenCalledWith({
					token: TOKEN,
					fileNames: ['photo.jpg', 'doc.pdf'],
				})
				expect(findUniquePath).not.toHaveBeenCalled()
				expect(postAttachment).toHaveBeenCalledTimes(2)
				expect(postAttachment).toHaveBeenCalledWith(expect.objectContaining({ fileName: 'photo.jpg' }))
				expect(postAttachment).toHaveBeenCalledWith(expect.objectContaining({ fileName: 'doc.pdf' }))
			})

			test('updates temporary message file names when probe predicts renames', async () => {
				conversationGetter.mockReturnValue({ type: 2, displayName: 'Room' })
				probeAttachmentFolder.mockResolvedValue(generateOCSResponse({ payload: {
					folder: DRAFT_PATH,
					renames: [
						{ 'photo.jpg': 'photo (1).jpg' },
						{ 'doc.pdf': 'doc.pdf' },
					],
				}}))

				const file1 = { name: 'photo.jpg', type: 'image/jpeg', size: 100, lastModified: 0 }
				const file2 = { name: 'doc.pdf', type: 'application/pdf', size: 200, lastModified: 0 }

				uploadStore.initialiseUpload({ uploadId: 'upload-id1', token: TOKEN, files: [file1, file2] })

				await uploadStore.uploadFiles({ token: TOKEN, uploadId: 'upload-id1', options: null })

				// Only the renamed file should trigger a dispatch
				const updateCalls = vuexStoreDispatch.mock.calls
					.filter(([action]) => action === 'addTemporaryMessage')

				const expectedFileNameMatch = (name) => expect.objectContaining({
					messageParameters: expect.objectContaining({
						file: expect.objectContaining({
							name,
						}),
					}),
				})

				expect(updateCalls).toHaveLength(3)
				// Initial name assignment
				expect(updateCalls[0][1]).toMatchObject({
					token: TOKEN,
					message: expectedFileNameMatch('photo.jpg'),
				})
				expect(updateCalls[1][1]).toMatchObject({
					token: TOKEN,
					message: expectedFileNameMatch('doc.pdf'),
				})
				// Rename from probeAttachment
				expect(updateCalls[2][1]).toMatchObject({
					token: TOKEN,
					message: expectedFileNameMatch('photo (1).jpg'),
				})
			})

			test('keeps the caption when the probe predicts a rename', async () => {
				conversationGetter.mockReturnValue({ type: 2, displayName: 'Room' })
				probeAttachmentFolder.mockResolvedValue(generateOCSResponse({ payload: {
					folder: DRAFT_PATH,
					renames: [{ 'photo.jpg': 'photo (1).jpg' }],
				} }))

				const file = { name: 'photo.jpg', type: 'image/jpeg', size: 100, lastModified: 0 }
				uploadStore.initialiseUpload({ uploadId: 'upload-id1', token: TOKEN, files: [file] })

				await uploadStore.uploadFiles({ token: TOKEN, uploadId: 'upload-id1', caption: 'text-caption', options: null })

				expect(vuexStoreDispatch).toHaveBeenLastCalledWith('addTemporaryMessage', {
					token: TOKEN,
					message: expect.objectContaining({
						message: 'text-caption',
						messageParameters: expect.objectContaining({
							file: expect.objectContaining({ name: 'photo (1).jpg' }),
						}),
					}),
				})
			})

			test('falls back to shareFile when the probe endpoint fails', async () => {
				conversationGetter.mockReturnValue({ type: 2, displayName: 'My Room' })
				probeAttachmentFolder.mockRejectedValueOnce(new Error('boom'))
				findUniquePath.mockResolvedValueOnce({ path: '/Talk/photo.jpg', name: 'photo.jpg' })

				const file = { name: 'photo.jpg', type: 'image/jpeg', size: 100, lastModified: 0 }
				uploadStore.initialiseUpload({ uploadId: 'upload-id1', token: TOKEN, files: [file] })

				await uploadStore.uploadFiles({ token: TOKEN, uploadId: 'upload-id1', options: null })

				expect(probeAttachmentFolder).toHaveBeenCalledTimes(1)
				expect(ensureFolderExists).toHaveBeenCalledWith('/files/current-user', '/Talk')
				expect(postAttachment).not.toHaveBeenCalled()
				expect(shareFile).toHaveBeenCalledTimes(1)
			})

			test('does not reuse the upload link of a previous attempt when the probe fails', async () => {
				conversationGetter.mockReturnValue({ type: 3, displayName: 'My Room' })
				probeAttachmentFolder.mockResolvedValueOnce(generateOCSResponse({ payload: {
					folder: '',
					renames: [{ 'photo.jpg': 'photo (1).jpg' }],
					uploadToken: 'linktoken',
					uploadPassword: 'password',
				} }))
				uploadMock.mockRejectedValueOnce(new Error('upload failed'))
				findUniquePath.mockResolvedValueOnce({ uniquePath: '/Talk/photo.jpg', suffix: 1 })

				const file = { name: 'photo.jpg', type: 'image/jpeg', size: 100, lastModified: 0 }
				uploadStore.initialiseUpload({ uploadId: 'upload-id1', token: TOKEN, files: [file] })
				await uploadStore.uploadFiles({ token: TOKEN, uploadId: 'upload-id1', options: null })

				probeAttachmentFolder.mockRejectedValueOnce(new Error('network error'))
				uploadStore.retryUploadFiles({ token: TOKEN, uploadId: 'upload-id1' })
				await uploadStore.uploadFiles({ token: TOKEN, uploadId: 'upload-id1', options: null })

				expect(uploadStore.uploads['upload-id1'].uploadLink).toBeNull()
				expect(uploadMock).toHaveBeenLastCalledWith('/Talk/photo.jpg', expect.anything())
				expect(postAttachment).not.toHaveBeenCalled()
			})

			test('falls back to shareFile when conversation-subfolders capability is false', async () => {
				getTalkConfig.mockReturnValueOnce(false)
				conversationGetter.mockReturnValue({ type: 2, displayName: 'My Room' })
				findUniquePath.mockResolvedValueOnce({ path: '/Talk/photo.jpg', name: 'photo.jpg' })

				const file = { name: 'photo.jpg', type: 'image/jpeg', size: 100, lastModified: 0 }
				uploadStore.initialiseUpload({ uploadId: 'upload-id1', token: TOKEN, files: [file] })

				await uploadStore.uploadFiles({ token: TOKEN, uploadId: 'upload-id1', options: null })

				expect(probeAttachmentFolder).not.toHaveBeenCalled()
				expect(ensureFolderExists).toHaveBeenCalledWith('/files/current-user', '/Talk')
				expect(postAttachment).not.toHaveBeenCalled()
				expect(shareFile).toHaveBeenCalledTimes(1)
			})

			test('continues with the upload when creating the attachment folder fails', async () => {
				getTalkConfig.mockReturnValueOnce(false)
				conversationGetter.mockReturnValue({ type: 2, displayName: 'My Room' })
				// MKCOL answers 405 when a parallel upload has created the folder in the meantime
				ensureFolderExists.mockRejectedValueOnce(new Error('Method Not Allowed'))
				findUniquePath.mockResolvedValueOnce({ uniquePath: '/Talk/photo.jpg', suffix: 1 })

				const file = { name: 'photo.jpg', type: 'image/jpeg', size: 100, lastModified: 0 }
				uploadStore.initialiseUpload({ uploadId: 'upload-id1', token: TOKEN, files: [file] })

				await uploadStore.uploadFiles({ token: TOKEN, uploadId: 'upload-id1', options: null })

				expect(uploadMock).toHaveBeenCalledWith('/Talk/photo.jpg', expect.anything())
			})
		})

		describe('image compression', () => {
			const TOKEN = 'XXTOKENXX'

			/**
			 * Creates a file of the given type and byte size.
			 * Use real File instances, as the store compares result to the original by identity
			 *
			 * @param name the file name
			 * @param type the MIME type
			 * @param size the byte size
			 */
			function makeFile(name, type, size) {
				return new File([new Uint8Array(size)], name, { type, lastModified: Date.UTC(2021, 3, 27, 15, 30, 0) })
			}

			/** An image as selected by the user */
			function makeImage() {
				return makeFile('pngimage.png', 'image/png', 4096)
			}

			/** The re-encoded image as returned by compressImage() */
			function makeCompressed() {
				return makeFile('pngimage.webp', 'image/webp', 1024)
			}

			beforeEach(() => {
				uploadMock.mockResolvedValue()
				shareFile.mockResolvedValue({ data: { ocs: { data: { id: '1' } } } })
				findUniquePath.mockImplementation((client, userRoot, path) => {
					return Promise.resolve({ uniquePath: path + 'uniq', suffix: 1 })
				})
				// Default to a flat attachment-folder upload; enabled per test where needed
				getTalkConfig.mockReturnValue(false)
			})

			afterEach(() => {
				getTalkConfig.mockReturnValue(true)
			})

			test('starts eager compression on upload', async () => {
				const file = makeImage()
				compressImage.mockResolvedValue(makeCompressed())
				uploadStore.initialiseUpload({ uploadId: 'upload-id1', token: TOKEN, files: [file] })

				await uploadStore.uploadFiles({ token: TOKEN, uploadId: 'upload-id1', options: null })

				expect(compressImage).toHaveBeenCalled()
				expect(uploadMock).toHaveBeenCalledWith(expect.anything(), file)
			})

			test('compresses only supported and non-empty files', async () => {
				const image = makeImage()
				const text = makeFile('textfile.txt', 'text/plain', 111)
				const gif = makeFile('animation.gif', 'image/gif', 4096)
				const empty = makeFile('empty.png', 'image/png', 0)

				uploadStore.initialiseUpload({ uploadId: 'upload-id1', token: TOKEN, files: [image, text, gif, empty] })
				compressImage.mockResolvedValue(makeCompressed())

				await uploadStore.uploadFiles({ token: TOKEN, uploadId: 'upload-id1', options: null, compressImages: true })

				expect(compressImage).toHaveBeenCalledTimes(1)
				expect(compressImage).toHaveBeenCalledWith(image)
			})

			test('keeps the caption and the parent of the temporary message', async () => {
				const compressed = makeCompressed()
				const parent = { id: 42, message: 'parent message' }

				uploadStore.initialiseUpload({ uploadId: 'upload-id1', token: TOKEN, files: [makeImage()] })
				compressImage.mockResolvedValue(compressed)

				await uploadStore.uploadFiles({
					token: TOKEN,
					uploadId: 'upload-id1',
					caption: 'text-caption',
					options: { parent },
					compressImages: true,
				})

				expect(vuexStoreDispatch).toHaveBeenLastCalledWith('addTemporaryMessage', {
					token: TOKEN,
					message: expect.objectContaining({
						message: 'text-caption',
						parent,
						messageParameters: expect.objectContaining({
							file: expect.objectContaining({ name: compressed.name }),
						}),
					}),
				})
			})
		})

		test('autorenames files using timestamps when requested', () => {
			const files = [
				{
					name: 'pngimage.png',
					type: 'image/png',
					size: 123,
					lastModified: Date.UTC(2021, 3, 27, 15, 30, 0),
				},
				{
					name: 'textfile.txt',
					type: 'text/plain',
					size: 111,
					lastModified: Date.UTC(2021, 3, 25, 15, 30, 0),
				},
			]

			uploadStore.initialiseUpload({
				uploadId: 'upload-id1',
				token: 'XXTOKENXX',
				files,
				rename: true,
			})

			const uploads = uploadStore.getInitialisedUploads('upload-id1')
			expect(uploads[0][1].file.name).toBe('20210427_153000.png')
			expect(uploads[1][1].file.name).toBe('20210425_153000.txt')
		})
	})

	describe('creating a file from a template', () => {
		const TOKEN = 'XXTOKENXX'
		const DRAFT_PATH = 'Talk/My Room-XXTOKENXX/Draft'

		test('creates the file in Draft and posts it into the conversation subfolder', async () => {
			const TARGET_FOLDER = 'Talk/My Room-XXTOKENXX/Current User-current-user (u)'
			probeAttachmentFolder.mockResolvedValue(generateOCSResponse({ payload: { folder: DRAFT_PATH, targetFolder: TARGET_FOLDER, renames: [] } }))
			createNewFile.mockResolvedValue(generateOCSResponse({ payload: { basename: 'temp.md', fileid: 42, filename: '/' + DRAFT_PATH + '/temp.md' } }))
			postAttachment.mockResolvedValue(generateOCSResponse({ payload: { renames: [{ 'notes.md': 'notes (1).md' }] } }))

			const result = await uploadStore.createFileFromTemplate({ token: TOKEN, fileName: 'notes.md', templatePath: '/Templates/notes.md', templateType: 'user' })

			expect(probeAttachmentFolder).toHaveBeenCalledWith({ token: TOKEN, allowUpdate: true })
			const { filePath } = createNewFile.mock.calls[0][0]
			expect(filePath).toMatch(new RegExp('^' + DRAFT_PATH + '/[0-9a-f-]{36}\\.md$'))
			expect(createNewFile).toHaveBeenCalledWith({ filePath, templatePath: '/Templates/notes.md', templateType: 'user' })
			expect(postAttachment).toHaveBeenCalledWith({ token: TOKEN, filePath, fileName: 'notes.md', referenceId: '', allowUpdate: true })
			expect(result).toEqual({ basename: 'notes (1).md', fileid: 42, filename: '/' + TARGET_FOLDER + '/notes (1).md' })
			expect(shareFile).not.toHaveBeenCalled()
		})

		test('creates the file in the attachment folder and shares it when conversation subfolders are disabled', async () => {
			getTalkConfig.mockReturnValueOnce(false)
			const fileData = { basename: 'notes.md', fileid: 42, filename: '/Talk/notes.md' }
			createNewFile.mockResolvedValue(generateOCSResponse({ payload: fileData }))

			const result = await uploadStore.createFileFromTemplate({ token: TOKEN, fileName: 'notes.md' })

			expect(result).toEqual(fileData)
			expect(ensureFolderExists).toHaveBeenCalledWith('/files/current-user', '/Talk')
			expect(createNewFile).toHaveBeenCalledWith({ filePath: '/Talk/notes.md' })
			expect(shareFile).toHaveBeenCalledWith({ path: '/Talk/notes.md', shareWith: TOKEN })
			expect(probeAttachmentFolder).not.toHaveBeenCalled()
			expect(postAttachment).not.toHaveBeenCalled()
		})
	})

	describe('upload choices', () => {
		test('default to standard quality and view-only', () => {
			getTalkConfig.mockReturnValue(undefined)
			setActivePinia(createPinia())
			uploadStore = useUploadStore()
			getTalkConfig.mockReturnValue(true)

			expect(uploadStore.originalQuality).toBe(false)
			expect(uploadStore.allowEdit).toBe(false)
		})

		test('fall back to the admin config when browser storage is empty', () => {
			expect(getTalkConfig).toHaveBeenCalledWith('local', 'attachments', 'default-allow-edit')
			expect(getTalkConfig).toHaveBeenCalledWith('local', 'attachments', 'default-original-quality')
			expect(uploadStore.originalQuality).toBe(true)
			expect(uploadStore.allowEdit).toBe(true)
		})

		test('prefer browser storage over the admin config', () => {
			BrowserStorage.setItem('originalQuality', 'false')
			BrowserStorage.setItem('allowEdit', 'false')
			setActivePinia(createPinia())
			uploadStore = useUploadStore()

			expect(uploadStore.originalQuality).toBe(false)
			expect(uploadStore.allowEdit).toBe(false)
		})

		test('restore the last choices from browser storage', () => {
			BrowserStorage.setItem('originalQuality', 'true')
			BrowserStorage.setItem('allowEdit', 'true')
			setActivePinia(createPinia())
			uploadStore = useUploadStore()

			expect(uploadStore.originalQuality).toBe(true)
			expect(uploadStore.allowEdit).toBe(true)
		})

		test('save the choices to browser storage', () => {
			uploadStore.updateOriginalQuality(true)
			uploadStore.updateAllowEdit(true)

			expect(uploadStore.originalQuality).toBe(true)
			expect(uploadStore.allowEdit).toBe(true)
			expect(BrowserStorage.getItem('originalQuality')).toBe('true')
			expect(BrowserStorage.getItem('allowEdit')).toBe('true')
		})

		test('keep the choices when the upload is discarded', () => {
			uploadStore.initialiseUpload({
				uploadId: 'upload-id1',
				token: 'XXTOKENXX',
				files: [{ name: 'pngimage.png', type: 'image/png', size: 123, lastModified: Date.UTC(2021, 3, 27, 15, 30, 0) }],
			})
			uploadStore.updateOriginalQuality(true)
			uploadStore.updateAllowEdit(true)

			uploadStore.discardUpload('upload-id1')

			expect(uploadStore.currentUploadId).not.toBeDefined()
			expect(uploadStore.originalQuality).toBe(true)
			expect(uploadStore.allowEdit).toBe(true)
		})
	})
})
