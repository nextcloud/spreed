/*!
 * SPDX-FileCopyrightText: 2021 Nextcloud GmbH and Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

import { encodePath } from '@nextcloud/paths'
import { generateRemoteUrl, imagePath } from '@nextcloud/router'
import { getUploader } from '@nextcloud/upload'
import { mount } from '@vue/test-utils'
import { cloneDeep } from 'lodash'
import { createPinia, setActivePinia } from 'pinia'
import { afterEach, beforeEach, describe, expect, test, vi } from 'vitest'
import { createStore } from 'vuex'
import NcButton from '@nextcloud/vue/components/NcButton'
import NcLoadingIcon from '@nextcloud/vue/components/NcLoadingIcon'
import NcProgressBar from '@nextcloud/vue/components/NcProgressBar'
import IconPlayCircleOutline from 'vue-material-design-icons/PlayCircleOutline.vue'
import FilePreview from './FilePreview.vue'
import router from '../../../../../__mocks__/router.js'
import storeConfig from '../../../../../store/storeConfig.js'
import { useActorStore } from '../../../../../stores/actor.ts'

describe('FilePreview.vue', () => {
	let store
	let testStoreConfig
	let props
	let oldPixelRatio
	let actorStore

	beforeEach(() => {
		setActivePinia(createPinia())
		actorStore = useActorStore()

		oldPixelRatio = window.devicePixelRatio

		testStoreConfig = cloneDeep(storeConfig)
		store = createStore(testStoreConfig)

		actorStore.userId = 'current-user-id'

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
				plugins: [router, store],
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
			expect(imageUrl.searchParams.get('a')).toBe('1')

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
			expect(imageUrl.searchParams.get('a')).toBe('1')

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

		test('renders small previews when requested', async () => {
			props.smallPreview = true

			const wrapper = mountFilePreview()

			await wrapper.find('img').trigger('load')

			expect(wrapper.element.tagName).toBe('A')
			const imageUrl = parseRelativeUrl(wrapper.find('img').attributes('src'))
			expect(imageUrl.searchParams.get('y')).toBe('24')
		})

		describe('uploading', () => {
			const path = '/Talk/path-to-file.png'
			let getUploadFileMock

			beforeEach(() => {
				getUploadFileMock = vi.fn(() => ({
					sharePath: path,
					status: 'uploading',
				}))
				testStoreConfig.modules.fileUploadStore.getters.getUploadFile = () => getUploadFileMock
				store = createStore(testStoreConfig)
			})

			test('renders progress bar while uploading', async () => {
				getUploader.mockImplementation(() => ({
					queue: [{
						_source: path,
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

				expect(getUploadFileMock).toHaveBeenCalledWith(1000, 'index-1')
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
					.toBe(props.file.link + '/download/test%20%2520.gif')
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

		describe('triggering viewer', () => {
			let oldViewer

			beforeEach(() => {
				oldViewer = OCA.Viewer

				store = createStore(testStoreConfig)
			})
			afterEach(() => {
				if (oldViewer) {
					OCA.Viewer = oldViewer
				} else {
					delete OCA.Viewer
				}
			})

			test('opens viewer when clicking if viewer available', async () => {
				OCA.Viewer = {
					open: vi.fn(),
					availableHandlers: [{
						mimes: ['image/png', 'image/jpeg'],
					}],
					mimetypes: ['image/png', 'image/jpeg'],
				}

				const wrapper = mountFilePreview()

				await wrapper.find('img').trigger('load')

				await wrapper.find('a').trigger('click')

				expect(OCA.Viewer.open).toHaveBeenCalledWith(expect.objectContaining({
					list: [{
						basename: 'test.jpg',
						etag: '1872ade88f3013edeb33decd74a4f947',
						fileid: 123,
						filename: '/path/to/test.jpg',
						hasPreview: true,
						mime: 'image/jpeg',
						permissions: 'CKGWD',
					}],
					path: '/path/to/test.jpg',
				}))
			})

			test('does not open viewer when clicking if no mime handler available', async () => {
				OCA.Viewer = {
					open: vi.fn(),
					availableHandlers: [{
						mimes: ['image/png'],
					}],
				}

				const wrapper = mountFilePreview()

				await wrapper.find('img').trigger('load')

				await wrapper.find('a').trigger('click')

				expect(OCA.Viewer.open).not.toHaveBeenCalled()
			})

			test('does not open viewer when clicking if viewer is not available', async () => {
				delete OCA.Viewer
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
					OCA.Viewer = {
						open: vi.fn(),
						availableHandlers: [{
							mimes: ['video/mp4', 'image/jpeg', 'image/png', 'image/gif'],
						}],
						mimetypes: ['video/mp4', 'image/jpeg', 'image/png', 'image/gif'],
					}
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

				test('does not render play icon for small previews', async () => {
					props.smallPreview = true
					await testPlayButtonVisible(false)
				})

				test('does not render play icon for failed videos', async () => {
					const wrapper = mountFilePreview()

					await wrapper.find('img').trigger('error')

					const buttonEl = wrapper.findComponent(IconPlayCircleOutline)
					expect(buttonEl.exists()).toBe(false)
				})

				test('does not render play icon if viewer not available', async () => {
					delete OCA.Viewer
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
	})
})
