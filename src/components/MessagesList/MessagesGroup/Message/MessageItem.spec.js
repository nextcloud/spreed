/*!
 * SPDX-FileCopyrightText: 2021 Nextcloud GmbH and Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

import { showError, showSuccess } from '@nextcloud/dialogs'
import { flushPromises, mount } from '@vue/test-utils'
import { cloneDeep } from 'es-toolkit'
import { createPinia, setActivePinia } from 'pinia'
import { afterEach, beforeEach, describe, expect, test, vi } from 'vitest'
import { ref } from 'vue'
import { createStore } from 'vuex'
import NcActions from '@nextcloud/vue/components/NcActions'
import NcButton from '@nextcloud/vue/components/NcButton'
import NcRichText from '@nextcloud/vue/components/NcRichText'
import IconCheck from 'vue-material-design-icons/Check.vue'
import IconCheckAll from 'vue-material-design-icons/CheckAll.vue'
import IconDeleteClockOutline from 'vue-material-design-icons/DeleteClockOutline.vue'
import MessageQuote from '../../../MessageQuote.vue'
import CallButton from '../../../TopBar/CallButton.vue'
import MessageButtonsBar from './MessageButtonsBar/MessageButtonsBar.vue'
import MessageItem from './MessageItem.vue'
import ContactCard from './MessagePart/ContactCard.vue'
import DeckCard from './MessagePart/DeckCard.vue'
import DefaultParameter from './MessagePart/DefaultParameter.vue'
import FilePreview from './MessagePart/FilePreview.vue'
import FilePreviewsWrapper from './MessagePart/FilePreviewsWrapper.vue'
import LocationCard from './MessagePart/LocationCard.vue'
import MentionChip from './MessagePart/MentionChip.vue'
import ReactionsWrapper from './MessagePart/ReactionsWrapper.vue'
import router from '../../../../__mocks__/router.js'
import * as useIsInCallModule from '../../../../composables/useIsInCall.js'
import { ATTENDEE, CONVERSATION, MESSAGE, PARTICIPANT } from '../../../../constants.ts'
import { EventBus } from '../../../../services/EventBus.ts'
import storeConfig from '../../../../store/storeConfig.js'
import { useActorStore } from '../../../../stores/actor.ts'
import { useTokenStore } from '../../../../stores/token.ts'
import { convertToUnix } from '../../../../utils/formattedTime.ts'

let store

vi.mock('vuex', async () => {
	const vuex = await vi.importActual('vuex')
	return {
		...vuex,
		useStore: vi.fn(() => store),
	}
})

vi.mock('@vueuse/router', () => ({
	useRouteParams: vi.fn(() => ref('XXTOKENXX')),
	useRouteQuery: vi.fn(),
}))

describe('MessageItem.vue', () => {
	const TOKEN = 'XXTOKENXX'
	let testStoreConfig
	let messageProps
	let conversationProps
	let injected
	const getVisualLastReadMessageIdMock = vi.fn()

	let actorStore
	let tokenStore

	beforeEach(() => {
		setActivePinia(createPinia())
		actorStore = useActorStore()
		tokenStore = useTokenStore()

		conversationProps = {
			token: TOKEN,
			lastCommonReadMessage: 0,
			type: CONVERSATION.TYPE.GROUP,
			readOnly: CONVERSATION.STATE.READ_WRITE,
			permissions: PARTICIPANT.PERMISSIONS.MAX_DEFAULT,
		}

		injected = {
			getMessagesListScroller: vi.fn(),
		}

		actorStore.actorId = 'user-id-1'
		actorStore.actorType = ATTENDEE.ACTOR_TYPE.USERS
		actorStore.userId = 'user-id-1'
		tokenStore.token = TOKEN
		testStoreConfig = cloneDeep(storeConfig)
		testStoreConfig.modules.conversationsStore.getters.conversation
			= vi.fn().mockReturnValue((token) => conversationProps)
		testStoreConfig.modules.messagesStore.getters.getVisualLastReadMessageId
			= vi.fn().mockReturnValue(getVisualLastReadMessageIdMock)

		messageProps = {
			message: {
				message: 'test message',
				actorType: ATTENDEE.ACTOR_TYPE.USERS,
				actorId: 'user-id-1',
				actorDisplayName: 'user-display-name-1',
				messageParameters: {},
				id: 123,
				isReplyable: true,
				timestamp: convertToUnix(new Date('2020-05-07 09:23:00')),
				token: TOKEN,
				systemMessage: '',
				messageType: MESSAGE.TYPE.COMMENT,
				reactions: [],
			},

			isSelfActor: true,
		}
	})

	afterEach(() => {
		vi.useRealTimers()
		vi.clearAllMocks()
	})

	/**
	 * Shared function to mount component
	 */
	function mountMessage(props) {
		return mount(MessageItem, {
			global: {
				plugins: [router, store],
				provide: injected,
				stubs: {
					LocationCard: true,
				},
			},
			props,
		})
	}

	describe('message rendering', () => {
		beforeEach(() => {
			store = createStore(testStoreConfig)
		})

		test('renders rich text message', async () => {
			const wrapper = mountMessage(messageProps)

			const message = wrapper.findComponent(NcRichText)
			expect(message.text()).toBe('test message')
		})

		test('renders emoji as single plain text', async () => {
			messageProps.isSingleEmoji = true
			messageProps.message.message = '🌧️'
			const wrapper = mountMessage(messageProps)

			const message = wrapper.findComponent(NcRichText)
			expect(message.exists()).toBeTruthy()
			expect(message.text()).toBe('🌧️')
		})

		describe('call button', () => {
			beforeEach(() => {
				testStoreConfig.modules.messagesStore.getters.messagesList = vi.fn().mockReturnValue((token) => {
					return [{
						id: 1,
						systemMessage: MESSAGE.SYSTEM_TYPE.CALL_STARTED,
						message: 'message one',
					}, {
						id: 2,
						systemMessage: MESSAGE.SYSTEM_TYPE.CALL_STARTED,
						message: 'message two',
					}]
				})
				store = createStore(testStoreConfig)
			})

			test('shows join call button on last message when a call is in progress', () => {
				messageProps.message.id = 2
				messageProps.message.systemMessage = MESSAGE.SYSTEM_TYPE.CALL_STARTED
				messageProps.message.message = 'message two'
				conversationProps.hasCall = true

				const wrapper = mountMessage(messageProps)

				const richText = wrapper.findComponent(NcRichText)
				expect(richText.text()).toBe('message two')

				const callButton = wrapper.findComponent(CallButton)
				expect(callButton.exists()).toBe(true)
			})

			test('does not show join call button on non-last message when a call is in progress', () => {
				messageProps.message.id = 1
				messageProps.message.systemMessage = MESSAGE.SYSTEM_TYPE.CALL_STARTED
				messageProps.message.message = 'message one'
				conversationProps.hasCall = true

				const wrapper = mountMessage(messageProps)

				const callButton = wrapper.findComponent(CallButton)
				expect(callButton.exists()).toBe(false)
			})

			test('does not show join call button when no call is in progress', () => {
				messageProps.message.id = 2
				messageProps.message.systemMessage = MESSAGE.SYSTEM_TYPE.CALL_STARTED
				messageProps.message.message = 'message two'
				conversationProps.hasCall = false

				const wrapper = mountMessage(messageProps)

				const callButton = wrapper.findComponent(CallButton)
				expect(callButton.exists()).toBe(false)
			})

			test('does not show join call button when self is in call', () => {
				messageProps.message.id = 2
				messageProps.message.systemMessage = MESSAGE.SYSTEM_TYPE.CALL_STARTED
				messageProps.message.message = 'message two'
				conversationProps.hasCall = true

				vi.spyOn(useIsInCallModule, 'useIsInCall').mockReturnValue(() => true)

				const wrapper = mountMessage(messageProps)

				const callButton = wrapper.findComponent(CallButton)
				expect(callButton.exists()).toBe(false)
			})
		})

		test('renders deleted system message', () => {
			messageProps.message.systemMessage = MESSAGE.SYSTEM_TYPE.MESSAGE_DELETED
			messageProps.message.message = 'message deleted'
			conversationProps.hasCall = true

			const wrapper = mountMessage(messageProps)

			const richText = wrapper.findComponent(NcRichText)
			expect(richText.text()).toBe('message deleted')
		})

		test('renders date', () => {
			const wrapper = mountMessage(messageProps)

			const date = wrapper.find('.date')
			expect(date.exists()).toBe(true)
			expect(date.text()).toBe('9:23 AM')
		})

		test('renders icon with the expiration date when message expires in 90 days', () => {
			vi.useFakeTimers().setSystemTime(new Date('2020-05-07 09:23:00'))
			messageProps.message.expirationTimestamp = convertToUnix(new Date('2020-08-05 09:23:00'))
			const wrapper = mountMessage(messageProps)

			const expiration = wrapper.find('.info-icon')
			expect(expiration.findComponent(IconDeleteClockOutline).exists()).toBe(true)
			expect(expiration.attributes()).toMatchObject({
				role: 'img',
				title: 'Expires Aug 5, 2020, 9:23 AM',
				'aria-label': 'Expires Aug 5, 2020, 9:23 AM',
			})
		})

		test.each([
			['message does not expire', { expirationTimestamp: 0 }],
			['message expires in more than 90 days', { expirationTimestamp: convertToUnix(new Date('2020-08-06 09:23:00')) }],
			['system message expires', { expirationTimestamp: convertToUnix(new Date('2020-05-14 09:23:00')), systemMessage: 'call_started' }],
		])('does not render expiration icon when %s', (_, attributes) => {
			vi.useFakeTimers().setSystemTime(new Date('2020-05-07 09:23:00'))
			Object.assign(messageProps.message, attributes)
			const wrapper = mountMessage(messageProps)

			expect(wrapper.findComponent(IconDeleteClockOutline).exists()).toBe(false)
		})

		test('renders quote block', () => {
			const parentMessage = {
				id: 120,
				message: 'quoted text',
				actorId: 'another-user',
				actorDisplayName: 'anotherUser',
				actorType: ATTENDEE.ACTOR_TYPE.USERS,
				messageParameters: {},
				token: TOKEN,
				reactions: '',
			}
			messageProps.message.parent = parentMessage

			const messageGetterMock = vi.fn().mockReturnValue(parentMessage)
			testStoreConfig.modules.messagesStore.getters.message = vi.fn(() => messageGetterMock)
			store = createStore(testStoreConfig)

			const wrapper = mountMessage(messageProps)

			const quote = wrapper.findComponent(MessageQuote)
			expect(quote.exists()).toBeTruthy()
			expect(quote.props('message')).toStrictEqual(parentMessage)
		})

		describe('rich objects', () => {
			/**
			 * @param {object} message The rich-object-string message text
			 * @param {object} messageParameters The rich-object-string parameters
			 * @param {object} expectedRichParameters The expected Vue objects for the parameters
			 */
			function renderRichObject(message, messageParameters, expectedRichParameters) {
				messageProps.message.message = message
				messageProps.message.messageParameters = messageParameters
				store.dispatch('processMessage', { token: TOKEN, message: messageProps.message })
				const wrapper = mountMessage(messageProps)

				const messageEl = wrapper.findComponent(NcRichText)
				// note: indices as object keys are on purpose
				expect(Object.keys(messageEl.props('arguments'))).toMatchObject(Object.keys(expectedRichParameters))
				return messageEl
			}

			test('renders mentions', () => {
				const mentions = {
					'mention-user1': {
						id: 'alice',
						name: 'Alice',
						type: 'user',
					},
					'mention-user2': {
						id: 'bob',
						name: 'Bob',
						type: 'guest',
					},
					'mention-call1': {
						id: 'some_call',
						name: 'Some call',
						type: 'call',
					},
				}
				renderRichObject(
					'hello {mention-user1}, {mention-user2} wants to have a {mention-call1} with you',
					mentions,
					{
						'mention-user1': {
							component: MentionChip,
							props: mentions['mention-user1'],
						},
						'mention-user2': {
							component: MentionChip,
							props: mentions['mention-user2'],
						},
						'mention-call1': {
							component: MentionChip,
							props: mentions['mention-call1'],
						},
					},
				)
			})

			test('renders single file preview', () => {
				const params = {
					actor: {
						id: 'alice',
						name: 'Alice',
						type: 'user',
					},
					file: {
						id: '123',
						path: 'Talk/some-path.txt',
						name: 'some-path.txt',
						type: 'file',
						mimetype: 'txt/plain',
					},
				}
				messageProps.message.message = '{file}'
				messageProps.message.messageParameters = params
				store.dispatch('processMessage', { token: TOKEN, message: messageProps.message })
				const wrapper = mountMessage(messageProps)

				// File previews are rendered as a block, on top of NcRichText
				const filePreviewsWrapper = wrapper.findComponent(FilePreviewsWrapper)
				expect(filePreviewsWrapper.exists()).toBeTruthy()
				expect(filePreviewsWrapper.props('message').messageParameters.file).toStrictEqual(params.file)

				// No caption: NcRichText is not rendered at all
				expect(wrapper.findComponent(NcRichText).exists()).toBe(false)
			})

			test('renders single file preview with caption', () => {
				const caption = 'text caption'
				const params = {
					actor: {
						id: 'alice',
						name: 'Alice',
						type: 'user',
					},
					file: {
						id: '123',
						path: 'Talk/some-path.txt',
						name: 'some-path.txt',
						type: 'file',
						mimetype: 'txt/plain',
					},
				}
				messageProps.message.message = caption
				messageProps.message.messageParameters = params
				store.dispatch('processMessage', { token: TOKEN, message: messageProps.message })
				const wrapper = mountMessage(messageProps)

				// Caption is rendered as-is, the file placeholder is not part of it anymore
				// (no 'file' argument either: previews are rendered by FilePreviewsWrapper, not NcRichText)
				const messageEl = wrapper.findComponent(NcRichText)
				expect(messageEl.props('text')).toBe(caption)
				expect(Object.keys(messageEl.props('arguments'))).toMatchObject(['actor'])

				// File previews are still rendered as a block, on top of the caption
				const filePreviewsWrapper = wrapper.findComponent(FilePreviewsWrapper)
				expect(filePreviewsWrapper.exists()).toBeTruthy()
				expect(filePreviewsWrapper.props('message').messageParameters.file).toStrictEqual(params.file)
			})

			test('renders combined file previews as a single block', () => {
				const params = {
					'file-1': {
						id: '123',
						path: 'Talk/first.txt',
						name: 'first.txt',
						type: 'file',
						mimetype: 'txt/plain',
					},
					'file-2': {
						id: '456',
						path: 'Talk/second.txt',
						name: 'second.txt',
						type: 'file',
						mimetype: 'txt/plain',
					},
				}
				messageProps.message.message = '{file-1} {file-2}'
				messageProps.message.messageParameters = params
				store.dispatch('processMessage', { token: TOKEN, message: messageProps.message })
				const wrapper = mountMessage(messageProps)

				// Both files are rendered together, as a single FilePreviewsWrapper
				const filePreviewsWrapper = wrapper.findComponent(FilePreviewsWrapper)
				expect(filePreviewsWrapper.exists()).toBeTruthy()
				expect(filePreviewsWrapper.findAllComponents(FilePreview)).toHaveLength(2)

				// No caption: NcRichText is not rendered at all
				expect(wrapper.findComponent(NcRichText).exists()).toBe(false)
			})

			test('renders contact card (text/vcard) via NcRichText', () => {
				const params = {
					file: {
						id: '123',
						type: 'file',
						mimetype: 'text/vcard',
						name: 'John Doe.vcf',
						link: 'https://example.com/John%20Doe.vcf',
					},
				}
				messageProps.message.message = '{file}'
				messageProps.message.messageParameters = params
				store.dispatch('processMessage', { token: TOKEN, message: messageProps.message })
				const wrapper = mountMessage(messageProps)

				expect(wrapper.findComponent(NcRichText).exists()).toBe(true)
				expect(wrapper.findComponent(ContactCard).exists()).toBe(true)
				expect(wrapper.findComponent(FilePreviewsWrapper).exists()).toBe(false)
			})

			test('renders deck cards', () => {
				const params = {
					actor: {
						id: 'alice',
						name: 'Alice',
						type: 'user',
					},
					'deck-card': {
						id: '123',
						name: 'Card name',
						boardname: 'Board name',
						stackname: 'Stack name',
						link: 'https://example.com/some/deck/card/url',
						metadata: '{id:123}',
						type: 'deck-card',
					},
				}
				renderRichObject(
					'{deck-card}',
					params,
					{
						actor: {
							component: MentionChip,
							props: params.actor,
						},
						'deck-card': {
							component: DeckCard,
							props: params['deck-card'],
						},
					},
				)
			})

			test('renders geo locations', () => {
				const params = {
					'geo-location': {
						id: '123',
						name: 'Location name',
						latitude: '12.345678',
						longitude: '98.765432',
						metadata: '{id:123}',
						type: 'geo-location',
					},
				}
				renderRichObject(
					'{geo-location}',
					params,
					{
						'geo-location': {
							component: LocationCard,
							props: params['geo-location'],
						},
					},
				)
			})

			test('renders other rich objects', () => {
				const params = {
					actor: {
						id: 'alice',
						name: 'Alice',
						type: 'user',
					},
					unknown: {
						id: '123',
						name: 'Unknown name',
						path: 'some/path',
						type: 'unknown',
					},
				}
				renderRichObject(
					'{unknown}',
					params,
					{
						actor: {
							component: MentionChip,
							props: params.actor,
						},
						unknown: {
							component: DefaultParameter,
							props: params.unknown,
						},
					},
				)
			})
		})

		test('does not display read marker on the very last message', () => {
			messageProps.lastReadMessageId = 123
			messageProps.nextMessageId = null // last message

			const wrapper = mountMessage(messageProps)

			const marker = wrapper.find('.message-unread-marker')
			expect(marker.exists()).toBe(false)
		})
	})

	describe('actions', () => {
		beforeEach(() => {
			store = createStore(testStoreConfig)
		})

		test('does not render actions for temporary messages', async () => {
			messageProps.message.id = 'temp-123'

			const wrapper = mountMessage(messageProps)

			await wrapper.find('.message').trigger('mouseover')
			expect(wrapper.findComponent(MessageButtonsBar).exists()).toBe(false)
		})

		test('does not render actions for deleted messages', async () => {
			messageProps.message.messageType = MESSAGE.TYPE.COMMENT_DELETED

			const wrapper = mountMessage(messageProps)

			await wrapper.find('.message').trigger('mouseover')
			expect(wrapper.findComponent(MessageButtonsBar).exists()).toBe(false)
		})

		test('Buttons bar is rendered on mouse over', async () => {
			messageProps.message.sendingFailure = 'timeout'
			const wrapper = mountMessage(messageProps)

			// Initial state
			expect(wrapper.findComponent(MessageButtonsBar).exists()).toBe(false)

			// Mouseover
			await wrapper.find('.message').trigger('mouseover')
			expect(wrapper.findComponent(MessageButtonsBar).exists()).toBe(true)

			// Actions are rendered with MessageButtonsBar
			const actionThumbnail = wrapper.findAllComponents(NcButton).at(-1)
			expect(actionThumbnail.exists()).toBe(true)
			await actionThumbnail.find('button').trigger('click')
			expect(wrapper.findComponent(NcActions).exists()).toBe(true)

			// Mouseleave
			await wrapper.find('.message').trigger('mouseleave')
			await wrapper.findComponent(NcActions).vm.$emit('close')

			expect(wrapper.findComponent(MessageButtonsBar).exists()).toBe(false)
		})

		test('Buttons bar is rendered while the follow-up emoji picker is open', async () => {
			messageProps.message.reactions = { '👍': 1 }
			store.dispatch('processMessage', { token: TOKEN, message: messageProps.message })
			const wrapper = mountMessage(messageProps)
			const reactionsWrapper = wrapper.findComponent(ReactionsWrapper)

			await reactionsWrapper.vm.$emit('update:isEmojiPickerOpen', true)
			expect(wrapper.findComponent(MessageButtonsBar).exists()).toBe(true)
			expect(reactionsWrapper.props('showControls')).toBe(true)
			expect(reactionsWrapper.props('isEmojiPickerOpen')).toBe(true)
			expect(wrapper.findComponent(MessageButtonsBar).props('isEmojiPickerOpen')).toBe(false)

			// Reopened before the closing transition ended
			await reactionsWrapper.vm.$emit('update:isEmojiPickerOpen', true)
			expect(wrapper.findComponent(MessageButtonsBar).exists()).toBe(true)

			await reactionsWrapper.vm.$emit('update:isEmojiPickerOpen', false)
			expect(wrapper.findComponent(MessageButtonsBar).exists()).toBe(false)
			expect(reactionsWrapper.props('showControls')).toBe(false)
		})

		test('Buttons bar is hidden when the last reaction is removed while the follow-up emoji picker is open', async () => {
			messageProps.message.reactions = { '👍': 1 }
			store.dispatch('processMessage', { token: TOKEN, message: messageProps.message })
			const wrapper = mountMessage(messageProps)

			await wrapper.findComponent(ReactionsWrapper).vm.$emit('update:isEmojiPickerOpen', true)
			expect(wrapper.findComponent(MessageButtonsBar).exists()).toBe(true)

			await wrapper.setProps({ message: { ...messageProps.message, reactions: {} } })
			await flushPromises()
			expect(wrapper.findComponent(ReactionsWrapper).exists()).toBe(false)
			expect(wrapper.findComponent(MessageButtonsBar).exists()).toBe(false)
		})
	})

	describe('context menu', () => {
		beforeEach(() => {
			store = createStore(testStoreConfig)
			messageProps.message.sendingFailure = 'timeout'
		})

		test('opens the actions menu on right-click', async () => {
			const wrapper = mountMessage(messageProps)

			const event = new MouseEvent('contextmenu', { bubbles: true, cancelable: true })
			wrapper.find('.message').element.dispatchEvent(event)
			await flushPromises()

			expect(event.defaultPrevented).toBe(true)
			expect(wrapper.findComponent(NcActions).exists()).toBe(true)
		})

		test('keeps the native menu when holding Shift', async () => {
			const wrapper = mountMessage(messageProps)

			const event = new MouseEvent('contextmenu', { bubbles: true, cancelable: true, shiftKey: true })
			wrapper.find('.message').element.dispatchEvent(event)
			await flushPromises()

			expect(event.defaultPrevented).toBe(false)
			expect(wrapper.findComponent(NcActions).exists()).toBe(false)
		})

		test('keeps the native menu when the actions menu is already open', async () => {
			const wrapper = mountMessage(messageProps)
			const message = wrapper.find('.message').element

			message.dispatchEvent(new MouseEvent('contextmenu', { bubbles: true, cancelable: true }))
			await flushPromises()
			expect(wrapper.findComponent(NcActions).exists()).toBe(true)

			const event = new MouseEvent('contextmenu', { bubbles: true, cancelable: true })
			message.dispatchEvent(event)
			await flushPromises()

			expect(event.defaultPrevented).toBe(false)
		})

		test('closes the actions menu on right-click outside of the message', async () => {
			const wrapper = mountMessage(messageProps)

			wrapper.find('.message').element.dispatchEvent(new MouseEvent('contextmenu', { bubbles: true, cancelable: true }))
			await flushPromises()
			expect(wrapper.findComponent(NcActions).exists()).toBe(true)

			document.body.dispatchEvent(new MouseEvent('contextmenu', { bubbles: true, cancelable: true }))
			await flushPromises()

			expect(wrapper.findComponent(NcActions).exists()).toBe(false)
		})

		test('closes the reactions menu on right-click outside of the message', async () => {
			const wrapper = mountMessage(messageProps)
			wrapper.vm.isReactionsMenuOpen = true
			await flushPromises()

			document.body.dispatchEvent(new MouseEvent('contextmenu', { bubbles: true, cancelable: true }))
			await flushPromises()

			expect(wrapper.vm.isReactionsMenuOpen).toBe(false)
		})

		test('keeps the native menu on links', async () => {
			const wrapper = mountMessage(messageProps)
			const link = document.createElement('a')
			wrapper.find('.message-body').element.appendChild(link)

			const event = new MouseEvent('contextmenu', { bubbles: true, cancelable: true })
			link.dispatchEvent(event)
			await flushPromises()

			expect(event.defaultPrevented).toBe(false)
			expect(wrapper.findComponent(NcActions).exists()).toBe(false)
		})

		test('does not open the menu for deleted messages', async () => {
			messageProps.message.messageType = MESSAGE.TYPE.COMMENT_DELETED
			const wrapper = mountMessage(messageProps)

			const event = new MouseEvent('contextmenu', { bubbles: true, cancelable: true })
			wrapper.find('.message').element.dispatchEvent(event)
			await flushPromises()

			expect(event.defaultPrevented).toBe(false)
			expect(wrapper.findComponent(NcActions).exists()).toBe(false)
		})
	})

	describe('delete action', () => {
		test('deletes message', async () => {
			let resolveDeleteMessage
			const deleteMessage = vi.fn().mockReturnValue(new Promise((resolve, reject) => {
				resolveDeleteMessage = resolve
			}))
			testStoreConfig.modules.messagesStore.actions.deleteMessage = deleteMessage
			store = createStore(testStoreConfig)

			// need to mock the date to be within 6h
			vi.useFakeTimers().setSystemTime(new Date('2020-05-07T10:00:00'))

			const wrapper = mountMessage(messageProps)

			// Hover the messages in order to render the MessageButtonsBar component
			await wrapper.find('.message').trigger('mouseover')
			expect(wrapper.findComponent(MessageButtonsBar).exists()).toBe(true)

			wrapper.findComponent(MessageButtonsBar).vm.$emit('delete')

			expect(deleteMessage).toHaveBeenCalledWith(expect.anything(), {
				token: TOKEN,
				id: 123,
				placeholder: expect.anything(),
			})

			await flushPromises()
			expect(wrapper.vm.isDeleting).toBe(true)
			expect(wrapper.find('.icon-loading-small').exists()).toBe(true)

			resolveDeleteMessage(200)
			await flushPromises()

			expect(wrapper.vm.isDeleting).toBe(false)
			expect(wrapper.find('.icon-loading-small').exists()).toBe(false)

			vi.useRealTimers()
		})

		test('deletes all messages of a combined file message', async () => {
			const deleteMessage = vi.fn().mockResolvedValue(200)
			testStoreConfig.modules.messagesStore.actions.deleteMessage = deleteMessage
			store = createStore(testStoreConfig)

			vi.useFakeTimers().setSystemTime(new Date('2020-05-07T10:00:00'))

			messageProps.message.combinedMessageIds = [121, 122, 123]
			const wrapper = mountMessage(messageProps)

			await wrapper.find('.message').trigger('mouseover')
			wrapper.findComponent(MessageButtonsBar).vm.$emit('delete')
			await flushPromises()

			expect(deleteMessage).toHaveBeenCalledTimes(3)
			for (const id of [121, 122, 123]) {
				expect(deleteMessage).toHaveBeenCalledWith(expect.anything(), {
					token: TOKEN,
					id,
					placeholder: expect.anything(),
				})
			}
			expect(wrapper.vm.isDeleting).toBe(false)
			expect(showSuccess).toHaveBeenCalled()

			vi.useRealTimers()
		})

		test('shows an error when one message of a combined file message fails to delete', async () => {
			const deleteMessage = vi.fn()
				.mockResolvedValueOnce(200)
				.mockRejectedValueOnce({ response: { status: 400 } })
				.mockResolvedValueOnce(200)
			testStoreConfig.modules.messagesStore.actions.deleteMessage = deleteMessage
			store = createStore(testStoreConfig)

			vi.useFakeTimers().setSystemTime(new Date('2020-05-07T10:00:00'))

			messageProps.message.combinedMessageIds = [121, 122, 123]
			const wrapper = mountMessage(messageProps)

			await wrapper.find('.message').trigger('mouseover')
			wrapper.findComponent(MessageButtonsBar).vm.$emit('delete')
			await flushPromises()

			expect(deleteMessage).toHaveBeenCalledTimes(3)
			expect(showError).toHaveBeenCalledWith('Message could not be deleted because it is too old')
			expect(showSuccess).not.toHaveBeenCalled()
			expect(wrapper.vm.isDeleting).toBe(false)

			vi.useRealTimers()
		})
	})

	describe('status', () => {
		beforeEach(() => {
			store = createStore(testStoreConfig)
		})

		test('lets user retry sending a timed out message', async () => {
			messageProps.message.sendingFailure = 'timeout'
			const wrapper = mountMessage(messageProps)

			await wrapper.find('.message-body').trigger('mouseover')
			expect(wrapper.findComponent(MessageButtonsBar).exists()).toBe(true)

			const reloadButton = wrapper.find('.sending-failed')
			expect(reloadButton.exists()).toBe(true)

			await reloadButton.trigger('mouseover')

			const reloadNcButton = wrapper.findComponent(NcButton)
			expect(reloadNcButton.exists()).toBe(true)

			const retryEvent = vi.fn()
			EventBus.on('retry-message', retryEvent)

			await reloadNcButton.vm.$emit('click')

			expect(retryEvent).toHaveBeenCalledWith(123)
		})

		test('displays the message already with a spinner while sending it', () => {
			messageProps.message.id = 'temp-123'
			const wrapper = mountMessage(messageProps)
			const message = wrapper.findComponent(NcRichText)
			expect(message.text()).toBe('test message')

			expect(wrapper.find('.icon-loading-small').exists()).toBe(true)
		})

		test('displays icon when message was read by everyone', () => {
			conversationProps.lastCommonReadMessage = 123
			const wrapper = mountMessage(messageProps)

			expect(wrapper.findComponent(IconCheck).exists()).toBe(false)
			expect(wrapper.findComponent(IconCheckAll).exists()).toBe(true)
		})

		test('displays sent icon when own message was sent', () => {
			conversationProps.lastCommonReadMessage = 0
			const wrapper = mountMessage(messageProps)

			expect(wrapper.findComponent(IconCheck).exists()).toBe(true)
			expect(wrapper.findComponent(IconCheckAll).exists()).toBe(false)
		})

		test('does not displays check icon for other people\'s messages', () => {
			conversationProps.lastCommonReadMessage = 123
			messageProps.message.actorId = 'user-id-2'
			messageProps.message.actorType = ATTENDEE.ACTOR_TYPE.USERS
			messageProps.isSelfActor = false
			const wrapper = mountMessage(messageProps)

			expect(wrapper.findComponent(IconCheck).exists()).toBe(false)
			expect(wrapper.findComponent(IconCheckAll).exists()).toBe(false)
		})
	})
})
