<!--
  - SPDX-FileCopyrightText: 2025 Nextcloud GmbH and Nextcloud contributors
  - SPDX-License-Identifier: AGPL-3.0-or-later
-->

<script setup lang="ts">
import type { BigIntChatMessage } from '../../../../../types/index.ts'
import type { RawTemporaryMessagePayload } from '../../../../../utils/prepareTemporaryMessage.ts'

import { showError } from '@nextcloud/dialogs'
import { t } from '@nextcloud/l10n'
import { computed, inject, ref } from 'vue'
import { useRouter } from 'vue-router'
import { useStore } from 'vuex'
import NcActionButton from '@nextcloud/vue/components/NcActionButton'
import NcActionInput from '@nextcloud/vue/components/NcActionInput'
import NcActions from '@nextcloud/vue/components/NcActions'
import NcActionSeparator from '@nextcloud/vue/components/NcActionSeparator'
import NcActionText from '@nextcloud/vue/components/NcActionText'
import NcButton from '@nextcloud/vue/components/NcButton'
import IconAlarm from 'vue-material-design-icons/Alarm.vue'
import IconArrowLeft from 'vue-material-design-icons/ArrowLeft.vue'
import IconCalendarClockOutline from 'vue-material-design-icons/CalendarClockOutline.vue'
import IconCheck from 'vue-material-design-icons/Check.vue'
import IconDotsHorizontal from 'vue-material-design-icons/DotsHorizontal.vue'
import IconForumOutline from 'vue-material-design-icons/ForumOutline.vue'
import IconPencilOutline from 'vue-material-design-icons/PencilOutline.vue'
import IconSendOutline from 'vue-material-design-icons/SendOutline.vue'
import IconSendVariantClockOutline from 'vue-material-design-icons/SendVariantClockOutline.vue'
import IconTrashCanOutline from 'vue-material-design-icons/TrashCanOutline.vue'
import { useGetThreadId } from '../../../../../composables/useGetThreadId.ts'
import { useTemporaryMessage } from '../../../../../composables/useTemporaryMessage.ts'
import { CONVERSATION, PARTICIPANT } from '../../../../../constants.ts'
import { EventBus } from '../../../../../services/EventBus.ts'
import { useChatExtrasStore } from '../../../../../stores/chatExtras.ts'
import { convertToUnix, formatDateTime } from '../../../../../utils/formattedTime.ts'
import { getCustomDateOptions } from '../../../../../utils/getCustomDateOptions.ts'

const props = defineProps<{
	message: BigIntChatMessage
	isActionMenuOpen: boolean
	/** Viewport coordinates to anchor the actions menu to (e.g. a right-click position) */
	actionMenuPosition?: { x: number, y: number } | null
}>()

const emit = defineEmits<{
	'update:isActionMenuOpen': [value: boolean]
	edit: []
}>()

const getMessagesListScroller = inject('getMessagesListScroller', () => undefined)

const router = useRouter()
const chatExtrasStore = useChatExtrasStore()
const vuexStore = useStore()
const threadId = useGetThreadId()

const { createTemporaryMessage } = useTemporaryMessage()

const submenu = ref<'schedule' | null>(null)
const customScheduleTimestamp = ref(new Date(props.message.timestamp * 1000))

const isThreadReply = computed(() => (props.message.threadId ?? 0) > 0)

const isScheduledSendingFailure = computed(() => props.message.timestamp === 0)

const noWritePermissions = computed(() => {
	const conversation = vuexStore.getters.conversation(props.message.token)

	return conversation.readOnly === CONVERSATION.STATE.READ_ONLY || (conversation.permissions & PARTICIPANT.PERMISSIONS.CHAT) === 0
})

const messageDateTime = computed(() => {
	if (isScheduledSendingFailure.value) {
		return t('spreed', 'Error when scheduling the message')
	}

	return formatDateTime(props.message.timestamp * 1000, 'shortDateWithTime')
})

/**
 * Edit the scheduled message (trigger editing mode)
 */
async function handleEdit() {
	emit('edit')
}

/**
 * Edit the scheduled message (sendAt only)
 *
 * @param timestamp new scheduled timestamp (in ms)
 */
async function handleReschedule(timestamp: number) {
	try {
		await chatExtrasStore.editScheduledMessage(props.message.token, props.message.id, {
			message: props.message.message,
			sendAt: convertToUnix(timestamp),
			silent: props.message.silent,
		})
		EventBus.emit('focus-message', { messageId: props.message.id })
	} catch (e) {
		showError(t('spreed', 'Error when scheduling the message'))
	}
}

/**
 * Delete the scheduled message
 */
async function handleDelete() {
	await chatExtrasStore.deleteScheduledMessage(props.message.token, props.message.id)
}

/**
 * Send a scheduled message instantly
 */
async function handleSubmit() {
	const temporaryMessagePayload: RawTemporaryMessagePayload = {
		message: props.message.message,
		token: props.message.token,
		silent: props.message.silent,
	}

	if (isThreadReply.value) {
		temporaryMessagePayload.threadId = props.message.threadId
		temporaryMessagePayload.isThread = true
	}
	if (props.message.parent?.id && !props.message.parent.deleted) {
		temporaryMessagePayload.parent = props.message.parent
	}
	if (props.message.threadId === -1) {
		// Substitute thread title with message text, if missing
		temporaryMessagePayload.threadTitle = props.message.threadTitle
		temporaryMessagePayload.threadReplies = 0
		temporaryMessagePayload.isThread = true
	}

	const temporaryMessage = createTemporaryMessage(temporaryMessagePayload)

	// Open normal chat/thread and scroll to bottom after sending message
	await router.replace({ query: { threadId: temporaryMessagePayload.threadId }, hash: '' })
	chatExtrasStore.setShowScheduledMessages(false)
	EventBus.emit('scroll-chat-to-bottom', { smooth: true, force: true })

	await vuexStore.dispatch('postNewMessage', { token: props.message.token, temporaryMessage })
	await chatExtrasStore.deleteScheduledMessage(props.message.token, props.message.id)
}

const actionsPlacement = computed(() => props.actionMenuPosition ? 'bottom-start' : 'bottom-end')

// Zero-size anchor at the cursor: the popover positions itself relative to its trigger
const actionsAnchorStyle = computed(() => props.actionMenuPosition
	? {
			position: 'fixed' as const,
			left: `${props.actionMenuPosition.x}px`,
			top: `${props.actionMenuPosition.y}px`,
			transform: 'scale(0)',
			transformOrigin: '0 0',
		}
	: { display: 'contents' })

/**
 * Toggle action menu open state
 */
function onMenuOpen() {
	emit('update:isActionMenuOpen', true)
}

/**
 * Toggle action menu open state
 */
function onMenuClose() {
	emit('update:isActionMenuOpen', false)
}
</script>

<template>
	<div>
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
				:placement="actionsPlacement"
				:boundariesElement="getMessagesListScroller()"
				@close="onMenuClose">
				<template v-if="submenu === null">
					<!-- Message timestamp -->
					<NcActionText>
						<template #icon>
							<IconSendVariantClockOutline :size="20" />
						</template>
						{{ messageDateTime }}
					</NcActionText>

					<NcActionButton
						v-if="!noWritePermissions"
						key="set-schedule-menu"
						isMenu
						@click.stop="submenu = 'schedule'">
						<template #icon>
							<IconAlarm :size="20" />
						</template>
						{{ t('spreed', 'Reschedule') }}
					</NcActionButton>
					<NcActionButton
						v-if="!noWritePermissions"
						key="send-message"
						closeAfterClick
						@click.stop="handleSubmit">
						<template #icon>
							<IconSendOutline :size="20" />
						</template>
						{{ t('spreed', 'Send now') }}
					</NcActionButton>

					<template v-if="isThreadReply">
						<NcActionSeparator />
						<NcActionButton
							closeAfterClick
							@click="threadId = message.threadId!">
							<template #icon>
								<IconForumOutline :size="20" />
							</template>
							{{ t('spreed', 'Go to thread') }}
						</NcActionButton>
					</template>

					<NcActionSeparator />

					<NcActionButton
						v-if="!isScheduledSendingFailure && !noWritePermissions"
						key="edit-message"
						closeAfterClick
						@click.stop="handleEdit">
						<template #icon>
							<IconPencilOutline :size="20" />
						</template>
						{{ t('spreed', 'Edit') }}
					</NcActionButton>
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

				<template v-else-if="submenu === 'schedule'">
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

					<NcActionButton
						v-for="option in getCustomDateOptions()"
						:key="option.key"
						:aria-label="option.ariaLabel"
						closeAfterClick
						@click.stop="handleReschedule(option.timestamp)">
						{{ option.label }}
					</NcActionButton>

					<NcActionInput
						v-model="customScheduleTimestamp"
						type="datetime-local"
						:min="new Date()"
						:label="t('spreed', 'Choose a time')"
						:step="300"
						isNativePicker>
						<template #icon>
							<IconCalendarClockOutline :size="20" />
						</template>
					</NcActionInput>

					<NcActionButton
						key="custom-time-submit"
						:disabled="!customScheduleTimestamp"
						closeAfterClick
						@click.stop="handleReschedule(customScheduleTimestamp.valueOf())">
						<template #icon>
							<IconCheck :size="20" />
						</template>
						{{ t('spreed', 'Send at custom time') }}
					</NcActionButton>
				</template>
			</NcActions>
		</div>
	</div>
</template>
