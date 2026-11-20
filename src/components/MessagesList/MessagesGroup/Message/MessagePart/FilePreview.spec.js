/*!
 * SPDX-FileCopyrightText: 2021 Nextcloud GmbH and Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

import { Permission } from '@nextcloud/files'
import { encodePath } from '@nextcloud/paths'
import { generateRemoteUrl, getBaseUrl, imagePath } from '@nextcloud/router'
import { getUploader } from '@nextcloud/upload'
import { canView, getViewer } from '@nextcloud/viewer'
import { flushPromises, mount } from '@vue/test-utils'
import { createPinia, setActivePinia } from 'pinia'
import { afterEach, beforeEach, describe, expect, test, vi } from 'vitest'
import NcButton from '@nextcloud/vue/components/NcButton'
import NcLoadingIcon from '@nextcloud/vue/components/NcLoadingIcon'
import NcProgressBar from '@nextcloud/vue/components/NcProgressBar'
import IconPlayCircleOutline from 'vue-material-design-icons/PlayCircleOutline.vue'
import FilePreview from './FilePreview.vue'
import router from '../../../../../__mocks__/router.js'
import { SHARED_ITEM } from '../../../../../constants.ts'
import { useActorStore } from '../../../../../stores/actor.ts'
import { useUploadStore } from '../../../../../stores/upload.ts'

vi.mock('vuex', () => ({
	createStore: vi.fn(),
	useStore: vi.fn(() => ({
		getters: {},
		dispatch: vi.fn(),
	})),
}))

describe('FilePreview.vue', () => {
	let props
	let oldPixelRatio
	let actorStore
	let uploadStore

	beforeEach(() => {
		setActivePinia(createPinia())
		actorStore = useActorStore()
		uploadStore = useUploadStore()

		oldPixelRatio = window.devicePixelRatio

		actorStore.userId = 'current-user-id'

		canView.mockReturnValue(false)
		getUploader.mockReset()
		getViewer.mockReturnValue({
			open: vi.fn().mockResolvedValue({ addEventListener: vi.fn() }),
			close: vi.fn(),
		})

		props = {
			token: 'TOKEN',
			file: {
				id: '123',
				name: 'test.jpg',
				path: 'path/to/test.jpg',
				size: '128',
				etag: '1872ade88f3013edeb33decd74a4f947',
				permissions: '15',
				mimetype: 'image/jpeg',
				'preview-available': 'yes',
			},
		}
	})

	afterEach(() => {
		vi.clearAllMocks()
		window.devicePixelRatio = oldPixelRatio
	})

	/**
	 * Shared function to mount component
	 */
	function mountFilePreview() {
		return mount(FilePreview, {
			global: {
				plugins: [router],
				mocks: {
					// Minimal store: FilePreview only reads the conversation to
					// decide whether it is classified (blurhash-only previews)
					$store: {
						getters: {
							conversation: () => ({ token: props.token, attributes: 0 }),
						},
					},
				},
			},
			props,
		})
	}

	/**
	 * @param {string} url Relative URL to parse (starting with / )
	 */
	function parseRelativeUrl(url) {
		return new URL('https://localhost' + url)
	}

	describe('file preview rendering', () => {
		test('renders file preview', async () => {
			const wrapper = mountFilePreview()

			await wrapper.find('img').trigger('load')

			expect(wrapper.element.tagName).toBe('A')
			const imageUrl = parseRelativeUrl(wrapper.find('img').attributes('src'))
			expect(imageUrl.pathname).toBe('/nc-webroot/core/preview')
			expect(imageUrl.searchParams.get('fileId')).toBe('123')
			expect(imageUrl.searchParams.get('x')).toBe('-1')
			expect(imageUrl.searchParams.get('y')).toBe('384')
			expect(imageUrl.searchParams.get('a')).toBe('true')

			expect(wrapper.find('.loading').exists()).toBe(false)
		})

		test('renders file preview for guests', async () => {
			props.file.link = 'https://localhost/nc-webroot/s/xtokenx'
			actorStore.userId = null

			const wrapper = mountFilePreview()

			await wrapper.find('img').trigger('load')

			expect(wrapper.element.tagName).toBe('A')
			const imageUrl = parseRelativeUrl(wrapper.find('img').attributes('src'))
			expect(imageUrl.pathname).toBe('/nc-webroot/apps/files_sharing/publicpreview/xtokenx')
			expect(imageUrl.searchParams.has('fileId')).toBe(false)
			expect(imageUrl.searchParams.get('x')).toBe('-1')
			expect(imageUrl.searchParams.get('y')).toBe('384')
			expect(imageUrl.searchParams.get('a')).toBe('true')

			expect(wrapper.find('.loading').exists()).toBe(false)
		})

		test('calculates preview size based on window pixel ratio', async () => {
			window.devicePixelRatio = 1.5

			const wrapper = mountFilePreview()

			await wrapper.find('img').trigger('load')

			expect(wrapper.element.tagName).toBe('A')
			const imageUrl = parseRelativeUrl(wrapper.find('img').attributes('src'))
			expect(imageUrl.searchParams.get('y')).toBe('576')
		})

		test('renders a mime icon instead of a scaled preview in row layout', async () => {
			props.rowLayout = true
			OC.MimeType.getIconUrl.mockReturnValueOnce(imagePath('core', 'image/jpeg'))

			const wrapper = mountFilePreview()

			await wrapper.find('img').trigger('load')

			expect(wrapper.element.tagName).toBe('A')
			const imageUrl = wrapper.find('img').attributes('src')
			expect(imageUrl).toBe(imagePath('core', 'image/jpeg'))
		})

		describe('uploading', () => {
			const sharePath = '/Talk/path-to-file.png'

			test('renders progress bar while uploading', async () => {
				uploadStore.uploads[1000] = {
					files: {
						'index-1': {
							file: {
								id: 'temp-123',
								index: 'index-1',
								uploadId: 1000,
								localUrl: 'blob:XYZ',
							},
							sharePath,
							status: 'uploading',
							temporaryMessage: {},
							totalSize: 0,
						},
					},
				}

				getUploader.mockImplementation(() => ({
					queue: [{
						_source: sharePath,
						_uploaded: 85,
						_size: 100,
					}],
				}))

				props.file.id = 'temp-123'
				props.file.index = 'index-1'
				props.file.uploadId = 1000
				props.file.localUrl = 'blob:XYZ'

				const wrapper = mountFilePreview()

				await wrapper.find('img').trigger('load')

				expect(wrapper.element.tagName).toBe('DIV')
				expect(wrapper.find('img').attributes('src')).toBe('blob:XYZ')

				const progressEl = wrapper.findComponent(NcProgressBar)
				expect(progressEl.exists()).toBe(true)
				expect(progressEl.props('value')).toBe(85)
			})

			test('renders progress bar while a guest uploads through an upload link', async () => {
				actorStore.userId = null
				// The upload link is set after the temporary message is mounted
				uploadStore.uploads[1000] = {
					files: {
						'index-1': {
							file: {
								id: 'temp-123',
								index: 'index-1',
								uploadId: 1000,
								localUrl: 'blob:XYZ',
							},
							sharePath: 'temporary-name',
							status: 'uploading',
							uploadProgress: 40,
							temporaryMessage: {},
							totalSize: 0,
						},
					},
				}

				getUploader.mockImplementation(() => {
					throw new Error('User is not logged in')
				})
				const consoleError = vi.spyOn(console, 'error')

				props.file.id = 'temp-123'
				props.file.index = 'index-1'
				props.file.uploadId = 1000
				props.file.localUrl = 'blob:XYZ'

				const wrapper = mountFilePreview()
				uploadStore.uploads[1000].uploadLink = { uploadToken: 'linktoken', uploadPassword: 'password', fileNames: ['test.jpg'] }

				await wrapper.find('img').trigger('load')

				expect(getUploader).not.toHaveBeenCalled()
				expect(consoleError).not.toHaveBeenCalled()
				const progressEl = wrapper.findComponent(NcProgressBar)
				expect(progressEl.exists()).toBe(true)
				expect(progressEl.props('value')).toBe(40)
			})
		})

		test('renders spinner while loading', () => {
			const wrapper = mountFilePreview()

			expect(wrapper.element.tagName).toBe('A')
			const spinner = wrapper.findComponent(NcLoadingIcon)
			expect(spinner.exists()).toBe(true)
		})

		test('renders default mime icon on load error', async () => {
			OC.MimeType.getIconUrl.mockReturnValueOnce(imagePath('core', 'video/mpeg'))
			props.file = {
				id: '123',
				name: 'test.mpeg',
				path: 'path/to/test.mpeg',
				size: '128',
				etag: '1872ade88f3013edeb33decd74a4f947',
				permissions: '15',
				mimetype: 'video/mpeg',
				'preview-available': 'yes',
			}
			const wrapper = mountFilePreview()

			await wrapper.find('img').trigger('error')

			expect(wrapper.element.tagName).toBe('A')
			const imageUrl = wrapper.find('img').attributes('src')
			expect(imageUrl).toBe(imagePath('core', 'video/mpeg'))
		})

		test('renders actual image on preview load error', async () => {
			const davPath = generateRemoteUrl(`dav/files/${actorStore.userId}`) + '/' + encodePath(props.file.path)
			const wrapper = mountFilePreview()

			await wrapper.find('img').trigger('error')

			expect(wrapper.element.tagName).toBe('A')
			const imageUrl = wrapper.find('img').attributes('src')
			expect(imageUrl).toBe(davPath)
		})

		test('renders default mime icon on image load error', async () => {
			OC.MimeType.getIconUrl.mockReturnValueOnce(imagePath('core', 'image/jpeg'))
			const wrapper = mountFilePreview()

			// Preview fails to load
			await wrapper.find('img').trigger('error')
			// Actual file fails to load
			await wrapper.find('img').trigger('error')

			expect(wrapper.element.tagName).toBe('A')
			const imageUrl = wrapper.find('img').attributes('src')
			expect(imageUrl).toBe(imagePath('core', 'image/jpeg'))
		})

		test('renders generic mime type icon for unknown mime types', async () => {
			props.file['preview-available'] = 'no'
			OC.MimeType.getIconUrl.mockReturnValueOnce(imagePath('core', 'image/jpeg'))

			const wrapper = mountFilePreview()

			await wrapper.find('img').trigger('load')

			expect(wrapper.element.tagName).toBe('A')
			const imageUrl = wrapper.find('img').attributes('src')
			expect(imageUrl).toBe(imagePath('core', 'image/jpeg'))

			expect(OC.MimeType.getIconUrl).toHaveBeenCalledWith('image/jpeg')
		})

		describe('gif rendering', () => {
			beforeEach(() => {
				props.file.mimetype = 'image/gif'
				props.file.name = 'test %20.gif'
				props.file.path = 'path/to/test %20.gif'
			})
			test('directly renders small GIF files', async () => {
				props.file.size = '128'

				const wrapper = mountFilePreview()

				await wrapper.find('img').trigger('load')

				expect(wrapper.element.tagName).toBe('A')
				expect(wrapper.find('img').attributes('src'))
					.toBe(generateRemoteUrl('dav/files/current-user-id') + '/path/to/test%20%2520.gif')
			})

			test('directly renders small GIF files (absolute path)', async () => {
				props.file.size = '128'
				props.file.path = '/path/to/test %20.gif'

				const wrapper = mountFilePreview()

				await wrapper.find('img').trigger('load')

				expect(wrapper.element.tagName).toBe('A')
				expect(wrapper.find('img').attributes('src'))
					.toBe(generateRemoteUrl('dav/files/current-user-id') + '/path/to/test%20%2520.gif')
			})

			test('directly renders small GIF files for guests', async () => {
				props.file.size = '128'
				props.file.link = 'https://localhost/nc-webroot/s/xtokenx'
				actorStore.userId = null

				const wrapper = mountFilePreview()

				await wrapper.find('img').trigger('load')

				expect(wrapper.element.tagName).toBe('A')
				expect(wrapper.find('img').attributes('src'))
					.toBe(getBaseUrl() + '/public.php/dav/files/xtokenx')
			})

			test('directly renders small GIF files for guests from a folder share', async () => {
				props.file.size = '128'
				props.file.link = 'https://localhost/nc-webroot/s/xtokenx?path=%2FMedia'
				props.file.path = '/Media/test %20.gif'
				actorStore.userId = null

				const wrapper = mountFilePreview()

				await wrapper.find('img').trigger('load')

				expect(wrapper.find('img').attributes('src'))
					.toBe(getBaseUrl() + '/public.php/dav/files/xtokenx/Media/test%20%2520.gif')
			})

			test('renders static preview for big GIF files', async () => {
				// 4 MB, bigger than max from capability (3 MB)
				props.file.size = '4194304'

				const wrapper = mountFilePreview()

				await wrapper.find('img').trigger('load')

				expect(wrapper.element.tagName).toBe('A')
				const imageUrl = parseRelativeUrl(wrapper.find('img').attributes('src'))
				expect(imageUrl.pathname).toBe('/nc-webroot/core/preview')
				expect(imageUrl.searchParams.get('fileId')).toBe('123')
				expect(imageUrl.searchParams.get('x')).toBe('-1')
				expect(imageUrl.searchParams.get('y')).toBe('384')
			})
		})

		describe('audio rendering', () => {
			test('renders audio player for guests from a folder share', () => {
				props.itemType = SHARED_ITEM.TYPES.VOICE
				props.file.mimetype = 'audio/mpeg'
				props.file.name = 'test %20.mp3'
				props.file.link = 'https://localhost/nc-webroot/s/xtokenx?path=%2FMedia'
				props.file.path = '/Media/test %20.mp3'
				actorStore.userId = null

				const wrapper = mountFilePreview()

				expect(wrapper.find('audio').attributes('src'))
					.toBe(getBaseUrl() + '/public.php/dav/files/xtokenx/Media/test%20%2520.mp3')
			})
		})

		describe('triggering viewer', () => {
			test('opens viewer when clicking if viewer available', async () => {
				canView.mockReturnValue(true)

				const wrapper = mountFilePreview()

				await wrapper.find('img').trigger('load')

				await wrapper.find('a').trigger('click')

				expect(getViewer().open).toHaveBeenCalledWith(
					[expect.objectContaining({
						source: generateRemoteUrl('dav/files/current-user-id') + '/path/to/test.jpg',
						root: '/files/current-user-id',
						basename: 'test.jpg',
						mime: 'image/jpeg',
						attributes: expect.objectContaining({
							etag: '1872ade88f3013edeb33decd74a4f947',
							hasPreview: true,
						}),
					})],
					expect.objectContaining({ basename: 'test.jpg' }),
					expect.any(Object),
				)
			})

			test('opens viewer with public share source for guests', async () => {
				canView.mockReturnValue(true)
				props.file.link = 'https://localhost/nc-webroot/s/xtokenx?path=%2FMedia'
				props.file.path = '/Media/test.jpg'
				actorStore.userId = null

				const wrapper = mountFilePreview()

				await wrapper.find('img').trigger('load')

				await wrapper.find('a').trigger('click')

				expect(getViewer().open).toHaveBeenCalledWith(
					[expect.objectContaining({
						source: getBaseUrl() + '/public.php/dav/files/xtokenx/Media/test.jpg',
						root: '/',
						basename: 'test.jpg',
					})],
					expect.objectContaining({ basename: 'test.jpg' }),
					expect.any(Object),
				)
			})

			test('does not open viewer when clicking if no mime handler available', async () => {
				canView.mockReturnValue(false)

				const wrapper = mountFilePreview()

				await wrapper.find('img').trigger('load')

				await wrapper.find('a').trigger('click')

				expect(getViewer().open).not.toHaveBeenCalled()
			})

			test.each([
				['own storage', 'current-user-id', undefined, true],
				['upload link', 'current-user-id', { uploadToken: 'linktoken', uploadPassword: 'password', fileNames: ['test.jpg'] }, false],
				['upload link as guest', null, undefined, false],
			])('offers the viewer for a temporary upload through %s', (_, userId, uploadLink, expected) => {
				canView.mockReturnValue(true)
				actorStore.userId = userId
				const consoleError = vi.spyOn(console, 'error')
				uploadStore.uploads[1000] = {
					uploadLink,
					files: {
						'index-1': {
							file: { id: 'temp-123', index: 'index-1', uploadId: 1000 },
							status: 'uploading',
							temporaryMessage: {},
						},
					},
				}
				props.file.id = 'temp-123'
				props.file.index = 'index-1'
				props.file.uploadId = 1000
				props.file.localUrl = 'blob:test.jpg'

				const wrapper = mountFilePreview()

				expect(wrapper.classes('file-preview--viewer-available')).toBe(expected)
				expect(consoleError).not.toHaveBeenCalled()
			})

			test('does not open viewer when clicking if viewer is not available', async () => {
				canView.mockReturnValue(false)
				const wrapper = mountFilePreview()

				await wrapper.find('img').trigger('load')

				// no error
				await wrapper.find('a').trigger('click')
			})

			describe('play icon for video', () => {
				beforeEach(() => {
					props.file.mimetype = 'video/mp4'
					props.file.name = 'test.mp4'
					props.file.path = 'path/to/test.mp4'

					// viewer needs to be available
					canView.mockReturnValue(true)
				})

				/**
				 * @param {boolean} visible Whether or not the play button is visible
				 */
				async function testPlayButtonVisible(visible) {
					const wrapper = mountFilePreview()

					await wrapper.find('img').trigger('load')

					const buttonEl = wrapper.findComponent(IconPlayCircleOutline)
					expect(buttonEl.exists()).toBe(visible)
				}

				test('renders play icon for video previews', async () => {
					await testPlayButtonVisible(true)
				})

				test('does not render play icon for direct renders', async () => {
					// gif is directly rendered
					props.file.mimetype = 'image/gif'
					props.file.name = 'test.gif'
					props.file.path = 'path/to/test.gif'

					await testPlayButtonVisible(false)
				})

				test('render play icon gif previews with big size', async () => {
					// gif is directly rendered
					props.file.mimetype = 'image/gif'
					props.file.name = 'test.gif'
					props.file.path = 'path/to/test.gif'
					props.file.size = '10000000' // bigger than default max

					await testPlayButtonVisible(true)
				})

				test('does not render play icon in row layout', async () => {
					props.rowLayout = true
					await testPlayButtonVisible(false)
				})

				test('does not render play icon for failed videos', async () => {
					const wrapper = mountFilePreview()

					await wrapper.find('img').trigger('error')

					const buttonEl = wrapper.findComponent(IconPlayCircleOutline)
					expect(buttonEl.exists()).toBe(false)
				})

				test('does not render play icon if viewer not available', async () => {
					canView.mockReturnValue(false)
					await testPlayButtonVisible(false)
				})

				test('does not render play icon for non-videos', async () => {
					// viewer supported, but not a video
					props.file.mimetype = 'image/png'
					props.file.name = 'test.png'
					props.file.path = 'path/to/test.png'
					await testPlayButtonVisible(false)
				})
			})
		})
	})

	describe('in upload editor', () => {
		beforeEach(() => {
			props.isUploadEditor = true
		})

		test('emits event when clicking remove button when inside upload editor', async () => {
			const wrapper = mountFilePreview()

			await wrapper.find('img').trigger('load')

			expect(wrapper.element.tagName).toBe('DIV')
			await wrapper.findComponent(NcButton).trigger('click')
			expect(wrapper.emitted().removeFile).toStrictEqual([['123']])
		})

		test('does not remove the file when clicking the preview', async () => {
			const wrapper = mountFilePreview()

			await wrapper.find('img').trigger('load')
			await wrapper.trigger('click')
			await wrapper.trigger('keydown.enter')

			expect(wrapper.emitted().removeFile).toBeUndefined()
		})

		test('opens the staged files in the Viewer when clicking the preview', async () => {
			const stagedFile = new File(['content'], 'test.jpg', { type: 'image/jpeg' })
			props.file.uploadId = 'upload-id'
			props.referenceId = 'reference-id'
			canView.mockReturnValue(true)
			window.URL.createObjectURL.mockReturnValue('blob:https://localhost/staged')
			vi.spyOn(uploadStore, 'getInitialisedUploads').mockReturnValue([
				['0', { file: stagedFile, status: 'initialised', temporaryMessage: { referenceId: 'reference-id' } }],
			])

			const wrapper = mountFilePreview()

			await wrapper.find('img').trigger('load')
			await wrapper.trigger('click')

			expect(uploadStore.getInitialisedUploads).toHaveBeenCalledWith('upload-id')
			const [nodes, node] = getViewer().open.mock.calls[0]
			expect(nodes).toHaveLength(1)
			expect(node).toBe(nodes[0])
			expect(node.displayname).toBe('test.jpg')
			expect(node.source).toBe('blob:https://localhost/staged')
		})

		test('revokes on close only the object URLs it created', async () => {
			props.file.uploadId = 'upload-id'
			props.referenceId = 'reference-id'
			canView.mockReturnValue(true)
			window.URL.createObjectURL.mockReturnValue('blob:https://localhost/created')
			vi.spyOn(uploadStore, 'getLocalUrl').mockImplementation((referenceId) => {
				return referenceId === 'reference-id' ? 'blob:https://localhost/store' : undefined
			})
			vi.spyOn(uploadStore, 'getInitialisedUploads').mockReturnValue([
				['0', { file: new File(['a'], 'a.jpg', { type: 'image/jpeg' }), status: 'initialised', temporaryMessage: { referenceId: 'reference-id' } }],
				['1', { file: new File(['b'], 'b.jpg', { type: 'image/jpeg' }), status: 'initialised', temporaryMessage: { referenceId: 'other-reference-id' } }],
			])

			const wrapper = mountFilePreview()
			await wrapper.trigger('click')
			await flushPromises()

			const session = await getViewer().open.mock.results[0].value
			const [event, onClose] = session.addEventListener.mock.calls[0]
			expect(event).toBe('close')
			onClose()

			expect(window.URL.revokeObjectURL).toHaveBeenCalledTimes(1)
			expect(window.URL.revokeObjectURL).toHaveBeenCalledWith('blob:https://localhost/created')
		})

		test('lets the Viewer edit a staged image and stages the edited one', async () => {
			const stagedFile = new File(['content'], 'test.jpg', { type: 'image/jpeg' })
			props.file.uploadId = 'upload-id'
			props.referenceId = 'reference-id'
			canView.mockReturnValue(true)
			window.URL.createObjectURL.mockReturnValue('blob:https://localhost/staged')
			vi.spyOn(uploadStore, 'getInitialisedUploads').mockReturnValue([
				['0', { file: stagedFile, status: 'initialised', temporaryMessage: { referenceId: 'reference-id' } }],
			])
			vi.spyOn(uploadStore, 'replaceStagedFile').mockImplementation(() => {})
			const session = new EventTarget()
			getViewer().open.mockResolvedValue(session)

			const wrapper = mountFilePreview()
			await wrapper.find('img').trigger('load')
			await wrapper.trigger('click')
			await flushPromises()

			const [, node] = getViewer().open.mock.calls[0]
			expect(node.permissions & Permission.UPDATE).toBeTruthy()

			const pending = []
			const blob = new Blob(['edited'], { type: 'image/jpeg' })
			session.dispatchEvent(new CustomEvent('save', {
				detail: { file: node, blob, waitUntil: (promise) => pending.push(promise) },
			}))
			await Promise.all(pending)

			expect(pending).toHaveLength(1)
			const [referenceId, editedFile] = uploadStore.replaceStagedFile.mock.calls[0]
			expect(referenceId).toBe('reference-id')
			expect(editedFile.name).toBe('test.jpg')
			expect(editedFile.type).toBe('image/jpeg')
			expect(editedFile.size).toBe(blob.size)
		})

		test('does not let the Viewer edit a staged file it cannot save back', async () => {
			props.file.uploadId = 'upload-id'
			props.referenceId = 'reference-id'
			canView.mockReturnValue(true)
			vi.spyOn(uploadStore, 'getInitialisedUploads').mockReturnValue([
				['0', { file: new File(['content'], 'test.gif', { type: 'image/gif' }), status: 'initialised', temporaryMessage: { referenceId: 'reference-id' } }],
			])

			const wrapper = mountFilePreview()
			await wrapper.find('img').trigger('load')
			await wrapper.trigger('click')
			await flushPromises()

			const [, node] = getViewer().open.mock.calls[0]
			expect(node.permissions & Permission.UPDATE).toBeFalsy()
		})
	})
})
