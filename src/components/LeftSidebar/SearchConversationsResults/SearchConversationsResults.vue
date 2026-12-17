<!--
  - SPDX-FileCopyrightText: 2025 Nextcloud GmbH and Nextcloud contributors
  - SPDX-License-Identifier: AGPL-3.0-or-later
-->

<script setup lang="ts">
import type {
	Conversation,
	ParticipantSearchResult,
	UnifiedSearchResultEntryWithRouterLink,
} from '../../../types/index.ts'

import { t } from '@nextcloud/l10n'
import { useVirtualList } from '@vueuse/core'
import { computed, nextTick, watch } from 'vue'
import NcAppNavigationCaption from '@nextcloud/vue/components/NcAppNavigationCaption'
import NcListItem from '@nextcloud/vue/components/NcListItem'
import NcLoadingIcon from '@nextcloud/vue/components/NcLoadingIcon'
import IconChatPlusOutline from 'vue-material-design-icons/ChatPlusOutline.vue'
import IconMessageOutline from 'vue-material-design-icons/MessageOutline.vue'
import AvatarWrapper from '../../AvatarWrapper/AvatarWrapper.vue'
import ConversationIcon from '../../ConversationIcon.vue'
import SearchMessageItem from '../../RightSidebar/SearchMessages/SearchMessageItem.vue'
import NavigationHint from '../../UIShared/NavigationHint.vue'
import ConversationItem from '../ConversationsList/ConversationItem.vue'
import LeftSidebarButton from '../LeftSidebarButton.vue'
import { ATTENDEE, AVATAR, CONVERSATION } from '../../../constants.ts'
import { getTalkConfig, hasServerAppCapabilities } from '../../../services/CapabilitiesManager.ts'
import { useSettingsStore } from '../../../stores/settings.ts'
import { useTokenStore } from '../../../stores/token.ts'
import { sortConversationsList } from '../../../utils/conversation.ts'
import { getPreloadedUserStatus } from '../../../utils/userStatus.ts'

const props = defineProps<{
	searchText: string
	conversationsList: Conversation[]
	searchResultsLoading: boolean
	searchFilters: string[]
	searchResultsListedConversations: Conversation[]
	searchResults: ParticipantSearchResult[]
	searchResultsMessages: UnifiedSearchResultEntryWithRouterLink[]
	searchResultsMessagesHasMore: boolean
	searchResultsMessagesLoadingMore: boolean
}>()

const emit = defineEmits<{
	abortSearch: []
	loadMoreMessages: []
	createNewConversation: [searchText: string]
	createAndJoinConversation: [item: Conversation | ParticipantSearchResult]
}>()

const isCirclesEnabled = hasServerAppCapabilities('circles')
const canStartConversations = getTalkConfig('local', 'conversations', 'can-create')
const settingsStore = useSettingsStore()
const tokenStore = useTokenStore()
const isCompact = computed(() => settingsStore.conversationsListStyle === CONVERSATION.LIST_STYLE.COMPACT)

const LOAD_MORE_MESSAGES_ID = 'messages_load_more'

// Item's content (avatar) + internal_padding * 2 + external_padding * 2
const itemHeight = computed(() => isCompact.value ? 28 + 2 * 2 : AVATAR.SIZE.DEFAULT + 2 * 4 + 2 * 2)

// Other sections than joined conversations in the output order
const sections = [
	{
		type: 'user',
		caption: { type: 'caption', id: 'users_caption', name: t('spreed', 'Users') },
	},
	{
		type: 'group',
		caption: { type: 'caption', id: 'groups_caption', name: t('spreed', 'Groups') },
	},
	{
		type: 'circle',
		caption: { type: 'caption', id: 'circles_caption', name: t('spreed', 'Teams') },
	},
	{
		type: 'federated',
		caption: { type: 'caption', id: 'federated_users_caption', name: t('spreed', 'Federated users') },
	},
] as const

type SubListType = {
	user: ParticipantSearchResult[]
	group: ParticipantSearchResult[]
	circle: ParticipantSearchResult[]
	federated: ParticipantSearchResult[]
}

type VirtualListItem =
	| { type: 'caption', id: string, name: string }
	| { type: 'hint', id: string, hint: string }
	| { type: 'conversation', id: string, object: Conversation }
	| { type: 'open_conversation', id: string, object: Conversation }
	| { type: 'message', id: string, object: UnifiedSearchResultEntryWithRouterLink }
	| { type: 'load_more_messages', id: string }
	| { type: 'action', id: string, name: string, subname: string }
	| { type: 'user' | 'group' | 'circle' | 'federated', id: string, object: ParticipantSearchResult, icon: Record<string, unknown> }

const searchResultsVirtual = computed<VirtualListItem[]>(() => {
	// Initialize
	const virtualList: VirtualListItem[] = []

	if (props.searchText === '') {
		return getConversationsSection()
	}

	const showConversations = props.searchFilters.includes('conversations')
	const showMessages = props.searchFilters.includes('messages')

	if (!showConversations && !showMessages) {
		virtualList.push({ type: 'hint', id: 'hint_no_filters', hint: t('spreed', 'No matches found') })
		return virtualList
	}

	// Add conversations section
	if (showConversations) {
		virtualList.push(...getConversationsSection())
	}

	// Add "New Conversation" option if allowed
	if (canStartConversations && showConversations) {
		virtualList.push({ type: 'action', id: 'new_conversation', name: props.searchText, subname: t('spreed', 'New private conversation') })
	}

	// Add open conversations section if any
	if (showConversations) {
		virtualList.push(...getOpenConversationsSection())
	}

	if (showMessages) {
		virtualList.push(...getMessagesSection())
	}

	// Add 'Loading' message if there are no results received from the server yet
	if (showConversations && props.searchResultsLoading && !props.searchResultsListedConversations.length && !props.searchResults.length) {
		virtualList.push({ type: 'caption', id: 'loading_results_caption', name: t('spreed', 'Other sources') })
		virtualList.push({ type: 'hint', id: 'loading_results_hint', hint: t('spreed', 'Loading …') })
		return virtualList
	}

	// Categorize search results into different sections
	if (showConversations) {
		virtualList.push(...getOtherSourcesSections())
	}

	return virtualList
})

/**
 * Build the section with the joined conversations matching the search text
 */
function getConversationsSection(): VirtualListItem[] {
	const items: VirtualListItem[] = []

	// Normalize strings for search (remove diacritics and case, e.g. 'Jérôme' -> 'jerome')
	const normalizer = (rawString: string) => rawString.toLowerCase().normalize('NFD').replace(/[\u0300-\u036f]/g, '')

	const searchTerms = normalizer(props.searchText).split(/\s+/).filter(Boolean)
	const searchResultsConversationList = props.conversationsList.filter((conversation) => {
		const displayName = normalizer(conversation.displayName)
		const name = normalizer(conversation.name)
		return searchTerms.every((term) => displayName.includes(term) || name.includes(term))
	})

	const recentConversations = tokenStore.recentTokens
		.filter((token) => token !== tokenStore.token)
		.map((token) => searchResultsConversationList.find((conversation) => conversation.token === token))
		.filter((conversation): conversation is Conversation => conversation !== undefined)
		.slice(0, 5)
	const otherConversations = searchResultsConversationList.filter((conversation) => !recentConversations.includes(conversation))

	if (recentConversations.length) {
		items.push({ type: 'caption', id: 'recent_conversations_caption', name: t('spreed', 'Recent conversations') })
		recentConversations.forEach((item) => {
			items.push({ type: 'conversation', id: `conversation_${item.id}`, object: item })
		})
		if (otherConversations.length === 0) {
			return items
		}
	}

	items.push({ type: 'caption', id: 'conversations_caption', name: t('spreed', 'Conversations') })
	if (otherConversations.length === 0) {
		items.push({ type: 'hint', id: 'hint_conversations', hint: t('spreed', 'No matches found') })
	} else {
		sortConversationsList(otherConversations, settingsStore.groupMode, settingsStore.sortOrder)
			.forEach((item: Conversation) => {
				items.push({ type: 'conversation', id: `conversation_${item.id}`, object: item })
			})
	}

	return items
}

/**
 * Build the section with the open conversations (listable to registered users)
 */
function getOpenConversationsSection(): VirtualListItem[] {
	const items: VirtualListItem[] = []

	if (props.searchResultsListedConversations.length === 0) {
		return items
	}

	items.push({ type: 'caption', id: 'open_conversation_caption', name: t('spreed', 'Open conversations') })
	props.searchResultsListedConversations.forEach((item: Conversation) => {
		items.push({ type: 'open_conversation', id: `open_conversation_${item.id}`, object: item })
	})

	return items
}

/**
 * Build the section with the messages matching the search text
 */
function getMessagesSection(): VirtualListItem[] {
	const items: VirtualListItem[] = []

	items.push({ type: 'caption', id: 'messages_caption', name: t('spreed', 'Messages') })
	if (props.searchResultsMessages.length === 0) {
		items.push({
			type: 'hint',
			id: 'hint_messages',
			hint: props.searchResultsLoading ? t('spreed', 'Loading …') : t('spreed', 'No matches found'),
		})
	} else {
		props.searchResultsMessages.forEach((item: UnifiedSearchResultEntryWithRouterLink) => {
			items.push({ type: 'message', id: `message_${item.attributes.messageId}`, object: item })
		})
		if (props.searchResultsMessagesHasMore) {
			items.push({ type: 'load_more_messages', id: LOAD_MORE_MESSAGES_ID })
		}
	}

	return items
}

/**
 * Build the sections with the possible conversation results (users, groups, teams, federated users)
 */
function getOtherSourcesSections(): VirtualListItem[] {
	const items: VirtualListItem[] = []

	const subList = props.searchResults.reduce<SubListType>((acc, result) => {
		if (result.source === ATTENDEE.ACTOR_TYPE.USERS) {
			acc.user.push(result)
		} else if (result.source === ATTENDEE.ACTOR_TYPE.GROUPS && canStartConversations) {
			acc.group.push(result)
		} else if (result.source === ATTENDEE.ACTOR_TYPE.CIRCLES && canStartConversations) {
			acc.circle.push(result)
		} else if (result.source === ATTENDEE.ACTOR_TYPE.REMOTES && canStartConversations) {
			acc.federated.push({ ...result, source: ATTENDEE.ACTOR_TYPE.FEDERATED_USERS })
		}
		return acc
	}, {
		user: [],
		group: [],
		circle: [],
		federated: [],
	})

	// Iterate over sections and build the list
	sections.forEach((section) => {
		if (subList[section.type].length > 0) {
			items.push(section.caption)
			items.push(...subList[section.type].map((match) => ({
				type: section.type,
				id: `${section.type}_${match.id}`,
				object: match,
				icon: iconData(match),
			})))
		}
	})

	// Add "No results" message if there are no results in any section
	if (!subList.user.length || !subList.group.length || (!subList.circle.length && isCirclesEnabled) || !subList.federated.length) {
		items.push({ type: 'caption', id: 'no_results_caption', name: sourcesWithoutResults(subList) })
		items.push({ type: 'hint', id: 'no_results_hint', hint: t('spreed', 'No search results') })
	}

	return items
}

const { list, containerProps, wrapperProps } = useVirtualList<VirtualListItem>(searchResultsVirtual, {
	itemHeight: () => itemHeight.value,
	overscan: 10,
})

/**
 * Generate the props for the AvatarWrapper component
 *
 * @param item conversation item
 */
function iconData(item: ParticipantSearchResult) {
	if (item.source === ATTENDEE.ACTOR_TYPE.USERS
		|| item.source === ATTENDEE.ACTOR_TYPE.FEDERATED_USERS) {
		return {
			id: item.id,
			name: item.label,
			source: item.source,
			preloadedUserStatus: getPreloadedUserStatus(item),
			disableMenu: true,
			token: 'new',
			showUserStatus: true,
			size: isCompact.value ? AVATAR.SIZE.COMPACT : AVATAR.SIZE.DEFAULT,
		}
	}
	return {
		type: CONVERSATION.TYPE.GROUP,
		name: item.label,
		objectType: item.source,
		size: isCompact.value ? AVATAR.SIZE.COMPACT : AVATAR.SIZE.DEFAULT,
	}
}

/**
 * Generate the message for the "No results" section
 *
 * @param list search results
 */
function sourcesWithoutResults(list: SubListType): string {
	const hasNoCirclesResults = isCirclesEnabled && !list.circle.length
	if (!list.user.length) {
		if (!list.group.length) {
			return (hasNoCirclesResults)
				? t('spreed', 'Users, groups and teams')
				: t('spreed', 'Users and groups')
		} else {
			return (hasNoCirclesResults)
				? t('spreed', 'Users and teams')
				: t('spreed', 'Users')
		}
	} else {
		if (!list.group.length) {
			return (hasNoCirclesResults)
				? t('spreed', 'Groups and teams')
				: t('spreed', 'Groups')
		} else {
			return (hasNoCirclesResults)
				? t('spreed', 'Teams')
				: t('spreed', 'Other sources')
		}
	}
}

const iconSize = computed(() => isCompact.value ? AVATAR.SIZE.COMPACT : AVATAR.SIZE.DEFAULT)

// The button moves below the loaded messages or disappears: keep the focus at the first of them, or the last known one
watch([() => props.searchResultsMessages.length, () => props.searchResultsMessagesHasMore], async (_, [oldLength]) => {
	if (document.activeElement?.getAttribute('data-nav-id') !== LOAD_MORE_MESSAGES_ID) {
		return
	}

	await nextTick()
	const messageId = props.searchResultsMessages[Math.min(oldLength, props.searchResultsMessages.length - 1)]?.attributes.messageId
	containerProps.ref.value?.querySelector<HTMLElement>(`[data-nav-id="message_${messageId}"] a`)?.focus()
})
</script>

<template>
	<li
		:ref="containerProps.ref"
		:style="containerProps.style"
		@scroll="containerProps.onScroll">
		<ul
			:style="wrapperProps.style">
			<template
				v-for="item in list"
				:key="item.data.id">
				<ConversationItem
					v-if="item.data.type === 'conversation'"
					:ref="`conversation-${item.data.object.token}`"
					:item="item.data.object"
					:compact="isCompact"
					showArchivedIndicator
					@click="emit('abortSearch')" />
				<NcListItem
					v-else-if="item.data.type === 'action'"
					:name="searchText"
					:compact="isCompact"
					data-nav-id="conversation_create_new"
					@click="emit('createNewConversation', searchText)">
					<template #icon>
						<IconChatPlusOutline :size="iconSize" />
					</template>
					<template v-if="!isCompact" #subname>
						{{ t('spreed', 'New group conversation') }}
					</template>
				</NcListItem>
				<ConversationItem
					v-else-if="item.data.type === 'open_conversation'"
					:item="item.data.object"
					isSearchResult
					:compact="isCompact"
					@click="emit('abortSearch')" />
				<SearchMessageItem
					v-else-if="item.data.type === 'message'"
					:ref="`message-${item.data.object.attributes.conversation}`"
					:messageId="+item.data.object.attributes.messageId"
					:title="item.data.object.title"
					:subline="item.data.object.subline"
					:actorId="item.data.object.attributes.actorId"
					:actorType="item.data.object.attributes.actorType"
					:token="item.data.object.attributes.conversation"
					:timestamp="+item.data.object.attributes.timestamp"
					:to="item.data.object.to"
					:compact="isCompact"
					@click="emit('abortSearch')" />
				<li
					v-else-if="item.data.type === 'load_more_messages'"
					class="load-more"
					:style="{ height: itemHeight + 'px' }">
					<LeftSidebarButton
						:data-nav-id="item.data.id"
						@click="emit('loadMoreMessages')">
						<template #icon>
							<NcLoadingIcon v-if="searchResultsMessagesLoadingMore" :size="20" />
							<IconMessageOutline v-else :size="20" />
						</template>
						{{ t('spreed', 'Show more messages') }}
					</LeftSidebarButton>
				</li>
				<NcAppNavigationCaption
					v-else-if="item.data.type === 'caption'"
					:name="item.data.name"
					tabindex="-1"
					:style="{
						height: itemHeight + 'px',
						alignItems: isCompact ? 'unset' : 'self-end',
					}" />
				<NavigationHint
					v-else-if="item.data.type === 'hint'"
					tabindex="-1"
					:hint="item.data.hint" />
				<NcListItem
					v-else-if="item.data.type === 'user'"
					:data-nav-id="`user_${item.data.id}`"
					:name="item.data.object.label"
					:compact="isCompact"
					@click="emit('createAndJoinConversation', item.data.object)">
					<template #icon>
						<!-- @vue-expect-error: incomplete props from v-bind -->
						<AvatarWrapper
							:key="`user_${item.data.id}`"
							v-bind="item.data.icon" />
					</template>
					<template v-if="!isCompact" #subname>
						{{ t('spreed', 'New private conversation') }}
					</template>
				</NcListItem>
				<NcListItem
					v-else-if="item.data.type === 'group'"
					:data-nav-id="`group_${item.data.id}`"
					:name="item.data.object.label"
					:compact="isCompact"
					@click="emit('createAndJoinConversation', item.data.object)">
					<template #icon>
						<ConversationIcon
							:key="`group_${item.data.id}`"
							:item="item.data.icon"
							:size="iconSize" />
					</template>
					<template v-if="!isCompact" #subname>
						{{ t('spreed', 'New group conversation') }}
					</template>
				</NcListItem>
				<NcListItem
					v-else-if="item.data.type === 'circle'"
					:data-nav-id="`circle_${item.data.id}`"
					:name="item.data.object.label"
					:compact="isCompact"
					@click="emit('createAndJoinConversation', item.data.object)">
					<template #icon>
						<ConversationIcon
							:key="`circle_${item.data.id}`"
							:item="item.data.icon"
							:size="iconSize" />
					</template>
					<template v-if="!isCompact" #subname>
						{{ t('spreed', 'New group conversation') }}
					</template>
				</NcListItem>
				<NcListItem
					v-else-if="item.data.type === 'federated'"
					:data-nav-id="`federated_${item.data.id}`"
					:name="item.data.object.label"
					:compact="isCompact"
					@click="emit('createAndJoinConversation', item.data.object)">
					<template #icon>
						<!-- @vue-expect-error: incomplete props from v-bind -->
						<AvatarWrapper
							:key="`federated_${item.data.id}`"
							v-bind="item.data.icon" />
					</template>
					<template v-if="!isCompact" #subname>
						{{ t('spreed', 'New group conversation') }}
					</template>
				</NcListItem>
			</template>
		</ul>
	</li>
</template>

<style lang="scss" scoped>
.load-more {
	display: flex;
	align-items: center;
	padding-inline: var(--default-grid-baseline);
}

// Overwrite NcListItem styles
// TOREMOVE: get rid of it or find better approach
:deep(.list-item) {
	outline-offset: -2px;
}

/* Overwrite NcListItem styles for compact view */
:deep(.list-item--compact) {
	padding-block: 0 !important;
}

:deep(.list-item--compact:not(:has(.list-item-content__subname))) {
	--list-item-height: calc(var(--clickable-area-small, 24px) + 4px) !important;
}

:deep(.list-item--compact .button-vue--size-normal) {
	--button-size: var(--clickable-area-small, 24px);
	--button-radius: var(--border-radius);
}

:deep(.list-item--compact .list-item-content__actions) {
	height: var(--clickable-area-small, 24px);
}
</style>
