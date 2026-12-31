/*!
 * SPDX-FileCopyrightText: 2021 Nextcloud GmbH and Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

import { emit, subscribe, unsubscribe } from '@nextcloud/event-bus'
import { flushPromises, mount } from '@vue/test-utils'
import { cloneDeep } from 'es-toolkit'
import { createPinia, setActivePinia } from 'pinia'
import { afterEach, beforeEach, describe, expect, test, vi } from 'vitest'
import { reactive } from 'vue'
import { createStore } from 'vuex'
import LeftSidebar from './LeftSidebar.vue'
import router from '../../__mocks__/router.js'
import { CONVERSATION } from '../../constants.ts'
import BrowserStorage from '../../services/BrowserStorage.js'
import { localCapabilities } from '../../services/CapabilitiesManager.ts'
import { searchListedConversations } from '../../services/conversationsService.ts'
import { fetchTags } from '../../services/conversationTagsService.ts'
import { autocompleteQuery } from '../../services/coreService.ts'
import { EventBus } from '../../services/EventBus.ts'
import storeConfig from '../../store/storeConfig.js'
import { useActorStore } from '../../stores/actor.ts'
import { useChatExtrasStore } from '../../stores/chatExtras.ts'
import { useSettingsStore } from '../../stores/settings.ts'
import { useTokenStore } from '../../stores/token.ts'
import { findNcActionButton, findNcButton, generateOCSResponse } from '../../test-helpers.js'
import { requestTabLeadership } from '../../utils/requestTabLeadership.js'

vi.mock('../../utils/requestTabLeadership.js', { spy: true })
vi.mock('../../services/conversationsService', () => ({
	searchListedConversations: vi.fn(),
}))
vi.mock('../../services/conversationTagsService', () => ({
	fetchTags: vi.fn(() => generateOCSResponse({ payload: [] })),
}))
vi.mock('../../services/coreService', () => ({
	autocompleteQuery: vi.fn(),
	searchMessages: vi.fn(),
}))

// short-circuit debounce
vi.mock('debounce', () => ({
	default: vi.fn().mockImplementation((fn) => fn),
}))

describe('LeftSidebar.vue', () => {
	let store
	let testStoreConfig
	let conversationsListMock
	let conversationsInitialisedMock
	let fetchConversationsAction
	let addConversationAction
	let createOneToOneConversationAction

	const SEARCH_TERM = 'search'

	const ComponentStub = {
		template: '<div><slot /></div>',
	}

	const HAS_APP_NAVIGATION_KEY = Symbol.for('NcContent:setHasAppNavigation')
	const NC_ACTIONS_CLOSE_MENU = Symbol.for('NcActions:closeMenu')

	/**
	 * Shared function to mount component
	 */
	function mountComponent() {
		return mount(LeftSidebar, {
			global: {
				plugins: [router, store],
				stubs: {
					// to prevent user status fetching
					NcAvatar: true,
					// to prevent complex dialog logic
					NcActions: ComponentStub,
					NcModal: ComponentStub,
				},
				provide: {
					[HAS_APP_NAVIGATION_KEY]: () => {},
					[NC_ACTIONS_CLOSE_MENU]: () => {},
				},
			},
		})
	}

	beforeEach(() => {
		vi.useFakeTimers()

		setActivePinia(createPinia())
		const actorStore = useActorStore()

		localCapabilities.circles = {
			version: '33.0.0',
		}

		testStoreConfig = cloneDeep(storeConfig)

		// note: need a copy because the Vue modifies it when sorting
		conversationsListMock = vi.fn()
		conversationsInitialisedMock = vi.fn(() => true)
		fetchConversationsAction = vi.fn().mockReturnValue({ headers: {} })
		addConversationAction = vi.fn()
		createOneToOneConversationAction = vi.fn()
		actorStore.setCurrentUser({ uid: 'current-user' })
		testStoreConfig.modules.conversationsStore.getters.conversationsList = conversationsListMock
		testStoreConfig.modules.conversationsStore.getters.conversationsInitialised = conversationsInitialisedMock
		testStoreConfig.modules.conversationsStore.actions.fetchConversations = fetchConversationsAction
		testStoreConfig.modules.conversationsStore.actions.addConversation = addConversationAction
		testStoreConfig.modules.conversationsStore.actions.createOneToOneConversation = createOneToOneConversationAction

		store = createStore(testStoreConfig)
	})

	afterEach(() => {
		localCapabilities.spreed.config.conversations['can-create'] = true
		BrowserStorage.removeItem('recentTokens')
		vi.clearAllMocks()
	})

	describe('conversation list', () => {
		let conversationsList

		beforeEach(() => {
			conversationsList = [{
				id: 100,
				token: 't100',
				lastActivity: 100,
				isFavorite: false,
				isArchived: false,
				name: 'one',
				displayName: 'one',
			}, {
				id: 200,
				token: 't200',
				lastActivity: 80,
				isFavorite: false,
				isArchived: true,
				name: 'two',
				displayName: 'two',
			}, {
				id: 300,
				token: 't300',
				lastActivity: 120,
				isFavorite: true,
				isArchived: false,
				name: 'three',
				displayName: 'three',
			}]

			// note: need a copy because the Vue modifies it when sorting
			conversationsListMock.mockImplementation(() => cloneDeep(conversationsList))
		})

		test('fetches and renders conversation list initially', async () => {
			const conversationsReceivedEvent = vi.fn()
			EventBus.once('conversations-received', conversationsReceivedEvent)
			fetchConversationsAction.mockResolvedValueOnce()

			const wrapper = mountComponent()

			await requestTabLeadership()

			expect(fetchConversationsAction).toHaveBeenCalledWith(expect.anything(), expect.anything())

			expect(wrapper.vm.searchText).toBe('')

			expect(conversationsReceivedEvent).not.toHaveBeenCalled()

			// move on past the fetchConversation call
			await flushPromises()

			const normalConversationsList = conversationsList.filter((conversation) => !conversation.isArchived)
				.sort((a, b) => {
					if (a.isFavorite !== b.isFavorite) {
						return a.isFavorite ? -1 : 1
					}
					return b.lastActivity - a.lastActivity
				})
			const conversationListItems = wrapper.findAll('.conversation')
			expect(conversationListItems).toHaveLength(normalConversationsList.length)
			expect(conversationListItems.at(0).text()).toContain(normalConversationsList[0].displayName)
			expect(conversationListItems.at(1).text()).toContain(normalConversationsList[1].displayName)

			expect(conversationsReceivedEvent).toHaveBeenCalled()
		})

		test('re-fetches conversations every 30 seconds', async () => {
			const wrapper = mountComponent()

			await requestTabLeadership()

			expect(wrapper.exists()).toBeTruthy()
			expect(fetchConversationsAction).toHaveBeenCalled()

			fetchConversationsAction.mockClear()

			// move past async call
			await flushPromises()
			expect(fetchConversationsAction).not.toHaveBeenCalled()

			vi.advanceTimersByTime(15000)
			expect(fetchConversationsAction).not.toHaveBeenCalled()

			vi.advanceTimersByTime(20000)
			expect(fetchConversationsAction).toHaveBeenCalled()
		})

		test('re-fetches conversations when receiving bus event', async () => {
			const wrapper = mountComponent()

			await requestTabLeadership()

			expect(wrapper.exists()).toBeTruthy()
			expect(fetchConversationsAction).toHaveBeenCalled()

			fetchConversationsAction.mockClear()

			// move past async call
			await flushPromises()
			expect(fetchConversationsAction).not.toHaveBeenCalled()

			EventBus.emit('should-refresh-conversations', {})

			// note: debounce was short-circuited so no delay needed
			expect(fetchConversationsAction).toHaveBeenCalled()
		})

		describe('refresh status bar', () => {
			const refreshConversations = async () => {
				EventBus.emit('should-refresh-conversations', {})
				await flushPromises()
			}

			test.each([
				['unreachable', new Error('Network Error'), 'refresh-status--error', 'The server is not reachable.'],
				['failing', { response: { status: 500 } }, 'refresh-status--error', 'Could not refresh conversations.'],
				['maintenance', { response: { status: 503 } }, 'refresh-status--warning', 'The server is in maintenance mode.'],
			])('shows progress after one failed refresh and a message after two when %s', async (_, error, className, message) => {
				fetchConversationsAction.mockRejectedValueOnce(error)
				const wrapper = mountComponent()
				await requestTabLeadership()
				await flushPromises()

				expect(wrapper.find('.refresh-status').classes()).toContain('refresh-status--retrying')

				fetchConversationsAction.mockRejectedValueOnce(error)
				await refreshConversations()

				const statusBar = wrapper.find('.refresh-status')
				expect(statusBar.classes()).toContain(className)
				expect(statusBar.text()).toBe(message)

				fetchConversationsAction.mockResolvedValueOnce({ headers: {} })
				await refreshConversations()

				expect(wrapper.find('.refresh-status').exists()).toBe(false)
			})

			test('shows offline bar while the network is offline and refreshes once back online', async () => {
				const wrapper = mountComponent()
				await requestTabLeadership()
				await flushPromises()
				fetchConversationsAction.mockClear()

				emit('networkOffline', {})
				await flushPromises()

				const statusBar = wrapper.find('.refresh-status')
				expect(statusBar.classes()).toContain('refresh-status--offline')
				expect(statusBar.text()).toBe('You are offline.')

				emit('networkOnline', { success: true })
				await flushPromises()

				expect(fetchConversationsAction).toHaveBeenCalledOnce()
				expect(wrapper.find('.refresh-status').exists()).toBe(false)
			})

			test('forgets the failures from the offline time once back online', async () => {
				fetchConversationsAction.mockRejectedValueOnce(new Error('Network Error'))
				const wrapper = mountComponent()
				await requestTabLeadership()
				await flushPromises()
				fetchConversationsAction.mockRejectedValueOnce(new Error('Network Error'))
				await refreshConversations()
				emit('networkOffline', {})
				await flushPromises()

				fetchConversationsAction.mockReturnValueOnce(new Promise(() => {}))
				emit('networkOnline', { success: true })
				await flushPromises()

				expect(wrapper.find('.refresh-status').exists()).toBe(false)
			})
		})

		const tags = [
			{ id: 'fav', name: 'Favorites', type: 'favorites', sortOrder: 0, collapsed: false },
			{ id: 'tag1', name: 'Tag 1', type: 'custom', sortOrder: 1, collapsed: false },
			{ id: 'tag2', name: 'Tag 2', type: 'custom', sortOrder: 2, collapsed: false },
			{ id: 'other', name: 'Other', type: 'other', sortOrder: 3, collapsed: false },
		]

		describe('with conversation in several tag sections', () => {
			beforeEach(async () => {
				conversationsListMock.mockImplementation(() => [{
					id: 100,
					token: 't100',
					lastActivity: 100,
					isFavorite: true,
					isArchived: false,
					tagIds: ['tag1', 'tag2'],
					unreadMessages: 0,
					name: 'one',
					displayName: 'one',
				}])
				await router.push({ name: 'conversation', params: { token: 't100' } })
			})

			afterEach(async () => {
				BrowserStorage.removeItem('conversationTags')
				await router.push({ name: 'root' })
			})

			/**
			 * Map rendered list to { [tag name]: ['active' | 'item'] }
			 *
			 * @param {object} wrapper - mounted LeftSidebar
			 */
			function getRenderedSections(wrapper) {
				const names = tags.filter((tag) => tag.type !== 'other').map((tag) => tag.name)
				const sections = {}
				let current
				for (const element of wrapper.findAll('.tag-header, .conversation')) {
					if (element.classes('tag-header')) {
						current = names[Object.keys(sections).length]
						sections[current] = []
					} else {
						sections[current].push(element.classes('conversation--active') ? 'active' : 'item')
					}
				}
				return sections
			}

			test.each([
				[[false, false, false], { Favorites: ['active'], 'Tag 1': ['item'], 'Tag 2': ['item'] }],
				[[true, false, false], { Favorites: [], 'Tag 1': ['active'], 'Tag 2': ['item'] }],
				[[true, true, false], { Favorites: [], 'Tag 1': [], 'Tag 2': ['active'] }],
				[[false, true, true], { Favorites: ['active'], 'Tag 1': [], 'Tag 2': [] }],
				[[true, true, true], { Favorites: ['active'], 'Tag 1': [], 'Tag 2': [] }],
			])('shows active conversation once (collapsed: favorites, tag1, tag2 = %j)', async (collapsed, expected) => {
				fetchTags.mockReturnValueOnce(generateOCSResponse({
					payload: tags.map((tag, index) => ({ ...tag, collapsed: collapsed[index] ?? false })),
				}))

				const wrapper = mountComponent()
				await flushPromises()

				expect(getRenderedSections(wrapper)).toEqual(expected)
			})
		})

		describe('with a conversation tag missing in the store', () => {
			const knownTags = tags.filter((tag) => tag.id !== 'tag2')

			let conversations
			let clearLastReadMessageAction

			beforeEach(() => {
				// Unread conversation 'one' and favorite conversation 'three'
				conversations = reactive([
					{ ...conversationsList[0], unreadMessages: 1, tagIds: [] },
					{ ...conversationsList[2], unreadMessages: 0, tagIds: [] },
				])
				conversationsListMock.mockImplementation(() => conversations)
				clearLastReadMessageAction = vi.fn()
				testStoreConfig.modules.messagesStore.actions.clearLastReadMessage = clearLastReadMessageAction
				store = createStore(testStoreConfig)

				// Section counters are hidden with the default setting
				useSettingsStore().tagsShowUnread = CONVERSATION.TAGS_SHOW_UNREAD.NEVER
				// Later requests stay pending, so an endless refetch fails the test instead of hanging it
				fetchTags.mockReturnValue(new Promise(() => {}))
					.mockReturnValueOnce(generateOCSResponse({ payload: knownTags }))
			})

			afterEach(() => {
				fetchTags.mockReset().mockImplementation(() => generateOCSResponse({ payload: [] }))
				BrowserStorage.removeItem('conversationTags')
			})

			/**
			 * Map rendered list to section headers (with unread counter) and conversation names
			 *
			 * @param {object} wrapper - mounted LeftSidebar
			 */
			function getRenderedList(wrapper) {
				return wrapper.findAll('.tag-header, .conversation').map((element) => {
					if (!element.classes('tag-header')) {
						return element.findComponent({ name: 'NcListItem' }).props('name')
					}
					const counter = element.findComponent({ name: 'NcCounterBubble' })
					const name = element.findComponent({ name: 'NcAppNavigationItem' }).props('name')
					return counter.exists() ? `# ${name} (${counter.props('count')})` : `# ${name}`
				})
			}

			test.each([
				['in "Other" when no tag is known', ['tag2'], true, ['# Favorites', 'three', '# Other (1)', 'one']],
				['only in the known section when one tag is known', ['tag1', 'tag2'], true, ['# Favorites', 'three', '# Tag 1 (1)', 'one']],
				['in a plain list when there are no other sections', ['tag2'], false, ['three', 'one']],
			])('shows conversation %s', async (_, tagIds, isFavorite, expected) => {
				conversations[0].tagIds = tagIds
				conversations[1].isFavorite = isFavorite

				const wrapper = mountComponent()
				await flushPromises()

				expect(getRenderedList(wrapper)).toEqual(expected)
			})

			test('marks conversation as read from the "Other" section', async () => {
				conversations[0].tagIds = ['tag2']
				conversations.push({ ...conversationsList[0], id: 400, token: 't400', unreadMessages: 1, tagIds: ['tag1', 'tag2'] })

				const wrapper = mountComponent()
				await flushPromises()
				const otherHeader = wrapper.findAllComponents({ name: 'NcAppNavigationItem' })
					.find((header) => header.props('name') === 'Other')
				await findNcActionButton(otherHeader, 'Mark as read').find('button').trigger('click')

				expect(clearLastReadMessageAction.mock.calls.map(([, payload]) => payload)).toEqual([{ token: 't100' }])
			})

			test('fetches tags again and moves conversation to the section of its new tag', async () => {
				const wrapper = mountComponent()
				await flushPromises()
				expect(getRenderedList(wrapper)).toEqual(['# Favorites', 'three', '# Other (1)', 'one'])
				expect(fetchTags).toHaveBeenCalledTimes(1)

				fetchTags.mockReturnValueOnce(generateOCSResponse({ payload: tags }))
				conversations[0].tagIds = ['tag2']
				await flushPromises()

				expect(fetchTags).toHaveBeenCalledTimes(2)
				expect(getRenderedList(wrapper)).toEqual(['# Favorites', 'three', '# Tag 2 (1)', 'one'])
			})

			test('does not fetch tags on every refresh when the tag stays unknown', async () => {
				fetchTags.mockReturnValueOnce(generateOCSResponse({ payload: knownTags }))
				mountComponent()
				await flushPromises()

				conversations[0].tagIds = ['tag2']
				await flushPromises()
				expect(fetchTags).toHaveBeenCalledTimes(2)

				// Every refresh brings new arrays with the same IDs
				conversations[0].tagIds = ['tag2']
				await flushPromises()
				expect(fetchTags).toHaveBeenCalledTimes(2)
			})
		})

		describe('unread dot on the "Back to conversations" button', () => {
			afterEach(async () => {
				await router.push({ name: 'root' })
			})

			test('follows mentions and calls of the other, not archived conversations', async () => {
				const open = reactive({ ...conversationsList[0], notificationCalls: 1 })
				const other = reactive({ ...conversationsList[2], notificationCalls: 1 })
				conversationsListMock.mockImplementation(() => [open, other])
				await router.push({ name: 'conversation', params: { token: open.token } })

				const wrapper = mountComponent()
				vi.spyOn(useChatExtrasStore(), 'fetchFollowedThreadsList').mockResolvedValue()
				wrapper.vm.showThreadsList = true

				const hasDotWhen = async (conversation, changes) => {
					Object.assign(conversation, changes)
					await flushPromises()
					return wrapper.find('.archived-conversations-bubble').exists()
				}

				expect(await hasDotWhen(open, { unreadMention: true, hasCall: true })).toBe(false)
				expect(await hasDotWhen(other, { unreadMention: true })).toBe(true)
				expect(await hasDotWhen(other, { unreadMention: false })).toBe(false)
				expect(await hasDotWhen(other, { hasCall: true })).toBe(true)
				expect(await hasDotWhen(other, { isArchived: true })).toBe(false)
			})
		})

		describe('in a tab that is not the leader', () => {
			let restoreConversationsAction

			beforeEach(() => {
				vi.mocked(requestTabLeadership).mockReturnValueOnce(new Promise(() => {}))
				restoreConversationsAction = vi.fn()
				testStoreConfig.modules.conversationsStore.actions.restoreConversations = restoreConversationsAction
				store = createStore(testStoreConfig)
			})

			test('fetches conversations once when nothing was restored from browser storage', async () => {
				restoreConversationsAction.mockResolvedValueOnce(false)

				mountComponent()
				await flushPromises()

				expect(fetchConversationsAction).toHaveBeenCalledOnce()

				vi.advanceTimersByTime(35000)
				expect(fetchConversationsAction).toHaveBeenCalledOnce()
			})

			test('does not fetch conversations when they were restored from browser storage', async () => {
				restoreConversationsAction.mockResolvedValueOnce(true)

				mountComponent()
				await flushPromises()

				expect(fetchConversationsAction).not.toHaveBeenCalled()
			})
		})
	})

	describe('search results', () => {
		let listedResults
		let usersResults
		let groupsResults
		let circlesResults
		let conversationsList

		beforeEach(() => {
			conversationsList = [{
				id: 100,
				token: 't100',
				lastActivity: 100,
				isFavorite: false,
				isArchived: false,
				name: 'one',
				displayName: 'the searched one by display name',
			}, {
				id: 200,
				token: 't200',
				lastActivity: 80,
				isFavorite: false,
				isArchived: false,
				name: 'searched by name',
				displayName: 'another one',
			}, {
				id: 300,
				token: 't300',
				lastActivity: 120,
				isFavorite: true,
				isArchived: false,
				name: 'excluded',
				displayName: 'excluded from results',
			}]

			listedResults = [{
				id: 1000,
				name: 'listed one searched',
				displayName: 'listed one searched',
				token: 'listed-token-1',
			}, {
				id: 1001,
				name: 'listed two searched',
				displayName: 'listed two searched',
				token: 'listed-token-2',
			}]
			usersResults = [{
				id: 'current-user',
				label: 'Current User searched',
				source: 'users',
			}, {
				id: 'one-user',
				label: 'One user searched',
				source: 'users',
			}, {
				id: 'two-user',
				label: 'Two user searched',
				source: 'users',
			}]
			groupsResults = [{
				id: 'one-group',
				label: 'One group searched',
				source: 'groups',
			}, {
				id: 'two-group',
				label: 'Two group searched',
				source: 'groups',
			}]
			circlesResults = [{
				id: 'one-circle',
				label: 'One circle searched',
				source: 'circles',
			}, {
				id: 'two-circle',
				label: 'Two circle searched',
				source: 'circles',
			}]

			// note: need a copy because the Vue modifies it when sorting
			conversationsListMock.mockImplementation(() => cloneDeep(conversationsList))
			fetchConversationsAction.mockResolvedValue()
		})

		/**
		 * @param {string} searchTerm The search term to filter by
		 * @param {Array} possibleResults Result options returned by the APIs
		 * @param {Array} listedResults The displayed results
		 * @param {object} localCapabilitiesOverride Allows to override some localCapabilities
		 */
		async function testSearch(searchTerm, possibleResults, listedResults, localCapabilitiesOverride) {
			autocompleteQuery.mockResolvedValue({
				data: {
					ocs: {
						data: possibleResults,
					},
				},
			})
			searchListedConversations.mockResolvedValue({
				data: {
					ocs: {
						data: listedResults,
					},
				},
			})

			if (localCapabilitiesOverride) {
				for (const k in localCapabilitiesOverride) {
					if (localCapabilitiesOverride[k] === undefined) {
						delete localCapabilities[k]
					} else {
						localCapabilities[k] = localCapabilitiesOverride[k]
					}
				}
			}

			const wrapper = mountComponent()

			await requestTabLeadership()

			expect(fetchConversationsAction).toHaveBeenCalledWith(expect.anything(), expect.anything())

			const searchBox = wrapper.findComponent({ name: 'SearchBox' })
			expect(searchBox.exists()).toBeTruthy()

			// move past async call
			await flushPromises()

			await searchBox.find('input[type="text"]').setValue(searchTerm)

			await flushPromises()

			return wrapper
		}

		/**
		 * @param {Array} usersResults Result options returned by the APIs
		 * @param {Array} groupsResults Result options returned by the APIs
		 * @param {Array} circlesResults Result options returned by the APIs
		 * @param {Array} listedResults The displayed results
		 * @param {string} remainedCaption The caption of the "No search results" section
		 * @param {boolean} circlesEnabled Whether circles are enabled
		 * @param {boolean} startConversations Whether the user can start conversations
		 */
		function prepareExpectedResults(usersResults, groupsResults, circlesResults, listedResults, remainedCaption, circlesEnabled = true, startConversations = true) {
			// Check all conversations, users, groups and circles
			const conversationList = conversationsList
				.filter((item) => item.name.includes(SEARCH_TERM) || item.displayName.includes(SEARCH_TERM))
				.map((item) => { return item.name })
			const searchedUsersResults = usersResults
				.filter((item) => item.label.includes(SEARCH_TERM) && item.id !== 'current-user' && item.source === 'users')
				.map((item) => { return item.label })
			const searchedGroupsResults = groupsResults
				.filter((item) => item.label.includes(SEARCH_TERM))
				.map((item) => { return item.label })
			const searchedCirclesResults = circlesResults
				.filter((item) => item.label.includes(SEARCH_TERM))
				.map((item) => { return item.label })
			const searchedFederatedUsersResults = usersResults
				.filter((item) => item.label.includes(SEARCH_TERM) && item.id === 'current-user' && item.source === 'remotes')

			const itemsListNames = []
			if (conversationList.length > 0) {
				itemsListNames.push('Conversations', ...conversationList)
			} else {
				itemsListNames.push('Conversations', 'no matches found')
			}
			if (startConversations) {
				itemsListNames.push(SEARCH_TERM)
			}
			if (listedResults.length > 0) {
				itemsListNames.push('Open conversations', ...listedResults.map((item) => item.name))
			}
			if (searchedUsersResults.length > 0) {
				itemsListNames.push('Users', ...searchedUsersResults)
			}
			if (startConversations && searchedGroupsResults.length > 0) {
				itemsListNames.push('Groups', ...searchedGroupsResults)
			}
			if (startConversations && circlesEnabled && searchedCirclesResults.length > 0) {
				itemsListNames.push('Teams', ...searchedCirclesResults)
			}
			if (startConversations && searchedFederatedUsersResults.length > 0) {
				itemsListNames.push('Teams', ...searchedFederatedUsersResults)
			}
			itemsListNames.push(remainedCaption, 'No search results')

			return itemsListNames
		}

		describe('displaying search results', () => {
			test('displays search results when search is active', async () => {
				const wrapper = await testSearch(
					SEARCH_TERM,
					[...usersResults, ...groupsResults, ...circlesResults],
					listedResults,
				)
				const itemsListNames = prepareExpectedResults(usersResults, groupsResults, circlesResults, listedResults, 'Other sources')
				// Not all items are rendered by useVirtualList
				const itemsList = wrapper.find('.scroller').findAll('.list-item__wrapper')
				expect(itemsList.length).toBeLessThanOrEqual(itemsListNames.length)

				const navigationItemsList = wrapper.find('.scroller').findAll('.app-navigation-caption, .app-navigation-hint')
				expect(navigationItemsList.length).toBeLessThanOrEqual(itemsListNames.length)
				navigationItemsList.forEach((name, index) => {
					expect(itemsListNames).toContain(navigationItemsList.at(index).text())
				})
			})

			test('shows recently opened conversations on top', async () => {
				useTokenStore().addRecentToken('t200')

				const wrapper = await testSearch(SEARCH_TERM, [], [])

				const captionsEls = wrapper.find('.scroller').findAll('.app-navigation-caption')
				expect(captionsEls.at(0).text()).toBe('Recent conversations')
				expect(captionsEls.at(1).text()).toBe('Conversations')

				const conversationNames = wrapper.find('.scroller').findAllComponents({ name: 'ConversationItem' })
					.map((item) => item.props('item').token)
				expect(conversationNames).toEqual(['t200', 't100'])
			})

			test('shows recently opened conversations except the current one when focusing the empty search box', async () => {
				const tokenStore = useTokenStore()
				tokenStore.addRecentToken('t100')
				tokenStore.addRecentToken('t300')
				tokenStore.updateToken('t300')

				const wrapper = mountComponent()
				await flushPromises()

				await wrapper.findComponent({ name: 'SearchBox' }).find('input[type="text"]').trigger('focus')

				const captionsEls = wrapper.find('.scroller').findAll('.app-navigation-caption')
				expect(captionsEls.map((caption) => caption.text())).toEqual(['Recent conversations', 'Conversations'])

				const conversationNames = wrapper.find('.scroller').findAllComponents({ name: 'ConversationItem' })
					.map((item) => item.props('item').token)
				expect(conversationNames).toEqual(['t100', 't300', 't200'])
			})

			test('only shows user search results when cannot create conversations', async () => {
				localCapabilities.spreed.config.conversations['can-create'] = false

				const wrapper = await testSearch(
					SEARCH_TERM,
					[...usersResults, ...groupsResults, ...circlesResults],
					listedResults,
				)

				const itemsListNames = prepareExpectedResults(usersResults, groupsResults, circlesResults, listedResults, 'Groups and teams', true, false)
				// Not all items are rendered by useVirtualList
				const itemsList = wrapper.find('.scroller').findAll('.list-item__wrapper')
				expect(itemsList.length).toBeLessThanOrEqual(itemsListNames.length)

				const navigationItemsList = wrapper.find('.scroller').findAll('.app-navigation-caption, .app-navigation-hint')
				expect(navigationItemsList.length).toBeLessThanOrEqual(itemsListNames.length)
				navigationItemsList.forEach((name, index) => {
					expect(itemsListNames).toContain(navigationItemsList.at(index).text())
				})
			})

			test('does not show circles results when circles are disabled', async () => {
				const wrapper = await testSearch(
					SEARCH_TERM,
					[...usersResults, ...groupsResults],
					listedResults,
				)

				const itemsListNames = prepareExpectedResults(usersResults, groupsResults, circlesResults, listedResults, 'Other sources', false, true)
				// Not all items are rendered by useVirtualList
				const itemsList = wrapper.find('.scroller').findAll('.list-item__wrapper')
				expect(itemsList.length).toBeLessThanOrEqual(itemsListNames.length)

				const navigationItemsList = wrapper.find('.scroller').findAll('.app-navigation-caption, .app-navigation-hint')
				expect(navigationItemsList.length).toBeLessThanOrEqual(itemsListNames.length)
				navigationItemsList.forEach((name, index) => {
					expect(itemsListNames).toContain(navigationItemsList.at(index).text())
				})
			})
		})

		describe('not found caption', () => {
			/**
			 * @param {string} searchTerm The search term to filter by
			 * @param {Array} possibleResults Result options returned by the APIs
			 * @param {Array} listedResults The displayed results
			 * @param {object} loadStateSettingsOverride Allows to override some properties
			 * @param {string} expectedCaption The caption of the "No results found" section
			 */
			async function testSearchNotFound(searchTerm, possibleResults, listedResults, loadStateSettingsOverride, expectedCaption) {
				const wrapper = await testSearch(searchTerm, possibleResults, listedResults, loadStateSettingsOverride)

				const captionsEls = wrapper.find('.scroller').findAll('.app-navigation-caption')
				if (listedResults.length > 0) {
					expect(captionsEls.length).toBeGreaterThan(2)
					expect(captionsEls.at(0).text()).toBe('Conversations')
					expect(captionsEls.at(1).text()).toBe('Open conversations')
				} else {
					expect(captionsEls.length).toBeGreaterThan(1)
					expect(captionsEls.at(0).text()).toBe('Conversations')
				}
				// last dynamic caption for "No search results"
				expect(captionsEls.at(-1).text()).toBe(expectedCaption)

				return wrapper
			}

			test('displays all types in caption when nothing was found', async () => {
				await testSearchNotFound(
					SEARCH_TERM,
					[],
					[],
					{},
					'Users, groups and teams',
				)
			})
			test('displays all types in caption when only listed conversations were found', async () => {
				await testSearchNotFound(
					SEARCH_TERM,
					[],
					listedResults,
					{},
					'Users, groups and teams',
				)
			})
			test('displays all types minus circles when nothing was found but circles is disabled', async () => {
				await testSearchNotFound(
					SEARCH_TERM,
					[],
					[],
					{
						circles: undefined,
					},
					'Users and groups',
				)
			})
			test('displays caption for users and groups not found', async () => {
				await testSearchNotFound(
					SEARCH_TERM,
					[...circlesResults],
					[],
					{},
					'Users and groups',
				)
			})
			test('displays caption for users not found', async () => {
				await testSearchNotFound(
					SEARCH_TERM,
					[...circlesResults, ...groupsResults],
					[],
					{},
					'Users',
				)
			})
			test('displays caption for groups not found', async () => {
				await testSearchNotFound(
					SEARCH_TERM,
					[...usersResults, ...circlesResults],
					[],
					{},
					'Groups',
				)
			})
			test('displays caption for groups and circles not found', async () => {
				await testSearchNotFound(
					SEARCH_TERM,
					[...usersResults],
					[],
					{},
					'Groups and teams',
				)
			})
			test('displays caption for users and circles not found', async () => {
				await testSearchNotFound(
					SEARCH_TERM,
					[...groupsResults],
					[],
					{},
					'Users and teams',
				)
			})
		})
	})

	describe('new conversation button', () => {
		beforeEach(() => {
			conversationsListMock.mockReturnValue([])
			fetchConversationsAction.mockResolvedValueOnce()
		})
		test('shows new conversation button if user can start conversations', () => {
			const wrapper = mountComponent()
			const newConversationbutton = findNcActionButton(wrapper, 'Create a new conversation')
			expect(newConversationbutton.exists()).toBeTruthy()
		})
		test('does not show new conversation button if user cannot start conversations', () => {
			localCapabilities.spreed.config.conversations['can-create'] = false

			const wrapper = mountComponent()
			const newConversationbutton = findNcActionButton(wrapper, 'Create a new conversation')
			expect(newConversationbutton.exists()).toBeFalsy()
		})
		test('lists the Matrix entry below the entries for this Nextcloud', () => {
			localCapabilities.spreed.config.matrix.enabled = true

			try {
				const wrapper = mountComponent()
				const matrixEl = findNcActionButton(wrapper, 'Create or join a Matrix room').element
				const items = Array.from(matrixEl.parentElement.children)
				const separatorIndex = items.findIndex((item) => item.getAttribute('role') === 'separator')
				expect(separatorIndex).toBeGreaterThan(-1)
				expect(items.indexOf(matrixEl)).toBeGreaterThan(separatorIndex)
			} finally {
				localCapabilities.spreed.config.matrix.enabled = false
			}
		})
	})

	test('shows settings when clicking the settings button', async () => {
		conversationsListMock.mockImplementation(() => [])
		const eventHandler = vi.fn()
		subscribe('show-settings', eventHandler)
		const wrapper = mountComponent()

		const button = findNcButton(wrapper, 'App settings')
		expect(button.exists()).toBeTruthy()

		await button.trigger('click')

		unsubscribe('show-settings', eventHandler)

		expect(eventHandler).toHaveBeenCalled()
	})
})
