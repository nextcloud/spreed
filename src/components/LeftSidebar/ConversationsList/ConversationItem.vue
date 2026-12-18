<!--
  - SPDX-FileCopyrightText: 2019 Nextcloud GmbH and Nextcloud contributors
  - SPDX-License-Identifier: AGPL-3.0-or-later
-->

<template>
	<NcListItem
		ref="listItem"
		:name="item.displayName"
		:title="item.displayName"
		:data-nav-id="`conversation_${item.token}`"
		class="conversation"
		:class="{
			'conversation--active': isHighlighted,
			'conversation--compact': compact,
			'conversation--compact__read': compact && !item.unreadMessages,
		}"
		:actions-aria-label="t('spreed', 'Conversation actions')"
		:to
		:active
		:bold="!!item.unreadMessages"
		:counterNumber="item.unreadMessages"
		:counterType
		:details="compact ? '' : lastActivityTimeString"
		forceMenu
		:compact
		@click="onClick"
		@contextmenu="handleContextmenu"
		@update:menuOpen="handleActionsMenuOpen">
		<template #icon>
			<ConversationIcon
				:key="item.token"
				:item
				:hideUserStatus="item.type !== CONVERSATION.TYPE.ONE_TO_ONE && compact"
				:showUserOnlineStatus="compact"
				:size="compact ? AVATAR.SIZE.COMPACT : AVATAR.SIZE.DEFAULT" />
		</template>
		<template #name>
			<template v-if="iconType">
				<component
					:is="iconType.component"
					:size="15"
					:fillColor="iconType.color" />
				<span class="hidden-visually">{{ iconType.text }}</span>
			</template>
			<span class="text"> {{ item.displayName }} </span>
			<template v-if="compact">
				<template v-for="indicator in indicators" :key="indicator.text">
					<component :is="indicator.component" :size="15" fillColor="var(--color-text-maxcontrast)" />
					<span class="hidden-visually">{{ indicator.text }}</span>
				</template>
			</template>
		</template>
		<template v-if="!compact && indicators.length" #details>
			<template v-for="indicator in indicators" :key="indicator.text">
				<component :is="indicator.component" :size="15" fillColor="var(--color-text-maxcontrast)" />
				<span class="hidden-visually">{{ indicator.text }}</span>
			</template>
			{{ lastActivityTimeString }}
		</template>
		<template v-if="!compact && !item.isSensitive && !isVoiceRoom" #subname>
			<span class="conversation__subname" :title="conversationInformation.title">
				<span
					v-if="conversationInformation.actor"
					class="conversation__subname-actor">
					{{ conversationInformation.actor }}
				</span>
				<component
					:is="conversationInformation.icon"
					v-if="conversationInformation.icon"
					class="conversation__subname-icon"
					:size="16" />
				<span class="conversation__subname-message">
					{{ conversationInformation.message }}
				</span>
			</span>
		</template>
		<template v-if="!isSearchResult" #actions>
			<template v-if="submenu === null">
				<NcActionButton
					v-if="canFavorite"
					key="toggle-favorite"
					closeAfterClick
					@click="toggleFavoriteConversation">
					<template #icon>
						<IconStar :size="20" :fillColor="!item.isFavorite ? '#FFCC00' : undefined" />
					</template>
					{{ labelFavorite }}
				</NcActionButton>

				<NcActionButton key="copy-link" @click.stop="handleCopyLink">
					<template #icon>
						<IconContentCopy :size="20" />
					</template>
					{{ t('spreed', 'Copy link') }}
				</NcActionButton>

				<NcActionButton key="toggle-read" closeAfterClick @click="toggleReadConversation">
					<template #icon>
						<NcIconSvgWrapper v-if="item.unreadMessages" :svg="IconMarkChatRead" :size="20" />
						<IconMessageBadgeOutline v-else :size="20" />
					</template>
					{{ labelRead }}
				</NcActionButton>

				<NcActionButton
					key="show-notifications"
					isMenu
					@click="submenu = 'notifications'">
					<template #icon>
						<IconBellOutline :size="20" />
					</template>
					{{ t('spreed', 'Notifications') }}
				</NcActionButton>

				<NcActionButton key="show-settings" closeAfterClick @click="showConversationSettings">
					<template #icon>
						<IconCogOutline :size="20" />
					</template>
					{{ t('spreed', 'Conversation settings') }}
				</NcActionButton>

				<NcActionButton
					v-if="supportsArchive"
					key="toggle-archive"
					closeAfterClick
					@click="toggleArchiveConversation">
					<template #icon>
						<IconArchiveOutline v-if="!item.isArchived" :size="20" />
						<IconArchiveOffOutline v-else :size="20" />
					</template>
					{{ labelArchive }}
				</NcActionButton>

				<NcActionButton
					v-if="supportTags"
					key="show-tags"
					isMenu
					@click="submenu = 'tags'">
					<template #icon>
						<IconTagMultipleOutline :size="20" />
					</template>
					{{ t('spreed', 'Tags') }}
				</NcActionButton>

				<NcActionButton
					v-if="item.canLeaveConversation"
					key="leave-conversation"
					closeAfterClick
					@click="leaveConversation">
					<template #icon>
						<IconExitToApp :size="20" />
					</template>
					{{ t('spreed', 'Leave conversation') }}
				</NcActionButton>

				<NcActionButton
					v-if="item.canDeleteConversation"
					key="delete-conversation"
					closeAfterClick
					class="critical"
					@click="deleteConversation">
					<template #icon>
						<IconTrashCanOutline :size="20" />
					</template>
					{{ t('spreed', 'Delete conversation') }}
				</NcActionButton>
			</template>
			<template v-else-if="submenu === 'notifications'">
				<NcActionButton
					key="action-back"
					:aria-label="t('spreed', 'Back')"
					@click.stop="submenu = null">
					<template #icon>
						<IconArrowLeft class="bidirectional-icon" :size="20" />
					</template>
					{{ t('spreed', 'Back') }}
				</NcActionButton>

				<NcActionSeparator />

				<NcActionButton
					v-for="level in notificationLevels"
					:key="level.value"
					:modelValue="notificationLevel"
					:value="level.value.toString()"
					type="radio"
					@click="setNotificationLevel(level.value)">
					<template #icon>
						<component :is="level.icon" :size="20" />
					</template>
					{{ level.label }}
				</NcActionButton>

				<template v-if="showCallNotificationSettings">
					<NcActionSeparator />

					<NcActionButton
						key="notification-calls"
						type="checkbox"
						:modelValue="notificationCalls"
						@click="setNotificationCalls(!notificationCalls)">
						<template #icon>
							<IconPhoneRingOutline :size="20" />
						</template>
						{{ t('spreed', 'Notify about calls') }}
					</NcActionButton>
				</template>

				<template v-if="supportImportantConversations || supportSensitiveConversations">
					<NcActionSeparator />

					<NcActionButton
						v-if="supportImportantConversations"
						key="toggle-important"
						type="checkbox"
						:description="labelImportantHint"
						:modelValue="item.isImportant"
						@click="toggleImportant(!item.isImportant)">
						<template #icon>
							<IconMessageAlertOutline :size="20" />
						</template>
						{{ t('spreed', 'Important conversation') }}
					</NcActionButton>
					<NcActionButton
						v-if="supportSensitiveConversations"
						key="toggle-sensitive"
						type="checkbox"
						:description="t('spreed', 'Hide message text')"
						:modelValue="item.isSensitive || isClassified"
						:disabled="isClassified"
						@click="toggleSensitive(!item.isSensitive)">
						<template #icon>
							<IconShieldLockOutline :size="20" />
						</template>
						{{ t('spreed', 'Sensitive conversation') }}
					</NcActionButton>
				</template>
			</template>
			<template v-else-if="submenu === 'tags'">
				<NcActionButton
					key="action-back-tags"
					:aria-label="t('spreed', 'Back')"
					@click.stop="submenu = null">
					<template #icon>
						<IconArrowLeft class="bidirectional-icon" :size="20" />
					</template>
					{{ t('spreed', 'Back') }}
				</NcActionButton>

				<NcActionButton
					v-if="currentTagIds.length"
					key="no-tag"
					closeAfterClick
					@click="assignToTags([])">
					<template #icon>
						<IconMinusCircleOutline :size="20" />
					</template>
					{{ t('spreed', 'Remove all tags') }}
				</NcActionButton>

				<NcActionButton
					v-for="tag in tagsStore.customTags"
					:key="'tag-' + tag.id"
					type="checkbox"
					:modelValue="isTagAssigned(tag.id)"
					@click="toggleTag(tag.id)">
					<template #icon>
						<IconTagOutline :size="20" />
					</template>
					{{ tag.name }}
				</NcActionButton>

				<NcActionSeparator />

				<NcActionButton
					key="create-tag-button"
					closeAfterClick
					@click.stop="handleCreateTag">
					<template #icon>
						<IconPlus :size="20" />
					</template>
					{{ t('spreed', 'New tag') }}
				</NcActionButton>
			</template>
		</template>

		<template v-else-if="item.token" #actions>
			<NcActionButton key="join-conversation" closeAfterClick @click="onActionClick">
				<template #icon>
					<IconArrowRight class="bidirectional-icon" :size="20" />
				</template>
				{{ t('spreed', 'Join conversation') }}
			</NcActionButton>

			<NcActionButton key="copy-link" @click.stop="handleCopyLink">
				<template #icon>
					<IconContentCopy :size="20" />
				</template>
				{{ t('spreed', 'Copy link') }}
			</NcActionButton>
		</template>
	</NcListItem>
</template>

<script>

import { showError } from '@nextcloud/dialogs'
import { emit } from '@nextcloud/event-bus'
import { t } from '@nextcloud/l10n'
import { useIsDarkTheme } from '@nextcloud/vue/composables/useIsDarkTheme'
import { spawnDialog } from '@nextcloud/vue/functions/dialog'
import { h, ref, toRefs } from 'vue'
import { isNavigationFailure, NavigationFailureType } from 'vue-router'
import NcActionButton from '@nextcloud/vue/components/NcActionButton'
import NcActionSeparator from '@nextcloud/vue/components/NcActionSeparator'
import NcButton from '@nextcloud/vue/components/NcButton'
import NcDialog from '@nextcloud/vue/components/NcDialog'
import NcIconSvgWrapper from '@nextcloud/vue/components/NcIconSvgWrapper'
import NcListItem from '@nextcloud/vue/components/NcListItem'
import IconArchiveOffOutline from 'vue-material-design-icons/ArchiveOffOutline.vue'
import IconArchiveOutline from 'vue-material-design-icons/ArchiveOutline.vue'
import IconArrowLeft from 'vue-material-design-icons/ArrowLeft.vue'
import IconArrowRight from 'vue-material-design-icons/ArrowRight.vue'
import IconBellOffOutline from 'vue-material-design-icons/BellOffOutline.vue'
import IconBellOutline from 'vue-material-design-icons/BellOutline.vue'
import IconBellRingOutline from 'vue-material-design-icons/BellRingOutline.vue'
import IconBellSleepOutline from 'vue-material-design-icons/BellSleepOutline.vue'
import IconCogOutline from 'vue-material-design-icons/CogOutline.vue'
import IconContentCopy from 'vue-material-design-icons/ContentCopy.vue'
import IconExitToApp from 'vue-material-design-icons/ExitToApp.vue'
import IconMessageAlertOutline from 'vue-material-design-icons/MessageAlertOutline.vue'
import IconMessageBadgeOutline from 'vue-material-design-icons/MessageBadgeOutline.vue'
import IconMinusCircleOutline from 'vue-material-design-icons/MinusCircleOutline.vue'
import IconPhoneRingOutline from 'vue-material-design-icons/PhoneRingOutline.vue'
import IconPlus from 'vue-material-design-icons/Plus.vue'
import IconShieldLockOutline from 'vue-material-design-icons/ShieldLockOutline.vue'
import IconStar from 'vue-material-design-icons/Star.vue' // Filled for better indication
import IconTagMultipleOutline from 'vue-material-design-icons/TagMultipleOutline.vue'
import IconTagOutline from 'vue-material-design-icons/TagOutline.vue'
import IconTrashCanOutline from 'vue-material-design-icons/TrashCanOutline.vue'
import IconVideo from 'vue-material-design-icons/Video.vue' // Filled for better indication
import ConfirmDialog from '../../UIShared/ConfirmDialog.vue'
import ConversationIcon from './../../ConversationIcon.vue'
import IconMarkChatRead from '../../../../img/material-icons/mark-chat-read.svg?raw'
import IconVolumeHighOutline from '../../../../img/material-icons/volume-high-outline.svg?raw'
import { useConversationInfo } from '../../../composables/useConversationInfo.ts'
import { useCurrentTime } from '../../../composables/useCurrentTime.ts'
import { AVATAR, CONVERSATION, PARTICIPANT } from '../../../constants.ts'
import { getTalkConfig, hasTalkFeature } from '../../../services/CapabilitiesManager.ts'
import { useConversationTagsStore } from '../../../stores/conversationTags.ts'
import { isClassifiedConversation } from '../../../utils/conversation.ts'
import { formatDateTime, getDiffInDays } from '../../../utils/formattedTime.ts'
import { copyConversationLinkToClipboard } from '../../../utils/handleUrl.ts'

const supportsArchive = hasTalkFeature('local', 'archived-conversations-v2')
const supportImportantConversations = hasTalkFeature('local', 'important-conversations')
const supportSensitiveConversations = hasTalkFeature('local', 'sensitive-conversations')
const supportTags = hasTalkFeature('local', 'conversation-tags')

const notificationLevels = [
	{ value: PARTICIPANT.NOTIFY.ALWAYS, label: t('spreed', 'All messages'), icon: IconBellRingOutline },
	{ value: PARTICIPANT.NOTIFY.MENTION, label: t('spreed', '@-mentions only'), icon: IconBellOutline },
	{ value: PARTICIPANT.NOTIFY.NEVER, label: t('spreed', 'Off'), icon: IconBellOffOutline },
]

export default {
	name: 'ConversationItem',

	components: {
		ConversationIcon,
		IconArchiveOutline,
		IconArchiveOffOutline,
		IconArrowLeft,
		IconArrowRight,
		IconBellOutline,
		IconCogOutline,
		IconContentCopy,
		IconTrashCanOutline,
		IconExitToApp,
		IconMessageAlertOutline,
		IconMessageBadgeOutline,
		IconPhoneRingOutline,
		IconPlus,
		IconShieldLockOutline,
		IconStar,
		IconMinusCircleOutline,
		IconTagMultipleOutline,
		IconTagOutline,
		IconVideo,
		NcActionButton,
		NcActionSeparator,
		NcButton,
		NcDialog,
		NcIconSvgWrapper,
		NcListItem,
	},

	props: {
		isSearchResult: {
			type: Boolean,
			default: false,
		},

		item: {
			type: Object,
			default() {
				return {
					token: '',
					participants: [],
					participantType: 0,
					unreadMessages: 0,
					unreadMention: false,
					objectType: '',
					type: 0,
					displayName: '',
					isFavorite: false,
					notificationLevel: PARTICIPANT.NOTIFY.DEFAULT,
					notificationCalls: PARTICIPANT.NOTIFY_CALLS.ON,
					canDeleteConversation: false,
					canLeaveConversation: false,
					hasCall: false,
					isImportant: false,
					isSensitive: false,
				}
			},
		},

		compact: {
			type: Boolean,
			default: false,
		},

		showArchivedIndicator: {
			type: Boolean,
			default: false,
		},

		/**
		 * Overrides route-based active state
		 */
		active: {
			type: Boolean,
			default: undefined,
		},
	},

	emits: ['click'],

	setup(props) {
		const isDarkTheme = useIsDarkTheme()
		const submenu = ref(null)
		const { item, isSearchResult } = toRefs(props)
		const { counterType, conversationInformation } = useConversationInfo({ item, isSearchResult })

		const tagsStore = useConversationTagsStore()
		const currentTime = useCurrentTime()

		return {
			AVATAR,
			IconMarkChatRead,
			supportsArchive,
			supportImportantConversations,
			supportSensitiveConversations,
			supportTags,
			tagsStore,
			submenu,
			isDarkTheme,
			counterType,
			conversationInformation,
			currentTime,
			notificationLevels,
			CONVERSATION,
		}
	},

	data() {
		return {
			isMenuOpen: false,
		}
	},

	computed: {
		canFavorite() {
			return this.item.participantType !== PARTICIPANT.TYPE.USER_SELF_JOINED
		},

		labelRead() {
			return this.item.unreadMessages ? t('spreed', 'Mark as read') : t('spreed', 'Mark as unread')
		},

		labelFavorite() {
			return this.item.isFavorite ? t('spreed', 'Remove from favorites') : t('spreed', 'Add to favorites')
		},

		labelArchive() {
			return this.item.isArchived
				? t('spreed', 'Unarchive conversation')
				: t('spreed', 'Archive conversation')
		},

		labelImportantHint() {
			return t('spreed', 'Ignore "Do not disturb"')
		},

		to() {
			return this.item?.token
				? { name: 'conversation', params: { token: this.item.token } }
				: null
		},

		isActive() {
			return this.$route?.params?.token === this.item.token
		},

		isHighlighted() {
			return this.active ?? this.isActive
		},

		notificationLevel() {
			return this.item.notificationLevel.toString()
		},

		currentTagIds() {
			return this.item.tagIds ?? []
		},

		notificationCalls() {
			return this.item.notificationCalls === PARTICIPANT.NOTIFY_CALLS.ON
		},

		showCallNotificationSettings() {
			return getTalkConfig(this.item.token, 'call', 'enabled')
				&& (!this.item.remoteServer || hasTalkFeature(this.item.token, 'federation-v2'))
		},

		lastActivityTimeString() {
			const timestampInMs = (this.item.lastMessage?.timestamp ?? this.item.lastActivity ?? 0) * 1_000
			if (timestampInMs === 0) {
				return ''
			}

			const diffInDays = Math.abs(getDiffInDays(timestampInMs))
			if (diffInDays === 0) {
				// Today
				return formatDateTime(timestampInMs, 'shortTime')
			} else if (diffInDays < 7) {
				// Within a week
				return formatDateTime(timestampInMs, 'shortWeekday')
			}

			const isSameYear = new Date(timestampInMs).getFullYear() === new Date().getFullYear()
			return formatDateTime(timestampInMs, isSameYear ? 'shortDateSameYear' : 'shortDate')
		},

		isMutePaused() {
			return this.item.muteUntil * 1000 > this.currentTime.valueOf()
		},

		indicators() {
			const indicators = []
			if (this.showArchivedIndicator && this.item.isArchived) {
				indicators.push({ component: IconArchiveOutline, text: t('spreed', 'Archived') })
			}
			if (this.isMutePaused) {
				indicators.push({ component: IconBellSleepOutline, text: t('spreed', 'Notifications paused') })
			} else if (this.item.notificationLevel === PARTICIPANT.NOTIFY.NEVER) {
				indicators.push({ component: IconBellOffOutline, text: t('spreed', 'Notifications off') })
			}
			return indicators
		},

		isVoiceRoom() {
			return !!(this.item.attributes & CONVERSATION.ATTRIBUTE.VOICE_ROOM)
		},

		isClassified() {
			return isClassifiedConversation(this.item)
		},

		iconType() {
			if (this.item.hasCall) {
				return {
					component: IconVideo,
					color: '#E9322D',
					text: t('spreed', 'Call in progress'),
				}
			} else if (!supportTags && this.item.isFavorite) {
				return {
					component: IconStar,
					color: this.isDarkTheme ? '#FFCC00' : 'currentColor',
					text: t('spreed', 'Favorite'),
				}
			} else if (this.isVoiceRoom) {
				return {
					component: h(NcIconSvgWrapper, { svg: IconVolumeHighOutline, inline: true, style: { color: 'var(--color-text-maxcontrast)' } }),
					text: t('spreed', 'Voice room'),
				}
			}
			return null
		},
	},

	watch: {
		isMenuOpen(value) {
			// The menu closes on an outside left click only, so also close it on an outside right-click
			if (value) {
				document.addEventListener('contextmenu', this.handleOutsideContextmenu)
			} else {
				document.removeEventListener('contextmenu', this.handleOutsideContextmenu)
			}
		},
	},

	beforeUnmount() {
		document.removeEventListener('contextmenu', this.handleOutsideContextmenu)
	},

	methods: {
		t,
		handleCopyLink() {
			copyConversationLinkToClipboard(this.item.token)
		},

		toggleReadConversation() {
			if (this.item.unreadMessages) {
				this.$store.dispatch('clearLastReadMessage', { token: this.item.token })
			} else {
				this.$store.dispatch('markConversationUnread', { token: this.item.token })
			}
		},

		showConversationSettings() {
			emit('show-conversation-settings', { token: this.item.token })
		},

		/**
		 * Deletes the conversation.
		 */
		async deleteConversation() {
			const confirmDeleteConversation = await spawnDialog(ConfirmDialog, {
				name: t('spreed', 'Delete conversation'),
				message: t('spreed', 'Do you really want to delete "{displayName}"?', {
					displayName: this.item.displayName,
				}, { escape: false, sanitize: false }),
				buttons: [
					{ label: t('spreed', 'No'), variant: 'tertiary', callback: () => undefined },
					{ label: t('spreed', 'Yes'), variant: 'error', callback: () => true },
				],
			})

			if (!confirmDeleteConversation) {
				return
			}

			try {
				if (this.isActive) {
					await this.$router.push({ name: 'root' })
						.catch((failure) => !isNavigationFailure(failure, NavigationFailureType.duplicated) && Promise.reject(failure))
				}
				await this.$store.dispatch('deleteConversationFromServer', { token: this.item.token })
			} catch (error) {
				console.error(`Error while deleting conversation ${error}`)
				showError(t('spreed', 'Error while deleting conversation'))
			}
		},

		/**
		 * Deletes the current user from the conversation.
		 */
		async leaveConversation() {
			const customMessages = [
				t('spreed', 'Do you really want to leave "{displayName}"?', {
					displayName: this.item.displayName,
				}, { escape: false, sanitize: false }),
			]

			const buttons = [
				{ label: t('spreed', 'No'), variant: 'tertiary', callback: () => undefined },
				{ label: t('spreed', 'Yes'), variant: 'warning', callback: () => true },
			]

			if (supportsArchive && !this.item.isArchived) {
				// Offer archiving option as an alternative to leaving the conversation
				customMessages.push(t('spreed', 'You can archive this conversation instead.'))
				buttons.splice(1, 0, {
					label: t('spreed', 'Archive conversation'),
					variant: 'secondary',
					callback: () => {
						this.toggleArchiveConversation()
						return undefined
					},
				})
			}

			const confirmLeaveConversation = await spawnDialog(ConfirmDialog, {
				name: t('spreed', 'Leave conversation'),
				customMessages,
				buttons,
			})

			if (!confirmLeaveConversation) {
				return
			}

			try {
				if (this.isActive) {
					await this.$router.push({ name: 'root' })
						.catch((failure) => !isNavigationFailure(failure, NavigationFailureType.duplicated) && Promise.reject(failure))
				}
				await this.$store.dispatch('removeCurrentUserFromConversation', { token: this.item.token })
			} catch (error) {
				if (error?.response?.status === 400) {
					showError(t('spreed', 'You need to promote a new moderator before you can leave the conversation.'))
				} else {
					console.error(`Error while removing yourself from conversation ${error}`)
				}
			}
		},

		async toggleFavoriteConversation() {
			this.$store.dispatch('toggleFavorite', this.item)
		},

		async toggleArchiveConversation() {
			this.$store.dispatch('toggleArchive', this.item)
		},

		isTagAssigned(tagId) {
			return this.currentTagIds.includes(tagId)
		},

		async toggleTag(tagId) {
			const newIds = this.isTagAssigned(tagId)
				? this.currentTagIds.filter((id) => id !== tagId)
				: [...this.currentTagIds, tagId]
			this.assignToTags(newIds)
		},

		async assignToTags(tagIds) {
			const removedTagIds = this.currentTagIds.filter((id) => !tagIds.includes(id))
			await this.$store.dispatch('assignConversationToTags', {
				token: this.item.token,
				tagIds,
			})
			// The server deletes a custom tag once no conversation uses it.
			if (removedTagIds.length > 0) {
				await this.tagsStore.fetchTags()
			}
		},

		async handleCreateTag() {
			const name = await spawnDialog(ConfirmDialog, {
				name: t('spreed', 'New tag'),
				isForm: true,
				inputProps: { label: t('spreed', 'Tag name') },
				buttons: [
					{ label: t('spreed', 'Cancel'), variant: 'tertiary', callback: () => undefined },
					{ label: t('spreed', 'Save'), variant: 'primary', type: 'submit', callback: () => true },
				],
			})
			if (!name) {
				return
			}
			try {
				const tag = await this.tagsStore.createTag(name)
				if (tag) {
					await this.assignToTags([...this.currentTagIds, tag.id])
				}
			} catch (error) {
				console.error('Failed to create tag:', error)
			}
		},

		/**
		 * Set the notification level for the conversation
		 *
		 * @param {number} level The notification level to set.
		 */
		async setNotificationLevel(level) {
			await this.$store.dispatch('setNotificationLevel', {
				token: this.item.token,
				notificationLevel: level,
			})
		},

		/**
		 * Set the call notification level for the conversation
		 *
		 * @param {boolean} value Whether or not call notifications are enabled
		 */
		async setNotificationCalls(value) {
			await this.$store.dispatch('setNotificationCalls', {
				token: this.item.token,
				notificationCalls: value ? PARTICIPANT.NOTIFY_CALLS.ON : PARTICIPANT.NOTIFY_CALLS.OFF,
			})
		},

		/**
		 * Toggle the important flag for the conversation
		 *
		 * @param {boolean} isImportant The important flag to set.
		 */
		async toggleImportant(isImportant) {
			await this.$store.dispatch('toggleImportant', { token: this.item.token, isImportant })
		},

		/**
		 * Toggle the sensitive flag for the conversation
		 *
		 * @param {boolean} isSensitive The sensitive flag to set.
		 */
		async toggleSensitive(isSensitive) {
			await this.$store.dispatch('toggleSensitive', { token: this.item.token, isSensitive })
		},

		onClick() {
			// add as temporary item that will refresh after the joining process is complete
			if (this.isSearchResult) {
				this.$store.dispatch('addConversation', this.item)
			}
			this.$emit('click')
		},

		onActionClick() {
			this.onClick()
			// NcActionButton is not a RouterLink, so we should route user manually
			this.$router.push(this.to)
				.catch((err) => console.debug(`Error while pushing the new conversation's route: ${err}`))
		},

		/**
		 * Open the conversation actions menu on right-click.
		 * Keep the native menu for Shift+right-click.
		 *
		 * @param {MouseEvent} event native contextmenu event
		 */
		async handleContextmenu(event) {
			const listItem = this.$refs.listItem
			if (event.shiftKey || this.isMenuOpen || !listItem.hasActions) {
				return
			}

			event.preventDefault()
			listItem.showActions()
			await this.$nextTick()
			listItem.$refs.actions?.openMenu()
		},

		/**
		 * Close the actions menu when right-clicking outside of this conversation
		 *
		 * @param {MouseEvent} event native contextmenu event
		 */
		handleOutsideContextmenu(event) {
			if (this.$el.contains(event.target) || event.target.closest?.('.v-popper__popper')) {
				return
			}
			this.$refs.listItem.$refs.actions?.closeMenu(false)
		},

		handleActionsMenuOpen(open) {
			this.isMenuOpen = open
			if (!open) {
				this.submenu = null
			}
		},
	},
}
</script>

<style lang="scss" scoped>
.critical > :deep(.action-button) {
	color: var(--color-text-error);
}

.conversation {
	// Overwrite NcListItem styles to reduce timestamp size and fit two lines in 40px height limit
	& :deep(.list-item .list-item-content__details) {
		justify-content: flex-start;
		font-size: var(--font-size-small);
	}
	& :deep(.list-item .list-item-details__details) {
		display: flex;
		align-items: center;
		gap: calc(var(--default-grid-baseline) / 2);
	}
	& :deep(.list-item .list-item-details__extra) {
		margin-block-start: 0;
	}
	& :deep(.list-item .counter-bubble__counter) {
		--counter-bubble-height: 20px !important;
	}

	&:deep(.list-item-content__name) {
		display: flex;
		gap: calc(var(--default-grid-baseline) / 2);
	}

	&--compact {
		padding-block: 2px !important; // Overwrite list-item 4px padding
		&__read {
			&:deep(.list-item-content__name) {
				font-weight: 400;
			}
		}
	}

	&__subname {
		display: flex;
		gap: var(--default-grid-baseline);

		&-actor {
			flex: 0 1 auto;
			overflow: hidden;
			text-overflow: ellipsis;
			white-space: nowrap;
		}
		&-icon {
			flex-shrink: 0;
		}
		&-message {
			flex: 1 1 0;
			overflow: hidden;
			text-overflow: ellipsis;
			white-space: nowrap;
		}
	}
}

.text {
	overflow: hidden;
	text-overflow: ellipsis;
	white-space: nowrap;
}

:deep(.dialog) {
	padding-block: 0 8px;
	padding-inline: 12px 8px;
}
</style>
