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
		<p class="absence-reminder__caption">{{ collapsed ? userAbsenceSummary : userAbsenceCaption }}</p>
		<NcButton
			class="absence-reminder__button"
			variant="tertiary"
			:title="!collapsed ? t('spreed', 'Collapse') : t('spreed', 'Expand')"
			:aria-label="!collapsed ? t('spreed', 'Collapse') : t('spreed', 'Expand')"
			:aria-expanded="!collapsed"
			@click="toggleCollapsed">
			<template #icon>
				<IconChevronUp class="icon" :class="{ 'icon--reverted': !collapsed }" :size="20" />
			</template>
		</NcButton>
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
			<p class="absence-reminder__message">{{ userAbsenceMessage }}</p>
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
		userAbsenceCaption() {
			return t('spreed', '{user} is out of office and might not respond.', { user: this.displayName }, undefined, {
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

		userAbsenceSummary() {
			if (!this.absenceDates) {
				return this.userAbsenceCaption
			}
			return t('spreed', '{user} is out of office: {startDate} - {endDate}', { user: this.displayName, ...this.absenceDates }, undefined, {
				escape: false,
				sanitize: false,
			})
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
	position: relative;

	// Override NcNoteCard styles
	margin: 0 calc(var(--default-grid-baseline) * 4) calc(var(--default-grid-baseline) * 2) !important;
	padding: calc(var(--default-grid-baseline) * 2) !important;

	&__caption {
		font-weight: bold;
		margin-block: var(--default-grid-baseline);
		margin-inline: 0 var(--default-clickable-area);
	}

	&__replacement {
		display: flex;

		&__bubble {
			padding: 3px;
		}
	}

	&__message {
		white-space: pre-line;
		overflow-wrap: break-word;
		max-height: 30vh;
		overflow: auto;
	}

	&__button {
		position: absolute !important;
		top: 4px;
		// Next to the caption, which keeps this space free
		inset-inline-end: calc(var(--default-grid-baseline) * 2);

		& .icon {
			transition: $transition;

			&--reverted {
				transform: rotate(180deg);
			}
		}
	}
}
</style>
