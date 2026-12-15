/*!
 * SPDX-FileCopyrightText: 2021 Nextcloud GmbH and Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

import { showError, showSuccess } from '@nextcloud/dialogs'
import { flushPromises, mount } from '@vue/test-utils'
import { cloneDeep } from 'es-toolkit'
import { afterEach, beforeEach, describe, expect, it, test, vi } from 'vitest'
import { createStore } from 'vuex'
import NcActions from '@nextcloud/vue/components/NcActions'
import NcListItem from '@nextcloud/vue/components/NcListItem'
import IconArchiveOutline from 'vue-material-design-icons/ArchiveOutline.vue'
import IconBellOffOutline from 'vue-material-design-icons/BellOffOutline.vue'
import IconBellSleepOutline from 'vue-material-design-icons/BellSleepOutline.vue'
import IconFileOutline from 'vue-material-design-icons/FileOutline.vue'
import IconVideo from 'vue-material-design-icons/Video.vue'
import ConversationIcon from '../../ConversationIcon.vue'
import ConversationItem from './ConversationItem.vue'
import router from '../../../__mocks__/router.js'
import { ATTENDEE, CONVERSATION, MESSAGE, PARTICIPANT } from '../../../constants.ts'
import { leaveConversation } from '../../../services/participantsService.js'
import storeConfig from '../../../store/storeConfig.js'
import { findNcActionButton } from '../../../test-helpers.js'
import { convertToUnix } from '../../../utils/formattedTime.ts'

vi.mock('../../../services/participantsService', () => ({
	leaveConversation: vi.fn(),
}))

vi.mock('@nextcloud/vue/functions/dialog', () => ({
	spawnDialog: vi.fn().mockResolvedValue(true),
}))

const ComponentStub = {
	template: '<div><slot /></div>',
	methods: {
		clearFocusTrap() {},
	},
}

describe('ConversationItem.vue', () => {
	const TOKEN = 'XXTOKENXX'
	let store
	let testStoreConfig
	let item
	let compact
	let messagesMock

	/**
	 * Shared function to mount component
	 */
	function mountConversation(isSearchResult = false, showArchivedIndicator = false) {
		return mount(ConversationItem, {
			global: {
				plugins: [router, store],
				stubs: {
					NcModal: ComponentStub,
					NcPopover: ComponentStub,
				},
			},

			props: {
				isSearchResult,
				item,
				compact,
				showArchivedIndicator,
			},
		})
	}

	beforeEach(() => {
		testStoreConfig = cloneDeep(storeConfig)
		messagesMock = vi.fn().mockReturnValue({})
		testStoreConfig.modules.messagesStore.getters.messages = () => messagesMock
		store = createStore(testStoreConfig)

		// common defaults
		item = {
			token: TOKEN,
			actorId: 'actor-id-1',
			actorType: ATTENDEE.ACTOR_TYPE.USERS,
			participants: [
			],
			participantType: PARTICIPANT.TYPE.USER,
			unreadMessages: 0,
			unreadMention: false,
			objectType: '',
			type: CONVERSATION.TYPE.GROUP,
			displayName: 'conversation one',
			isFavorite: false,
			isArchived: false,
			isSensitive: false,
			lastMessage: {
				actorId: 'user-id-alice',
				actorDisplayName: 'Alice Wonderland',
				actorType: ATTENDEE.ACTOR_TYPE.USERS,
				message: 'hello',
				messageParameters: {},
				systemMessage: '',
				timestamp: 100,
			},
			canLeaveConversation: true,
			canDeleteConversation: true,
		}
	})

	afterEach(() => {
		vi.clearAllMocks()
	})

	test('renders conversation entry', () => {
		const wrapper = mountConversation(false)

		const el = wrapper.findComponent(NcListItem)
		expect(el.exists()).toBe(true)
		expect(el.props('name')).toBe('conversation one')

		const icon = el.findComponent(ConversationIcon)
		expect(icon.props('item')).toStrictEqual(item)
	})

	test('renders call indicator before the name during a call', () => {
		item.hasCall = true
		const wrapper = mountConversation(false)

		const name = wrapper.findComponent(NcListItem)
		expect(name.findComponent(IconVideo).exists()).toBe(true)
		expect(name.text()).toContain('Call in progress')
		expect(wrapper.findComponent(ConversationIcon).text()).not.toContain('Call in progress')
	})

	test('renders no call indicator without a call', () => {
		const wrapper = mountConversation(false)

		expect(wrapper.findComponent(IconVideo).exists()).toBe(false)
	})

	test('renders voice room indicator before the name without a call', () => {
		item.attributes = CONVERSATION.ATTRIBUTE.VOICE_ROOM
		const wrapper = mountConversation(false)

		const name = wrapper.find('.list-item-content__name')
		expect(name.findComponent(IconVideo).exists()).toBe(false)
		expect(name.text()).toContain('Voice room')
	})

	test('renders call indicator instead of voice room indicator during a call', () => {
		item.attributes = CONVERSATION.ATTRIBUTE.VOICE_ROOM
		item.hasCall = true
		const wrapper = mountConversation(false)

		const name = wrapper.find('.list-item-content__name')
		expect(name.findComponent(IconVideo).exists()).toBe(true)
		expect(name.text()).not.toContain('Voice room')
	})

	describe('notifications off indicator', () => {
		afterEach(() => {
			compact = undefined
		})

		test('renders indicator in details when notifications are off', () => {
			item.notificationLevel = PARTICIPANT.NOTIFY.NEVER
			const wrapper = mountConversation(false)

			const details = wrapper.find('.list-item-details__details')
			expect(details.findComponent(IconBellOffOutline).exists()).toBe(true)
			expect(details.text()).toContain('Notifications off')
		})

		test('renders indicator after the name in compact mode', () => {
			item.notificationLevel = PARTICIPANT.NOTIFY.NEVER
			compact = true
			const wrapper = mountConversation(false)

			const name = wrapper.find('.list-item-content__name')
			expect(name.findComponent(IconBellOffOutline).exists()).toBe(true)
			expect(name.text()).toContain('Notifications off')
		})

		test('renders paused indicator when temporarily muted', () => {
			item.notificationLevel = PARTICIPANT.NOTIFY.ALWAYS
			item.muteUntil = convertToUnix(Date.now()) + 3600
			const wrapper = mountConversation(false)

			const details = wrapper.find('.list-item-details__details')
			expect(details.findComponent(IconBellSleepOutline).exists()).toBe(true)
			expect(details.findComponent(IconBellOffOutline).exists()).toBe(false)
			expect(details.text()).toContain('Notifications paused')
		})

		test('renders paused indicator when off and temporarily muted', () => {
			item.notificationLevel = PARTICIPANT.NOTIFY.NEVER
			item.muteUntil = convertToUnix(Date.now()) + 3600
			const wrapper = mountConversation(false)

			const details = wrapper.find('.list-item-details__details')
			expect(details.findComponent(IconBellSleepOutline).exists()).toBe(true)
			expect(details.findComponent(IconBellOffOutline).exists()).toBe(false)
		})

		test('renders no indicator when mute has expired', () => {
			item.notificationLevel = PARTICIPANT.NOTIFY.ALWAYS
			item.muteUntil = convertToUnix(Date.now()) - 60
			const wrapper = mountConversation(false)

			expect(wrapper.find('.list-item-details__details').findComponent(IconBellSleepOutline).exists()).toBe(false)
		})

		test('renders no indicator when notifications are on', () => {
			item.notificationLevel = PARTICIPANT.NOTIFY.ALWAYS
			const wrapper = mountConversation(false)

			expect(wrapper.find('.list-item-content__name').findComponent(IconBellOffOutline).exists()).toBe(false)
			expect(wrapper.find('.list-item-details__details').findComponent(IconBellOffOutline).exists()).toBe(false)
		})
	})

	describe('archived indicator', () => {
		beforeEach(() => {
			item.isArchived = true
		})

		test('renders indicator in details when requested', () => {
			const wrapper = mountConversation(false, true)

			const details = wrapper.find('.list-item-details__details')
			expect(details.findComponent(IconArchiveOutline).exists()).toBe(true)
			expect(details.text()).toContain('Archived')
		})

		test('renders no indicator when not requested', () => {
			const wrapper = mountConversation(false)

			expect(wrapper.find('.list-item-details__details').findComponent(IconArchiveOutline).exists()).toBe(false)
		})
	})

	describe('displayed subname', () => {
		/**
		 * @param {object} item Conversation data
		 * @param {string} expectedText Expected subname of the conversation item
		 * @param {boolean} isSearchResult Whether or not the item is a search result (has no … menu)
		 */
		async function testConversationLabel(item, expectedText, isSearchResult = false) {
			const wrapper = mountConversation(isSearchResult)
			await flushPromises()

			const el = wrapper.find('.conversation__subname')
			expect(el.exists()).toBeTruthy()
			expect(el.text()).toMatch(expectedText)
			return wrapper
		}

		test('display joining conversation message when not joined yet', async () => {
			item.actorId = null
			await testConversationLabel(item, 'Joining conversation …')
		})

		test('displays nothing when there is no last chat message', async () => {
			delete item.lastMessage
			await testConversationLabel(item, 'No messages')
		})

		describe('author name', () => {
			// items are padded from each other visually
			test('displays last chat message with shortened author name', async () => {
				await testConversationLabel(item, 'Alice:hello')
			})

			test('displays last chat message with author name if no space in name', async () => {
				item.lastMessage.actorDisplayName = 'Bob'
				await testConversationLabel(item, 'Bob:hello')
			})

			test('displays own last chat message with "You" as author', async () => {
				item.lastMessage.actorId = 'actor-id-1'

				await testConversationLabel(item, 'You:hello')
			})

			test('displays last system message without author', async () => {
				item.lastMessage.message = 'Alice has joined the call'
				item.lastMessage.systemMessage = MESSAGE.SYSTEM_TYPE.CALL_JOINED

				await testConversationLabel(item, 'Alice has joined the call')
			})

			test('displays last message without author in one to one conversations', async () => {
				item.type = CONVERSATION.TYPE.ONE_TO_ONE
				await testConversationLabel(item, 'hello')
			})

			test('displays own last message with "You" author in one to one conversations', async () => {
				item.type = CONVERSATION.TYPE.ONE_TO_ONE
				item.lastMessage.actorId = 'actor-id-1'

				await testConversationLabel(item, 'You:hello')
			})

			test('displays last guest message with default author when none set', async () => {
				item.type = CONVERSATION.TYPE.PUBLIC
				item.lastMessage.actorDisplayName = ''
				item.lastMessage.actorType = ATTENDEE.ACTOR_TYPE.GUESTS

				await testConversationLabel(item, 'Guest:hello')
			})

			test('displays description for search results', async () => {
				// search results have no actor id
				item.actorId = null
				item.description = 'This is a description'
				await testConversationLabel(item, 'This is a description', true)
			})
		})

		test('replaces placeholders in rich object of last message', async () => {
			item.lastMessage.message = '{file}'
			item.lastMessage.messageParameters = {
				file: {
					name: 'filename.jpg',
				},
			}
			const wrapper = await testConversationLabel(item, 'Alice:filename.jpg')
			expect(wrapper.findComponent(IconFileOutline).exists()).toBeTruthy()
		})

		test('hides subname for sensitive conversations', () => {
			item.isSensitive = true

			const wrapper = mountConversation(false)

			const el = wrapper.find('.conversation__subname')
			expect(el.exists()).toBe(false)
		})
	})

	describe('last message timestamp', () => {
		beforeEach(() => {
			const mockDate = new Date('2026-08-01T12:00:00')
			vi.useFakeTimers().setSystemTime(mockDate)
		})

		afterEach(() => {
			vi.useRealTimers()
			compact = undefined
		})

		const TEST_CASES = [
			['2026-08-01T11:00:00', '2026-08-01T11:00:00', '11:00 AM'],
			['2026-07-31T12:00:00', '2026-07-31T12:00:00', 'Fri'],
			['2026-07-24T12:00:00', '2026-07-24T12:00:00', 'Jul 24'],
			['2025-12-24T12:00:00', '2025-12-24T12:00:00', 'Dec 24, 2025'],
			// Federated conversations - check activity
			[undefined, '2026-07-30T12:00:00', 'Thu'],
			// Fallback
			[0, 0, ''],
			[undefined, undefined, ''],
		]

		it.each(TEST_CASES)(
			'should render correct timestamp for %s',
			(message, activity, output) => {
				item.lastMessage.timestamp = message && convertToUnix(new Date(message))
				item.lastActivity = activity && convertToUnix(new Date(activity))

				const wrapper = mountConversation(false)

				const el = wrapper.findComponent(NcListItem)
				expect(el.exists()).toBe(true)
				expect(el.props('details')).toBe(output)
			},
		)

		test('does not render timestamp in compact mode', () => {
			compact = true
			const wrapper = mountConversation(false)

			const el = wrapper.findComponent(NcListItem)
			expect(el.exists()).toBe(true)
			expect(el.props('details')).toBe('')
		})
	})

	describe('unread messages counter', () => {
		/**
		 * @param {object} item Conversation data
		 * @param {string} expectedCounterText The expected unread counter
		 * @param {boolean} expectedOutlined The expected outlined counter
		 * @param {boolean} expectedHighlighted Whether or not the unread counter is highlighted with primary color
		 */
		function testCounter(item, expectedCounterText, expectedOutlined, expectedHighlighted) {
			const wrapper = mountConversation(false)

			const el = wrapper.findComponent(NcListItem)
			expect(el.exists()).toBe(true)

			expect(el.props('counterNumber')).toBe(expectedCounterText)
			if (expectedOutlined) {
				expect(el.props('counterType')).toBe('outlined')
			}
			if (expectedHighlighted) {
				expect(el.props('counterType')).toBe('highlighted')
			}
		}

		test('renders unread messages counter', () => {
			item.unreadMessages = 5
			item.unreadMention = false
			item.unreadMentionDirect = false
			testCounter(item, 5, false, false)
		})
		test('renders unread mentions highlighted for non one-to-one conversations', () => {
			item.unreadMessages = 5
			item.unreadMention = true
			item.unreadMentionDirect = true
			testCounter(item, 5, false, true)
		})
		test('renders group mentions outlined for non one-to-one conversations', () => {
			item.unreadMessages = 5
			item.unreadMention = true
			item.unreadMentionDirect = false
			testCounter(item, 5, true, false)
		})
		test('renders unread mentions always highlighted for one-to-one conversations', () => {
			item.unreadMessages = 5
			item.unreadMention = false
			item.unreadMentionDirect = false
			item.type = CONVERSATION.TYPE.ONE_TO_ONE
			testCounter(item, 5, false, true)
		})

		test('does not render counter when no unread messages', () => {
			const wrapper = mountConversation(false)

			const el = wrapper.findComponent(NcListItem)
			expect(el.exists()).toBe(true)

			expect(el.vm.$slots.counter).not.toBeDefined()
		})
	})

	describe('context menu', () => {
		/**
		 * @param {Element} element The element to right-click
		 * @param {object} options Additional MouseEvent options
		 */
		async function rightClick(element, options = {}) {
			const event = new MouseEvent('contextmenu', { bubbles: true, cancelable: true, ...options })
			element.dispatchEvent(event)
			await flushPromises()
			return event
		}

		test('opens the actions menu on right-click', async () => {
			const wrapper = mountConversation(false)

			const event = await rightClick(wrapper.find('a').element)

			expect(event.defaultPrevented).toBe(true)
			expect(wrapper.findComponent(NcActions).vm.opened).toBe(true)
		})

		test('keeps the native menu when holding Shift', async () => {
			const wrapper = mountConversation(false)

			const event = await rightClick(wrapper.find('a').element, { shiftKey: true })

			expect(event.defaultPrevented).toBe(false)
			expect(wrapper.findComponent(NcActions).exists()).toBe(false)
		})

		test('keeps the native menu when the actions menu is already open', async () => {
			const wrapper = mountConversation(false)
			await rightClick(wrapper.find('a').element)

			const event = await rightClick(wrapper.find('a').element)

			expect(event.defaultPrevented).toBe(false)
			expect(wrapper.findComponent(NcActions).vm.opened).toBe(true)
		})

		test('closes the actions menu on right-click outside of the conversation', async () => {
			const wrapper = mountConversation(false)
			await rightClick(wrapper.find('a').element)

			await rightClick(document.body)

			expect(wrapper.findComponent(NcActions).exists()).toBe(false)
		})
	})

	describe('actions and routing', () => {
		test('change route on click event', async () => {
			await router.isReady()
			const wrapper = mountConversation(false)

			const el = wrapper.findComponent(NcListItem)
			expect(el.exists()).toBe(true)

			await el.find('a').trigger('click')
			await flushPromises()

			expect(wrapper.vm.$route.name).toBe('conversation')
			expect(wrapper.vm.$route.params).toStrictEqual({ token: TOKEN })
		})

		/**
		 * @param {string} actionName The name of the action to shallow
		 */
		async function shallowMountAndGetAction(actionName) {
			store = createStore(testStoreConfig)
			const wrapper = mountConversation(false)

			const el = wrapper.findComponent(NcListItem)
			expect(el.exists()).toBe(true)
			await el.find('a').trigger('focus')

			return findNcActionButton(el, actionName)
		}

		/**
		 * @param {string} actionName The name of the action to click
		 */
		async function mountAndOpenDialog(actionName) {
			const wrapper = mountConversation(false)
			const el = wrapper.findComponent(NcListItem)
			await el.find('a').trigger('focus')

			const action = findNcActionButton(el, actionName)
			expect(action.exists()).toBeTruthy()

			await action.find('button').trigger('click')
			// wait for dialog promise to be resolved
			await flushPromises()
		}

		describe('leaving conversation', () => {
			let actionHandler

			beforeEach(() => {
				leaveConversation.mockResolvedValue()
				actionHandler = vi.fn().mockResolvedValueOnce()
				testStoreConfig.modules.participantsStore.actions.removeCurrentUserFromConversation = actionHandler
				testStoreConfig.modules.conversationsStore.actions.toggleArchive = actionHandler
				store = createStore(testStoreConfig)
			})

			test('leaves conversation when confirmed', async () => {
				// Act
				await mountAndOpenDialog('Leave conversation')

				// Assert
				expect(actionHandler).toHaveBeenCalledWith(expect.anything(), { token: TOKEN })
			})

			test('hides "leave conversation" action when not allowed', async () => {
				item.canLeaveConversation = false

				const action = await shallowMountAndGetAction('Leave conversation')
				expect(action.exists()).toBe(false)
			})

			test('errors with notification when a new moderator is required before leaving', async () => {
				// Arrange
				actionHandler = vi.fn().mockRejectedValueOnce({ response: { status: 400 } })
				testStoreConfig.modules.participantsStore.actions.removeCurrentUserFromConversation = actionHandler
				store = createStore(testStoreConfig)

				// Act
				await mountAndOpenDialog('Leave conversation')

				// Assert
				expect(actionHandler).toHaveBeenCalledWith(expect.anything(), { token: TOKEN })
				expect(showError).toHaveBeenCalledWith(expect.stringContaining('promote'))
			})
		})

		describe('deleting conversation', () => {
			let actionHandler

			beforeEach(() => {
				vi.spyOn(router, 'push')
				actionHandler = vi.fn().mockResolvedValueOnce()
				testStoreConfig.modules.conversationsStore.actions.deleteConversationFromServer = actionHandler
				store = createStore(testStoreConfig)
			})

			test('deletes conversation when confirmed', async () => {
				// Act
				await mountAndOpenDialog('Delete conversation')

				// Assert
				expect(actionHandler).toHaveBeenCalledWith(expect.anything(), { token: TOKEN })
				expect(router.push).not.toHaveBeenCalled()
			})

			test('hides "delete conversation" action when not allowed', async () => {
				item.canDeleteConversation = false

				const action = await shallowMountAndGetAction('Delete conversation')
				expect(action.exists()).toBe(false)
			})
		})

		test('copies link conversation', async () => {
			store = createStore(testStoreConfig)
			const copyTextMock = vi.fn().mockResolvedValueOnce()
			const wrapper = mountConversation(false)

			Object.assign(navigator, {
				clipboard: {
					writeText: copyTextMock,
				},
			})

			const el = wrapper.findComponent(NcListItem)
			expect(el.exists()).toBe(true)
			await el.find('a').trigger('focus')

			const action = findNcActionButton(el, 'Copy link')
			expect(action.exists()).toBe(true)

			await action.find('button').trigger('click')

			await action.vm.$nextTick()

			expect(copyTextMock).toHaveBeenCalledWith('http://localhost/nc-webroot/call/XXTOKENXX')
			expect(showSuccess).toHaveBeenCalled()
		})
		test('sets favorite', async () => {
			const toggleFavoriteAction = vi.fn().mockResolvedValueOnce()
			testStoreConfig.modules.conversationsStore.actions.toggleFavorite = toggleFavoriteAction
			store = createStore(testStoreConfig)

			const wrapper = mountConversation(false)

			const el = wrapper.findComponent(NcListItem)
			expect(el.exists()).toBe(true)
			await el.find('a').trigger('focus')

			const action = findNcActionButton(el, 'Add to favorites')
			expect(action.exists()).toBe(true)

			expect(findNcActionButton(el, 'Remove from favorites').exists()).toBe(false)

			await action.find('button').trigger('click')

			expect(toggleFavoriteAction).toHaveBeenCalledWith(expect.anything(), item)
		})

		test('unsets favorite', async () => {
			const toggleFavoriteAction = vi.fn().mockResolvedValueOnce()
			testStoreConfig.modules.conversationsStore.actions.toggleFavorite = toggleFavoriteAction

			item.isFavorite = true
			store = createStore(testStoreConfig)

			const wrapper = mountConversation(false)

			const el = wrapper.findComponent(NcListItem)
			expect(el.exists()).toBe(true)
			await el.find('a').trigger('focus')

			const action = findNcActionButton(el, 'Remove from favorites')
			expect(action.exists()).toBe(true)

			expect(findNcActionButton(el, 'Add to favorites').exists()).toBe(false)

			await action.find('button').trigger('click')

			expect(toggleFavoriteAction).toHaveBeenCalledWith(expect.anything(), item)
		})
		test('marks conversation as unread', async () => {
			const markConversationUnreadAction = vi.fn().mockResolvedValueOnce()
			testStoreConfig.modules.conversationsStore.actions.markConversationUnread = markConversationUnreadAction

			const action = await shallowMountAndGetAction('Mark as unread')
			expect(action.exists()).toBe(true)

			await action.find('button').trigger('click')

			expect(markConversationUnreadAction).toHaveBeenCalledWith(expect.anything(), { token: item.token })
		})
		test('marks conversation as read', async () => {
			const clearLastReadMessageAction = vi.fn().mockResolvedValueOnce()
			testStoreConfig.modules.conversationsStore.actions.clearLastReadMessage = clearLastReadMessageAction

			item.unreadMessages = 1
			const action = await shallowMountAndGetAction('Mark as read')
			expect(action.exists()).toBe(true)

			await action.find('button').trigger('click')

			expect(clearLastReadMessageAction).toHaveBeenCalledWith(expect.anything(), { token: item.token })
		})
		test('does not show all actions for search result (open conversations)', async () => {
			store = createStore(testStoreConfig)
			const wrapper = mountConversation(true)

			const el = wrapper.findComponent(NcListItem)
			expect(el.exists()).toBe(true)
			await el.find('a').trigger('focus')

			// Join conversation and Copy link actions are intended
			expect(findNcActionButton(el, 'Join conversation').exists()).toBe(true)
			expect(findNcActionButton(el, 'Copy link').exists()).toBe(true)

			// But not default conversation actions
			expect(findNcActionButton(el, 'Add to favorites').exists()).toBe(false)
			expect(findNcActionButton(el, 'Remove from favorites').exists()).toBe(false)
		})
	})
})
