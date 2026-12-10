<!--
  - SPDX-FileCopyrightText: 2021 Nextcloud GmbH and Nextcloud contributors
  - SPDX-License-Identifier: AGPL-3.0-or-later
-->

<template>
	<div v-click-outside="handleClickOutside">
		<template v-if="!isReactionsMenuOpen">
			<NcButton
				v-if="canReact"
				variant="tertiary"
				:aria-label="t('spreed', 'Add a reaction to this message')"
				:title="t('spreed', 'Add a reaction to this message')"
				@click="openReactionsMenu">
				<template #icon>
					<IconEmoticonOutline :size="20" />
				</template>
			</NcButton>
			<NcButton
				v-if="canReply"
				variant="tertiary"
				:aria-label="t('spreed', 'Reply')"
				:title="t('spreed', 'Reply')"
				@click="handleReply">
				<template #icon>
					<IconArrowLeftTop class="bidirectional-icon" :size="20" />
				</template>
			</NcButton>
			<NcButton
				v-if="!isActionMenuOpen"
				variant="tertiary"
				:aria-label="t('spreed', 'More actions')"
				:title="t('spreed', 'More actions')"
				@click="onMenuOpen">
				<template #icon>
					<IconDotsHorizontal :size="20" />
				</template>
			</NcButton>
			<div v-else :style="actionsAnchorStyle">
				<NcActions
					forceMenu
					open
					:aria-label="t('spreed', 'More actions')"
					:title="t('spreed', 'More actions')"
					:placement="actionsPlacement"
					:boundariesElement
					@close="onMenuClose">
					<template v-if="submenu === null">
						<!-- Message timestamp -->
						<NcActionText>
							<template #icon>
								<span
									v-if="readInfo.showCommonReadIcon"
									:title="readInfo.commonReadIconTitle"
									:aria-label="readInfo.commonReadIconTitle">
									<IconCheckAll :size="16" />
								</span>
								<span
									v-else-if="readInfo.showSentIcon"
									:title="readInfo.sentIconTitle"
									:aria-label="readInfo.sentIconTitle">
									<IconCheck :size="16" />
								</span>
								<IconClockOutline v-else :size="20" />
							</template>
							{{ messageDateTime }}
						</NcActionText>
						<!-- Edited message timestamp -->
						<NcActionText
							v-if="message.lastEditTimestamp"
							class="label-timestamp"
							:name="lastEditActorLabel">
							<template #icon>
								<IconClockEditOutline :size="20" />
							</template>
							{{ editedDateTime }}
						</NcActionText>
						<!-- Expiring message timestamp -->
						<NcActionText
							v-if="message.expirationTimestamp"
							class="label-timestamp"
							:name="expirationLabel">
							<template #icon>
								<IconDeleteClockOutline :size="20" />
							</template>
							{{ expirationDateTime }}
						</NcActionText>
						<NcActionText
							v-if="isMessagePinned"
							class="label-timestamp"
							:name="pinDurationLabel ? pinAuthorLabel : undefined">
							<template #icon>
								<IconPin :size="20" />
							</template>
							{{ pinDurationLabel || pinAuthorLabel }}
						</NcActionText>
						<!-- Silent message information -->
						<NcActionText v-if="readInfo.showSilentIcon">
							<template #icon>
								<IconBellOffOutline :size="16" />
							</template>
							{{ readInfo.silentIconTitle }}
						</NcActionText>
						<NcActionSeparator />

						<NcActionButton
							v-if="supportReminders && !isCurrentGuest"
							key="set-reminder-menu"
							isMenu
							@click.stop="submenu = 'reminder'">
							<template #icon>
								<IconAlarm :size="20" />
							</template>
							{{ t('spreed', 'Set reminder') }}
						</NcActionButton>
						<template v-if="supportPinMessage && isModerator">
							<NcActionButton
								v-if="!isMessagePinned"
								key="pin-message"
								isMenu
								@click.stop="submenu = 'pin'">
								<template #icon>
									<IconPin :size="20" />
								</template>
								{{ t('spreed', 'Pin message') }}
							</NcActionButton>
							<NcActionButton
								v-if="isMessagePinned"
								key="unpin-message"
								closeAfterClick
								@click="unpinMessage">
								<template #icon>
									<IconUnpin :size="20" />
								</template>
								{{ t('spreed', 'Unpin message') }}
							</NcActionButton>
						</template>
						<NcActionButton
							v-if="isPrivateReplyable"
							key="reply-privately"
							closeAfterClick
							@click.stop="handlePrivateReply">
							<template #icon>
								<IconAccountOutline :size="20" />
							</template>
							{{ t('spreed', 'Reply privately') }}
						</NcActionButton>
						<NcActionButton
							v-if="isEditable"
							key="edit-message"
							:aria-label="t('spreed', 'Edit message')"
							closeAfterClick
							@click.stop="editMessage">
							<template #icon>
								<IconPencilOutline :size="20" />
							</template>
							{{ t('spreed', 'Edit message') }}
						</NcActionButton>
						<NcActionButton
							v-if="!isFileShareWithoutCaption"
							key="copy-message"
							closeAfterClick
							@click.stop="handleCopyMessageText">
							<template #icon>
								<IconContentCopy :size="20" />
							</template>
							{{ t('spreed', 'Copy message') }}
						</NcActionButton>
						<NcActionButton
							key="copy-message-link"
							closeAfterClick
							@click.stop="handleCopyMessageLink">
							<template #icon>
								<IconOpenInNew :size="20" />
							</template>
							{{ t('spreed', 'Copy message link') }}
						</NcActionButton>
						<NcActionButton
							key="mark-as-unread"
							closeAfterClick
							@click.stop="handleMarkAsUnread">
							<template #icon>
								<IconMessageBadgeOutline :size="20" />
							</template>
							{{ t('spreed', 'Mark as unread') }}
						</NcActionButton>
						<template v-if="isFileShare">
							<NcActionSeparator />
							<NcActionLink :href="messageFile.link">
								<template #icon>
									<IconFileOutline :size="20" />
								</template>
								{{ isSharedFolder ? t('spreed', 'Go to folder') : t('spreed', 'Go to file') }}
							</NcActionLink>
							<NcActionLink
								v-if="!hideDownloadOption"
								:href="linkToFileDownload"
								:download="downloadFileName"
								closeAfterClick>
								<template #icon>
									<NcIconSvgWrapper :svg="IconFileDownload" :size="20" />
								</template>
								<!-- TRANSLATORS: to download a folder/file -->
								{{ isSharedFolder ? t('spreed', 'Download folder') : t('spreed', 'Download file') }}
							</NcActionLink>
						</template>
						<template v-if="isThreadStarterMessage">
							<NcActionSeparator />
							<NcActionButton
								closeAfterClick
								@click="threadId = message.threadId">
								<template #icon>
									<IconForumOutline :size="20" />
								</template>
								{{ t('spreed', 'Go to thread') }}
							</NcActionButton>
							<NcActionButton
								v-if="isModeratorOrOwner"
								key="edit-thread"
								closeAfterClick
								@click.stop="renameThread">
								<template #icon>
									<IconPencilOutline :size="20" />
								</template>
								{{ t('spreed', 'Edit thread details') }}
							</NcActionButton>
						</template>
						<NcActionButton
							v-if="canForwardMessage && !isInNoteToSelf"
							key="forward-to-note"
							closeAfterClick
							@click="forwardToNote">
							<template #icon>
								<IconNoteEditOutline :size="20" />
							</template>
							{{ t('spreed', 'Note to self') }}
						</NcActionButton>
						<NcActionButton
							v-if="canForwardMessage"
							key="forward-message"
							closeAfterClick
							@click.stop="openForwarder">
							<template #icon>
								<IconArrowRightTop class="bidirectional-icon" :size="20" />
							</template>
							{{ t('spreed', 'Forward message') }}
						</NcActionButton>
						<!-- External message actions registered by other apps are hidden
							in classified conversations to prevent leaking message content -->
						<template v-if="!isClassified && messageActions.length > 0">
							<NcActionSeparator />
							<NcActionButton
								v-for="action in messageActions"
								:key="action.label"
								:icon="action.icon"
								closeAfterClick
								@click="handleMessageAction(action)">
								{{ action.label }}
							</NcActionButton>
						</template>
						<NcActionButton
							v-if="isTranslationAvailable && !isFileShareWithoutCaption && !isClassified"
							key="translate-message"
							closeAfterClick
							@click="handleTranslateMessage">
							<template #icon>
								<IconTranslate :size="20" />
							</template>
							{{ t('spreed', 'Translate') }}
						</NcActionButton>
						<template v-if="isDeleteable">
							<NcActionSeparator />
							<NcActionButton
								key="delete-message"
								closeAfterClick
								@click.stop="handleDelete">
								<template #icon>
									<IconTrashCanOutline :size="20" />
								</template>
								{{ t('spreed', 'Delete') }}
							</NcActionButton>
						</template>
					</template>

					<template v-else-if="supportReminders && submenu === 'reminder'">
						<NcActionButton
							key="action-back"
							:aria-label="t('spreed', 'Back')"
							@click.stop="submenu = null">
							<template #icon>
								<IconArrowLeft class="bidirectional-icon" />
							</template>
							{{ t('spreed', 'Back') }}
						</NcActionButton>

						<NcActionButton
							v-if="currentReminder"
							key="remove-reminder"
							closeAfterClick
							@click.stop="removeReminder">
							<template #icon>
								<IconCloseCircleOutline :size="20" />
							</template>
							{{ clearReminderLabel }}
						</NcActionButton>

						<NcActionSeparator />

						<NcActionButton
							v-for="option in getCustomDateOptions()"
							:key="option.key"
							:aria-label="option.ariaLabel"
							closeAfterClick
							@click.stop="setReminder(option.timestamp)">
							{{ option.label }}
						</NcActionButton>

						<!-- Custom DateTime picker for the reminder -->
						<NcActionSeparator />

						<NcActionInput
							v-model="customReminderDateTime"
							type="datetime-local"
							isNativePicker
							:min="new Date()">
							<template #icon>
								<IconCalendarClockOutline :size="20" />
							</template>
						</NcActionInput>

						<NcActionButton
							key="set-reminder"
							:aria-label="t('spreed', 'Set custom reminder')"
							closeAfterClick
							@click.stop="setReminder(customReminderTimestamp)">
							<template #icon>
								<IconCheck :size="20" />
							</template>
							{{ t('spreed', 'Set custom reminder') }}
						</NcActionButton>
					</template>
					<template v-else-if="submenu === 'pin'">
						<NcActionButton
							key="action-back"
							:aria-label="t('spreed', 'Back')"
							@click.stop="submenu = null">
							<template #icon>
								<IconArrowLeft class="bidirectional-icon" />
							</template>
							{{ t('spreed', 'Back') }}
						</NcActionButton>

						<NcActionSeparator />

						<NcActionCaption :name="t('spreed', 'Keep pinned for')" />
						<NcActionButton
							v-for="option in PIN_DURATION_OPTIONS"
							:key="option.key"
							:aria-label="option.ariaLabel"
							closeAfterClick
							@click.stop="pinMessage(option.value)">
							{{ option.label }}
						</NcActionButton>

						<NcActionSeparator />

						<NcActionInput
							v-model="customPinDateTime"
							type="datetime-local"
							isNativePicker
							:min="new Date()">
							<template #icon>
								<IconCalendarClockOutline :size="20" />
							</template>
						</NcActionInput>

						<NcActionButton
							key="set-pin-custom"
							:aria-label="t('spreed', 'Set custom period')"
							closeAfterClick
							@click.stop="pinMessage({ custom: customPinTimestamp })">
							<template #icon>
								<IconCheck :size="20" />
							</template>
							{{ t('spreed', 'Set custom period') }}
						</NcActionButton>
					</template>
				</NcActions>
			</div>
		</template>

		<template v-else>
			<NcButton
				variant="tertiary"
				:aria-label="t('spreed', 'Close reactions menu')"
				@click="closeReactionsMenu">
				<template #icon>
					<IconArrowLeft class="bidirectional-icon" :size="20" />
				</template>
			</NcButton>
			<NcButton
				v-for="emoji in frequentlyUsedEmojis"
				:key="emoji"
				variant="tertiary"
				:aria-label="t('spreed', 'React with {emoji}', { emoji })"
				@click="handleReactionClick(emoji, true)">
				<template #icon>
					<span>{{ emoji }}</span>
				</template>
			</NcButton>

			<NcEmojiPicker
				:boundary="boundariesElement"
				placement="auto"
				@select="handleReactionClick"
				@afterShow="onEmojiPickerOpen"
				@afterHide="onEmojiPickerClose">
				<NcButton
					variant="tertiary"
					:aria-label="t('spreed', 'React with another emoji')">
					<template #icon>
						<IconPlus :size="20" />
					</template>
				</NcButton>
			</NcEmojiPicker>
		</template>
	</div>
</template>

<script>
import { getCurrentUser } from '@nextcloud/auth'
import { showError, showSuccess } from '@nextcloud/dialogs'
import { t } from '@nextcloud/l10n'
import { spawnDialog } from '@nextcloud/vue/functions/dialog'
import { emojiAddRecent, emojiSearch } from '@nextcloud/vue/functions/emoji'
import { vOnClickOutside as ClickOutside } from '@vueuse/components'
import { toRefs } from 'vue'
import NcActionButton from '@nextcloud/vue/components/NcActionButton'
import NcActionCaption from '@nextcloud/vue/components/NcActionCaption'
import NcActionInput from '@nextcloud/vue/components/NcActionInput'
import NcActionLink from '@nextcloud/vue/components/NcActionLink'
import NcActions from '@nextcloud/vue/components/NcActions'
import NcActionSeparator from '@nextcloud/vue/components/NcActionSeparator'
import NcActionText from '@nextcloud/vue/components/NcActionText'
import NcButton from '@nextcloud/vue/components/NcButton'
import NcEmojiPicker from '@nextcloud/vue/components/NcEmojiPicker'
import NcIconSvgWrapper from '@nextcloud/vue/components/NcIconSvgWrapper'
import IconAccountOutline from 'vue-material-design-icons/AccountOutline.vue'
import IconAlarm from 'vue-material-design-icons/Alarm.vue'
import IconArrowLeft from 'vue-material-design-icons/ArrowLeft.vue'
import IconArrowLeftTop from 'vue-material-design-icons/ArrowLeftTop.vue'
import IconArrowRightTop from 'vue-material-design-icons/ArrowRightTop.vue'
import IconBellOffOutline from 'vue-material-design-icons/BellOffOutline.vue'
import IconCalendarClockOutline from 'vue-material-design-icons/CalendarClockOutline.vue'
import IconCheck from 'vue-material-design-icons/Check.vue'
import IconCheckAll from 'vue-material-design-icons/CheckAll.vue'
import IconClockEditOutline from 'vue-material-design-icons/ClockEditOutline.vue'
import IconClockOutline from 'vue-material-design-icons/ClockOutline.vue'
import IconCloseCircleOutline from 'vue-material-design-icons/CloseCircleOutline.vue'
import IconContentCopy from 'vue-material-design-icons/ContentCopy.vue'
import IconDeleteClockOutline from 'vue-material-design-icons/DeleteClockOutline.vue'
import IconDotsHorizontal from 'vue-material-design-icons/DotsHorizontal.vue'
import IconEmoticonOutline from 'vue-material-design-icons/EmoticonOutline.vue'
import IconFileOutline from 'vue-material-design-icons/FileOutline.vue'
import IconForumOutline from 'vue-material-design-icons/ForumOutline.vue'
import IconMessageBadgeOutline from 'vue-material-design-icons/MessageBadgeOutline.vue'
import IconNoteEditOutline from 'vue-material-design-icons/NoteEditOutline.vue'
import IconOpenInNew from 'vue-material-design-icons/OpenInNew.vue'
import IconPencilOutline from 'vue-material-design-icons/PencilOutline.vue'
import IconUnpin from 'vue-material-design-icons/PinOffOutline.vue'
import IconPin from 'vue-material-design-icons/PinOutline.vue'
import IconPlus from 'vue-material-design-icons/Plus.vue'
import IconTranslate from 'vue-material-design-icons/Translate.vue'
import IconTrashCanOutline from 'vue-material-design-icons/TrashCanOutline.vue'
import MessageTranslateDialog from './MessageTranslateDialog.vue'
import IconFileDownload from '../../../../../../img/material-icons/file-download.svg?raw'
import { useGetThreadId } from '../../../../../composables/useGetThreadId.ts'
import { useMessageInfo } from '../../../../../composables/useMessageInfo.ts'
import { ATTENDEE, CONVERSATION, MESSAGE, PARTICIPANT, SHARED_ITEM } from '../../../../../constants.ts'
import { getTalkConfig, hasTalkFeature } from '../../../../../services/CapabilitiesManager.ts'
import { getMessageReminder, removeMessageReminder, setMessageReminder } from '../../../../../services/remindersService.js'
import { useActorStore } from '../../../../../stores/actor.ts'
import { useChatExtrasStore } from '../../../../../stores/chatExtras.ts'
import { useIntegrationsStore } from '../../../../../stores/integrations.js'
import { useReactionsStore } from '../../../../../stores/reactions.js'
import { useSharedItemsStore } from '../../../../../stores/sharedItems.ts'
import { isClassifiedConversation } from '../../../../../utils/conversation.ts'
import { generatePublicShareDownloadUrl, generateUserFileUrl, generateUserFolderUrl } from '../../../../../utils/davUtils.ts'
import { convertToUnix, formatDateTime, ONE_DAY_IN_MS } from '../../../../../utils/formattedTime.ts'
import { getCustomDateOptions } from '../../../../../utils/getCustomDateOptions.ts'
import { copyConversationLinkToClipboard } from '../../../../../utils/handleUrl.ts'
import { getFileKeys } from '../../../../../utils/message.ts'
import { parseMentions } from '../../../../../utils/textParse.ts'

const PIN_DURATION_OPTIONS = [
	{ key: '24_hours', label: t('spreed', '24 hours'), value: { duration: ONE_DAY_IN_MS } },
	{ key: '7_days', label: t('spreed', '7 days'), value: { duration: 7 * ONE_DAY_IN_MS } },
	{ key: '30_days', label: t('spreed', '30 days'), value: { duration: 30 * ONE_DAY_IN_MS } },
	{ key: 'indefinitely', label: t('spreed', 'Until unpin'), value: { custom: 0 } },
]

export default {
	name: 'MessageButtonsBar',

	components: {
		NcActionButton,
		NcActionCaption,
		NcActionInput,
		NcActionLink,
		NcActionSeparator,
		NcActionText,
		NcActions,
		NcButton,
		NcEmojiPicker,
		NcIconSvgWrapper,
		// Icons
		IconAccountOutline,
		IconAlarm,
		IconArrowLeft,
		IconBellOffOutline,
		IconCalendarClockOutline,
		IconCloseCircleOutline,
		IconCheck,
		IconCheckAll,
		IconClockEditOutline,
		IconClockOutline,
		IconContentCopy,
		IconDeleteClockOutline,
		IconDotsHorizontal,
		IconTrashCanOutline,
		IconEmoticonOutline,
		IconMessageBadgeOutline,
		IconFileOutline,
		IconForumOutline,
		IconNoteEditOutline,
		IconOpenInNew,
		IconPencilOutline,
		IconPin,
		IconPlus,
		IconArrowLeftTop,
		IconArrowRightTop,
		IconTranslate,
		IconUnpin,
	},

	directives: {
		ClickOutside,
	},

	inject: ['getMessagesListScroller'],

	props: {
		previousMessageId: {
			type: [String, Number],
			required: true,
		},

		message: {
			type: Object,
			required: true,
		},

		isActionMenuOpen: {
			type: Boolean,
			required: true,
		},

		/**
		 * Viewport coordinates to anchor the actions menu to (e.g. a right-click position)
		 */
		actionMenuPosition: {
			type: Object,
			default: null,
		},

		isEmojiPickerOpen: {
			type: Boolean,
			required: true,
		},

		isReactionsMenuOpen: {
			type: Boolean,
			required: true,
		},

		isForwarderOpen: {
			type: Boolean,
			required: true,
		},

		isThreadStarterMessage: {
			type: Boolean,
			default: false,
		},

		canReact: {
			type: Boolean,
			required: true,
		},

		readInfo: {
			type: Object,
			required: true,
		},

		richParameters: {
			type: Object,
			required: true,
		},
	},

	emits: ['delete', 'update:isActionMenuOpen', 'update:isEmojiPickerOpen', 'update:isReactionsMenuOpen', 'update:isForwarderOpen', 'reply', 'edit'],

	setup(props) {
		const { message } = toRefs(props)
		const reactionsStore = useReactionsStore()
		const { messageActions } = useIntegrationsStore()
		const actorStore = useActorStore()
		const chatExtrasStore = useChatExtrasStore()
		const threadId = useGetThreadId()
		const sharedItemsStore = useSharedItemsStore()

		const {
			isEditable,
			isDeleteable,
			isCurrentUserOwnMessage,
			isFileShare,
			isFileShareWithoutCaption,
			hideDownloadOption,
			isConversationReadOnly,
			isConversationModifiable,
		} = useMessageInfo(message)
		const supportReminders = hasTalkFeature(message.value.token, 'remind-me-later')
		const supportPinMessage = hasTalkFeature(message.value.token, 'pinned-messages')

		const hasTranslationTaskProviders = getTalkConfig(message.value.token, 'chat', 'has-translation-task-providers')
		const isTranslationAvailable = hasTranslationTaskProviders
			|| (getTalkConfig(message.value.token, 'chat', 'has-translation-providers')
				// Fallback for the desktop client when connecting to Talk 17
				?? getTalkConfig(message.value.token, 'chat', 'translations')?.length > 0)

		// TRANSLATORS: Label in the message menu, followed by the date and time when the expiring message is deleted
		const expirationLabel = t('spreed', 'Expires')

		return {
			IconFileDownload,
			messageActions,
			supportReminders,
			reactionsStore,
			isEditable,
			isCurrentUserOwnMessage,
			isFileShare,
			isFileShareWithoutCaption,
			hideDownloadOption,
			isDeleteable,
			isConversationReadOnly,
			isConversationModifiable,
			hasTranslationTaskProviders,
			isTranslationAvailable,
			actorStore,
			chatExtrasStore,
			threadId,
			getCustomDateOptions,
			sharedItemsStore,
			supportPinMessage,
			PIN_DURATION_OPTIONS,
			expirationLabel,
		}
	},

	data() {
		return {
			frequentlyUsedEmojis: [],
			submenu: null,
			currentReminder: null,
			customReminderTimestamp: new Date().setHours(new Date().getHours() + 2, 0, 0, 0),
			customPinTimestamp: new Date().setMinutes(new Date().getMinutes() + 5, 0, 0, 0),
		}
	},

	computed: {
		conversation() {
			return this.$store.getters.conversation(this.message.token)
		},

		boundariesElement() {
			return this.getMessagesListScroller()
		},

		actionsPlacement() {
			return this.actionMenuPosition ? 'bottom-start' : 'bottom-end'
		},

		// Zero-size anchor at the cursor: the popover positions itself relative to its trigger
		actionsAnchorStyle() {
			if (!this.actionMenuPosition) {
				return { display: 'contents' }
			}
			return {
				position: 'fixed',
				left: `${this.actionMenuPosition.x}px`,
				top: `${this.actionMenuPosition.y}px`,
				transform: 'scale(0)',
				transformOrigin: '0 0',
			}
		},

		isClassified() {
			return isClassifiedConversation(this.conversation)
		},

		isPrivateReplyable() {
			return this.message.isReplyable
				&& (this.conversation.type === CONVERSATION.TYPE.PUBLIC
					|| this.conversation.type === CONVERSATION.TYPE.GROUP)
				&& !this.isCurrentUserOwnMessage
				&& this.message.actorType === ATTENDEE.ACTOR_TYPE.USERS
				&& !this.isCurrentGuest
				&& !this.isClassified
		},

		messageFile() {
			const firstFileKey = getFileKeys(this.message).at(0)
			return this.message.messageParameters[firstFileKey]
		},

		isSharedFolder() {
			return this.messageFile?.mimetype === 'httpd/unix-directory'
		},

		downloadFileName() {
			return this.messageFile.name + (this.isSharedFolder ? '.zip' : '')
		},

		linkToFileDownload() {
			return getCurrentUser()
				? (this.isSharedFolder
						? generateUserFolderUrl(this.messageFile.path)
						: generateUserFileUrl(this.messageFile.path))
				: generatePublicShareDownloadUrl(this.messageFile.link, this.messageFile.path) + (this.isSharedFolder ? '?accept=zip' : '')
		},

		isCurrentGuest() {
			return this.actorStore.isActorGuest
		},

		isDeletedMessage() {
			return this.message.messageType === MESSAGE.TYPE.COMMENT_DELETED
		},

		isPollMessage() {
			return this.message.messageType === MESSAGE.TYPE.COMMENT
				&& this.message.messageParameters?.object?.type === SHARED_ITEM.OBJECT_TYPE.POLL
		},

		isInNoteToSelf() {
			return this.conversation.type === CONVERSATION.TYPE.NOTE_TO_SELF
		},

		canForwardMessage() {
			return !this.isCurrentGuest
				&& !this.isFileShare
				&& !this.isDeletedMessage
				&& !this.isPollMessage
				&& !this.isClassified
		},

		messageDateTime() {
			return formatDateTime(this.message.timestamp * 1000, 'shortDateWithTime')
		},

		editedDateTime() {
			return formatDateTime(this.message.lastEditTimestamp * 1000, 'shortDateWithTime')
		},

		expirationDateTime() {
			return formatDateTime(this.message.expirationTimestamp * 1000, 'shortDateWithTime')
		},

		customReminderDateTime: {
			get() {
				return new Date(this.customReminderTimestamp)
			},

			set(value) {
				if (value !== null) {
					this.customReminderTimestamp = value.valueOf()
				}
			},
		},

		customPinDateTime: {
			get() {
				return new Date(this.customPinTimestamp)
			},

			set(value) {
				if (value !== null) {
					this.customPinTimestamp = value.valueOf()
				}
			},
		},

		clearReminderLabel() {
			if (!this.currentReminder) {
				return ''
			}
			return t('spreed', 'Clear reminder – {timeLocale}', { timeLocale: formatDateTime(this.currentReminder.timestamp * 1000, 'shortWeekdayWithTime') })
		},

		lastEditActorLabel() {
			return t('spreed', 'Edited by {actor}', {
				actor: this.message.lastEditActorDisplayName,
			})
		},

		canReply() {
			return this.message.isReplyable && !this.isConversationReadOnly && (this.conversation.permissions & PARTICIPANT.PERMISSIONS.CHAT) !== 0
		},

		isModerator() {
			return this.$store.getters.isModerator
		},

		isModeratorOrOwner() {
			return this.isCurrentUserOwnMessage || this.isModerator
		},

		pinInfo() {
			return this.message.metaData
		},

		isMessagePinned() {
			return !!this.pinInfo?.pinnedAt
		},

		pinAuthorLabel() {
			if (!this.pinInfo) {
				return ''
			}
			if (this.actorStore.checkIfSelfIsActor({ actorId: this.pinInfo.pinnedActorId, actorType: this.pinInfo.pinnedActorType })) {
				return t('spreed', 'Pinned by you')
			}
			return t('spreed', 'Pinned by {actor}', {
				actor: this.pinInfo.pinnedActorDisplayName,
			})
		},

		pinDurationLabel() {
			if (!this.isMessagePinned || !this.pinInfo || !this.pinInfo.pinnedUntil) {
				return ''
			}

			const absoluteDate = formatDateTime(this.pinInfo.pinnedUntil * 1000, 'shortDateWithTime')
			return t('spreed', 'Until {absoluteDate}', { absoluteDate })
		},
	},

	watch: {
		submenu(value) {
			if (value === 'reminder') {
				this.getReminder()
			}
		},
	},

	methods: {
		t,
		handleReply() {
			if (!this.threadId && this.message.isThread && this.message.id === this.message.threadId) {
				this.threadId = this.message.threadId
			} else {
				this.$emit('reply')
			}
		},

		async handlePrivateReply() {
			// open the 1:1 conversation
			const conversation = await this.$store.dispatch('createOneToOneConversation', this.message.actorId)
			if (hasTalkFeature(conversation.token, 'private-reply') && hasTalkFeature(this.message.token, 'private-reply')) {
				this.chatExtrasStore.setParentIdToReply({
					token: conversation.token,
					id: this.message.id,
				})
				this.chatExtrasStore.setPrivateReplyParentToken({
					token: conversation.token,
					parentToken: this.message.token,
				})
			}
			this.$router
				.push({ name: 'conversation', params: { token: conversation.token } })
				.catch((err) => console.debug(`Error while pushing the new conversation's route: ${err}`))
		},

		async handleCopyMessageText() {
			const parsedText = parseMentions(this.message.message, this.message.messageParameters)

			try {
				await navigator.clipboard.writeText(parsedText)
				showSuccess(t('spreed', 'Message text copied to clipboard'))
			} catch (error) {
				showError(t('spreed', 'Message text could not be copied'))
			}
		},

		handleCopyMessageLink() {
			if (this.message.isThread && this.message.id !== this.message.threadId) {
				copyConversationLinkToClipboard(this.message.token, this.message.id, this.message.threadId)
			} else {
				copyConversationLinkToClipboard(this.message.token, this.message.id)
			}
		},

		async handleMarkAsUnread() {
			// update in backend + visually
			await this.$store.dispatch('updateLastReadMessage', {
				token: this.message.token,
				id: this.previousMessageId,
				updateVisually: true,
			})
		},

		handleReactionClick(selectedEmoji, updateFrequentlyUsed = false) {
			// Add reaction only if user hasn't reacted yet
			if (!this.message.reactionsSelf?.includes(selectedEmoji)) {
				this.reactionsStore.addReactionToMessage({
					token: this.message.token,
					messageId: this.message.id,
					selectedEmoji,
				})

				if (updateFrequentlyUsed) {
					// Manually update value in frequently used emoji (not from EmojiPicker)
					emojiAddRecent(selectedEmoji)
				}
			} else {
				console.debug('user has already reacted, removing reaction')
				this.reactionsStore.removeReactionFromMessage({
					token: this.message.token,
					messageId: this.message.id,
					selectedEmoji,
				})
			}
			this.closeReactionsMenu()
		},

		async handleTranslateMessage() {
			await spawnDialog(MessageTranslateDialog, {
				message: this.message.message,
				richParameters: this.richParameters,
				useTaskProcessing: !!this.hasTranslationTaskProviders,
			})
		},

		handleMessageAction(action) {
			action.callback({ message: this.message, metadata: this.conversation, apiVersion: 'v3' })
		},

		handleDelete() {
			this.$emit('delete')
		},

		onMenuOpen() {
			this.$emit('update:isActionMenuOpen', true)
		},

		onMenuClose() {
			this.$emit('update:isActionMenuOpen', false)
		},

		onEmojiPickerOpen() {
			this.updateFrequentlyUsedEmojis()
			this.$emit('update:isEmojiPickerOpen', true)
		},

		onEmojiPickerClose() {
			this.$emit('update:isEmojiPickerOpen', false)
		},

		openReactionsMenu() {
			this.updateFrequentlyUsedEmojis()
			this.$emit('update:isReactionsMenuOpen', true)
		},

		async forwardToNote() {
			try {
				await this.$store.dispatch('forwardMessage', {
					messageToBeForwarded: this.$store.getters.message(this.message.token, this.message.id),
				})
				showSuccess(t('spreed', 'Message forwarded to "Note to self"'))
			} catch (error) {
				console.error('Error while forwarding message to "Note to self"', error)
				showError(t('spreed', 'Error while forwarding message to "Note to self"'))
			}
		},

		openForwarder() {
			this.$emit('update:isForwarderOpen', true)
		},

		// Making sure that the click is outside the MessageButtonsBar
		handleClickOutside(event) {
			// check if click is inside the emoji picker
			if (event.composedPath().some((element) => element.classList?.contains('v-popper__popper--shown'))) {
				return
			}

			if (event.composedPath().includes(this.$el)) {
				return
			}
			this.closeReactionsMenu()
		},

		closeReactionsMenu() {
			this.$emit('update:isReactionsMenuOpen', false)
			this.$emit('update:isEmojiPickerOpen', false)
		},

		updateFrequentlyUsedEmojis() {
			this.frequentlyUsedEmojis = emojiSearch('', 5).map((emoji) => emoji.native)
		},

		async getReminder() {
			try {
				const response = await getMessageReminder(this.message.token, this.message.id)
				this.currentReminder = response.data.ocs.data
			} catch (error) {
				console.debug(error)
			}
		},

		async removeReminder() {
			try {
				await removeMessageReminder(this.message.token, this.message.id)
				showSuccess(t('spreed', 'A reminder was successfully removed'))
			} catch (error) {
				console.error(error)
				showError(t('spreed', 'Error occurred when removing a reminder'))
			}
		},

		async setReminder(timestamp) {
			try {
				await setMessageReminder(this.message.token, this.message.id, convertToUnix(timestamp))
				showSuccess(t('spreed', 'A reminder was successfully set at {datetime}', {
					datetime: formatDateTime(timestamp, 'longDateWithTime'),
				}))
			} catch (error) {
				console.error(error)
				showError(t('spreed', 'Error occurred when creating a reminder'))
			}
		},

		async renameThread() {
			await this.chatExtrasStore.renameThread(this.message.token, this.message.threadId)
		},

		editMessage() {
			if (!this.isEditable) {
				return
			}
			this.$emit('edit')
		},

		pinMessage({ duration = null, custom = null }) {
			const timestamp = custom ?? (Date.now() + duration)
			this.sharedItemsStore.handlePinMessage(this.message.token, this.message.id, convertToUnix(timestamp))
		},

		unpinMessage() {
			this.sharedItemsStore.handleUnpinMessage(this.message.token, this.message.id)
		},
	},
}
</script>

<style lang="scss" scoped>
.label-timestamp {
	:deep(.action-text__longtext-wrapper) {
		padding: 0;
	}

	:deep(.action-text__name) {
		font-weight: normal;
	}

	:deep(.action-text__longtext) {
		color: var(--color-text-maxcontrast);
	}
}
</style>
