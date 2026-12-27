<!--
  - SPDX-FileCopyrightText: 2023 Nextcloud GmbH and Nextcloud contributors
  - SPDX-License-Identifier: AGPL-3.0-or-later
-->

<!-- eslint-disable vue/singleline-html-element-content-newline -->
<template>
	<NcNoteCard type="info" class="absence-reminder">
		<template #icon>
			<AvatarWrapper
				:id="userAbsence.userId"
				:token
				:name="displayName"
				source="users"
				:size="AVATAR.SIZE.SMALL"
				disableMenu
				disableTooltip />
		</template>
		<template v-if="hasDetails" #actions>
			<NcButton
				variant="tertiary"
				:title="toggleLabel"
				:aria-label="toggleLabel"
				@click="toggleCollapsed">
				<template #icon>
					<IconChevronUp class="icon" :class="{ 'icon--reverted': !collapsed }" :size="20" />
				</template>
			</NcButton>
		</template>
		<p class="absence-reminder__caption">{{ userAbsenceCaption }}</p>
		<template v-if="!collapsed">
			<p v-if="userAbsencePeriod">{{ userAbsencePeriod }}</p>
			<div v-if="userAbsence.replacementUserId" class="absence-reminder__replacement">
				<!-- TRANSLATORS An acting person during the period of absence of the main contact -->
				<p>{{ t('spreed', 'Replacement:') }}</p>
				<NcUserBubble
					:key="isDarkTheme ? 'dark' : 'light'"
					class="absence-reminder__replacement__bubble"
					:title="t('spreed', 'Open conversation')"
					:displayName="userAbsence.replacementUserDisplayName"
					:user="userAbsence.replacementUserId"
					@click="openConversationWithReplacementUser" />
			</div>
			<p v-if="userAbsenceMessage" class="absence-reminder__message">{{ userAbsenceMessage }}</p>
		</template>
	</NcNoteCard>
</template>

<script>
import { getCurrentUser } from '@nextcloud/auth'
import { t } from '@nextcloud/l10n'
import { useIsDarkTheme } from '@nextcloud/vue/composables/useIsDarkTheme'
import NcButton from '@nextcloud/vue/components/NcButton'
import NcNoteCard from '@nextcloud/vue/components/NcNoteCard'
import NcUserBubble from '@nextcloud/vue/components/NcUserBubble'
import IconChevronUp from 'vue-material-design-icons/ChevronUp.vue'
import AvatarWrapper from '../AvatarWrapper/AvatarWrapper.vue'
import { useGetToken } from '../../composables/useGetToken.ts'
import { AVATAR } from '../../constants.ts'
import { formatDateTime } from '../../utils/formattedTime.ts'

export default {
	name: 'NewMessageAbsenceInfo',

	components: {
		AvatarWrapper,
		IconChevronUp,
		NcButton,
		NcNoteCard,
		NcUserBubble,
	},

	props: {
		userAbsence: {
			type: Object,
			required: true,
		},

		displayName: {
			type: String,
			required: true,
		},
	},

	setup() {
		const isDarkTheme = useIsDarkTheme()
		return {
			AVATAR,
			isDarkTheme,
			token: useGetToken(),
		}
	},

	data() {
		return {
			collapsed: true,
		}
	},

	computed: {
		hasDetails() {
			return !!(this.userAbsence.replacementUserId || this.userAbsenceMessage)
		},

		toggleLabel() {
			return this.collapsed ? t('spreed', 'Expand') : t('spreed', 'Collapse')
		},

		userAbsenceCaption() {
			if (this.collapsed && this.absenceDates) {
				return t('spreed', '{user} is out of office: {startDate} - {endDate}', { user: this.displayName, ...this.absenceDates }, {
					escape: false,
					sanitize: false,
				})
			}
			return t('spreed', '{user} is out of office and might not respond.', { user: this.displayName }, {
				escape: false,
				sanitize: false,
			})
		},

		userAbsenceMessage() {
			return this.userAbsence.message || this.userAbsence.shortMessage
		},

		absenceDates() {
			if (!this.userAbsence.startDate || !this.userAbsence.endDate) {
				return null
			}
			return {
				startDate: formatDateTime(this.userAbsence.startDate * 1000, 'shortDate'),
				endDate: formatDateTime(this.userAbsence.endDate * 1000, 'shortDate'),
			}
		},

		userAbsencePeriod() {
			return this.absenceDates
				? t('spreed', 'Absence period: {startDate} - {endDate}', this.absenceDates)
				: ''
		},
	},

	watch: {
		'userAbsence.userId': function() {
			this.collapsed = true
		},
	},

	methods: {
		t,
		toggleCollapsed() {
			this.collapsed = !this.collapsed
		},

		async openConversationWithReplacementUser() {
			if (this.userAbsence.replacementUserId === getCurrentUser().uid) {
				// Don't open a chat with one-self
				return
			}

			if (this.userAbsence.replacementUserId === this.userAbsence.userId) {
				// Don't recursively go to the current chat
				return
			}

			this.$router.push({
				name: 'root',
				query: {
					callUser: this.userAbsence.replacementUserId,
				},
			}).catch((err) => console.debug(`Error while pushing the new conversation's route: ${err}`))
		},
	},
}
</script>

<style lang="scss" scoped>
@use '../../assets/variables.scss' as *;

.absence-reminder {
	// Override NcNoteCard styles
	margin: 0 calc(var(--default-grid-baseline) * 4) calc(var(--default-grid-baseline) * 2) !important;
	align-items: flex-start;

	&__caption {
		font-weight: bold;
		margin-block: var(--default-grid-baseline);
	}

	&__replacement {
		display: flex;

		&__bubble {
			padding: 3px;
		}
	}

	&__message {
		// Use the room below the toggle button
		margin-inline-end: calc(-1 * var(--default-clickable-area) - var(--default-grid-baseline) * 2);
		white-space: pre-line;
		overflow-wrap: break-word;
		max-height: 30vh;
		overflow: auto;
	}

	.icon {
		transition: $transition;

		&--reverted {
			transform: rotate(180deg);
		}
	}
}
</style>
