<!--
  - SPDX-FileCopyrightText: 2026 Nextcloud GmbH and Nextcloud contributors
  - SPDX-License-Identifier: AGPL-3.0-or-later
-->

<script setup lang="ts">
import type { LiveTranscriptionCallParticipantModel } from '../../../composables/useLiveTranscriptionSpeakers.ts'
import type { LiveTranscriptionHistoryEntry, LiveTranscriptionPartial } from '../../../types/index.ts'

import { n, t } from '@nextcloud/l10n'
import { computed, nextTick, ref, useTemplateRef, watch } from 'vue'
import { useStore } from 'vuex'
import NcButton from '@nextcloud/vue/components/NcButton'
import IconArrowDown from 'vue-material-design-icons/ArrowDown.vue'
import IconChevronDown from 'vue-material-design-icons/ChevronDown.vue'
import IconChevronUp from 'vue-material-design-icons/ChevronUp.vue'
import AvatarWrapper from '../../AvatarWrapper/AvatarWrapper.vue'
import { useLiveTranscriptionSpeakers } from '../../../composables/useLiveTranscriptionSpeakers.ts'
import { ATTENDEE, AVATAR } from '../../../constants.ts'
import { useLiveTranscriptionStore } from '../../../stores/liveTranscription.ts'
import { useLiveTranscriptionHistoryStore } from '../../../stores/liveTranscriptionHistory.ts'
import { formattedTime } from '../../../utils/formattedTime.ts'
import { getDisplayNameWithFallback } from '../../../utils/getDisplayName.ts'
import { groupLiveTranscriptionHistory } from '../../../utils/liveTranscriptionHistory.ts'

/** Whether the history is shown instead of the live transcription */
const isExpanded = defineModel<boolean>('expanded', { default: false })

const props = defineProps<{
	/** The conversation token */
	token: string
	/** The other participants currently in the call */
	callParticipantModels: LiveTranscriptionCallParticipantModel[]
	/** Signaling session of the current user in the call */
	ownSignalingSessionId: string | null
}>()

const vuexStore = useStore()
const liveTranscriptionStore = useLiveTranscriptionStore()
const liveTranscriptionHistoryStore = useLiveTranscriptionHistoryStore()
const { getSpeaker, getSpeakerKey } = useLiveTranscriptionSpeakers(() => props.token, () => props.callParticipantModels, () => props.ownSignalingSessionId)

/** Actor types that are named "Guest" without a name, like everywhere else */
const GUEST_ACTOR_TYPES: string[] = [ATTENDEE.ACTOR_TYPE.GUESTS, ATTENDEE.ACTOR_TYPE.EMAILS]

const toggleLabel = computed(() => isExpanded.value
	? t('spreed', 'Hide transcription history')
	: t('spreed', 'Show transcription history'))

/** Start of the call in milliseconds, 0 if not known */
const callStartTime = computed(() => (vuexStore.getters.conversation(props.token)?.callStartTime ?? 0) * 1000)

const grouping = computed(() => ({
	getSpeakerKey,
	languages: liveTranscriptionStore.languages ?? {},
}))

// Texts that may still change are updated several times a second, so the
// final texts are grouped separately to not be grouped again each time
const finalRows = computed(() => describeRows(liveTranscriptionHistoryStore.entries, {}))
const partialRows = computed(() => describeRows([], liveTranscriptionHistoryStore.partials))
const rows = computed(() => [...finalRows.value, ...partialRows.value])

/**
 * Group texts to rows and describe the rows as they are shown
 *
 * @param entries final texts and joins
 * @param partials texts that may still change
 */
function describeRows(entries: LiveTranscriptionHistoryEntry[], partials: Record<string, LiveTranscriptionPartial>) {
	return groupLiveTranscriptionHistory(entries, partials, grouping.value).map((row) => {
		const speaker = getSpeaker(row.speaker)
		const actorType = speaker.actorType ?? ''
		const actorId = speaker.actorId ?? ''
		const name = [
			speaker.displayName || (GUEST_ACTOR_TYPES.includes(actorType) ? getDisplayNameWithFallback('', actorType) : t('spreed', 'Unknown user')),
			actorType === ATTENDEE.ACTOR_TYPE.FEDERATED_USERS ? '(' + actorId.split('@').pop() + ')' : '',
		].filter((value) => value).join(' ')
		// Time since the call started, like the call time in the top bar
		const time = row.t !== null && callStartTime.value && row.t > callStartTime.value
			? formattedTime(row.t - callStartTime.value, true)
			: ''

		if (row.type === 'join') {
			return {
				type: row.type,
				id: row.id,
				time,
				text: speaker.isOwn
					? t('spreed', 'You joined here')
					: t('spreed', '{name} joined', { name }, { escape: false }),
			}
		}

		return {
			type: row.type,
			id: row.id,
			time,
			name,
			actorType,
			actorId,
			displayName: speaker.displayName,
			isOwn: speaker.isOwn,
			isFinal: row.isFinal,
			direction: row.isRightToLeft ? 'rtl' : 'ltr',
			chunks: row.chunks,
		}
	})
}

const emptyText = computed(() => liveTranscriptionHistoryStore.isReading
	? t('spreed', 'Loading transcription …')
	: t('spreed', 'No transcription yet'))

/** Distance to the end of the list in pixels up to which it counts as scrolled to the end */
const SCROLL_TOLERANCE = 8

const list = useTemplateRef<HTMLElement>('list')
/** Whether the list stays at its end when texts are added */
const isFollowing = ref(true)
/** Number of entries added since the list stopped following */
const newEntriesCount = ref(0)

const jumpLabel = computed(() => newEntriesCount.value
	? n('spreed', 'Follow latest (%n new)', 'Follow latest (%n new)', newEntriesCount.value)
	: t('spreed', 'Follow latest'))

watch(list, () => {
	// The history is always opened at its end
	scrollToEnd()
})

// The rows are not needed, and so not grouped, while the history is not shown
watch(() => isExpanded.value && rows.value, async () => {
	if (!isFollowing.value) {
		return
	}

	await nextTick()
	scrollToEnd()
})

watch(() => liveTranscriptionHistoryStore.entries.length, (count, previousCount) => {
	if (!isFollowing.value && count > previousCount) {
		newEntriesCount.value += count - previousCount
	}
})

/**
 * Show the end of the list and keep it there
 */
function scrollToEnd() {
	isFollowing.value = true
	newEntriesCount.value = 0

	if (list.value) {
		list.value.scrollTop = list.value.scrollHeight
	}
}

/**
 * Go back to the end of the list. The button that asked for it disappears,
 * so the list takes the focus to not leave keyboard users nowhere.
 */
function jumpToEnd() {
	scrollToEnd()
	list.value?.focus()
}

/**
 * Stop following when the list was scrolled away from its end, and follow
 * again when it was scrolled back
 */
function handleScroll() {
	const { scrollHeight, scrollTop, clientHeight } = list.value!
	isFollowing.value = scrollHeight - scrollTop - clientHeight <= SCROLL_TOLERANCE

	if (isFollowing.value) {
		newEntriesCount.value = 0
	}
}

/**
 * Switch between the history and the live transcription
 */
function toggle() {
	isExpanded.value = !isExpanded.value
}
</script>

<template>
	<!-- The background is always dark, whatever the theme of the user is -->
	<div class="live-transcription-history" data-theme-dark>
		<NcButton
			class="live-transcription-history__toggle"
			variant="tertiary"
			:aria-label="toggleLabel"
			:title="toggleLabel"
			:aria-expanded="isExpanded"
			@click="toggle">
			<template #icon>
				<IconChevronDown v-if="isExpanded" :size="20" />
				<IconChevronUp v-else :size="20" />
			</template>
		</NcButton>

		<section
			v-if="isExpanded"
			class="live-transcription-history__panel"
			:aria-label="t('spreed', 'Transcription of this call')">
			<header class="live-transcription-history__header">
				<h3 class="live-transcription-history__title">
					{{ t('spreed', 'Transcription of this call') }}
				</h3>
			</header>

			<div
				ref="list"
				class="live-transcription-history__list"
				tabindex="0"
				@scroll.passive="handleScroll">
				<p v-if="!rows.length" class="live-transcription-history__empty">
					{{ emptyText }}
				</p>

				<ul v-if="rows.length" class="live-transcription-history__rows">
					<template v-for="row in rows" :key="row.id">
						<li v-if="row.type === 'join'" class="live-transcription-history__join">
							<span>{{ row.text }}</span>
							<span v-if="row.time">· {{ row.time }}</span>
						</li>

						<li
							v-else
							class="live-transcription-history__block"
							:class="{ 'live-transcription-history__block--pending': !row.isFinal }"
							:dir="row.direction">
							<AvatarWrapper
								:id="row.actorId"
								class="live-transcription-history__avatar"
								:token
								:name="row.displayName"
								:source="row.actorType"
								:size="AVATAR.SIZE.SMALL"
								disableMenu />
							<div class="live-transcription-history__text">
								<p class="live-transcription-history__author">
									<span>{{ row.name }}</span>
									<span v-if="row.isOwn" class="live-transcription-history__own">{{ t('spreed', 'you') }}</span>
									<span v-if="row.time" class="live-transcription-history__time">{{ row.time }}</span>
								</p>
								<p class="live-transcription-history__chunks">
									<span
										v-for="(chunk, index) in row.chunks"
										:key="index"
										:lang="chunk.lang">
										{{ chunk.text }}
									</span>
								</p>
							</div>
						</li>
					</template>
				</ul>
			</div>

			<NcButton
				v-if="!isFollowing"
				class="live-transcription-history__jump"
				variant="primary"
				size="small"
				@click="jumpToEnd">
				<template #icon>
					<IconArrowDown :size="16" />
				</template>
				{{ jumpLabel }}
			</NcButton>
		</section>
	</div>
</template>

<style lang="scss" scoped>
@use '../../../assets/variables.scss' as *;

// The element itself is not positioned: the button is placed relative to the
// container that also holds the live transcription, and follows its height
.live-transcription-history {
	color: white;

	// Above the videos of the call view, like the own video in the corner
	&__toggle,
	&__panel {
		z-index: 2;
	}

	&__toggle {
		position: absolute !important;
		top: 0;
		inset-inline-start: calc(100% + 2 * var(--default-grid-baseline));

		// Same colors as the live transcription
		border-color: transparent !important;
		background-color: rgba(34, 34, 34, 0.8) !important;
		color: white !important;

		&:hover,
		&:focus-visible {
			background-color: rgb(34, 34, 34) !important;
		}
	}

	&__panel {
		position: relative;
		display: flex;
		flex-direction: column;
		height: min(500px, 70vh);
		overflow: hidden;

		border-radius: var(--border-radius-element, calc(var(--default-clickable-area) / 2));
		background-color: rgba(34, 34, 34, 0.8);
		backdrop-filter: var(--filter-background-blur);
	}

	&__header {
		padding: calc(2 * var(--default-grid-baseline)) calc(4 * var(--default-grid-baseline));
		border-bottom: 1px solid rgba(255, 255, 255, 0.2);
	}

	&__title {
		margin: 0;
		color: inherit;
		font-size: var(--default-font-size);
		font-weight: bold;
	}

	&__time,
	&__join {
		color: var(--color-text-maxcontrast);
		font-size: var(--font-size-small);
	}

	&__list {
		flex: 1;
		overflow-y: auto;
		padding: calc(2 * var(--default-grid-baseline));
	}

	&__rows {
		margin: 0;
		padding: 0;
		list-style: none;
	}

	&__empty {
		padding: calc(4 * var(--default-grid-baseline));
		color: var(--color-text-maxcontrast);
		text-align: center;
	}

	&__join {
		display: flex;
		align-items: center;
		gap: var(--default-grid-baseline);
		margin-block: var(--default-grid-baseline);

		&::before,
		&::after {
			content: '';
			flex: 1;
			margin-inline: var(--default-grid-baseline);
			border-top: 1px solid rgba(255, 255, 255, 0.2);
		}
	}

	&__block {
		display: flex;
		align-items: flex-start;
		gap: calc(2 * var(--default-grid-baseline));
		padding-block: var(--default-grid-baseline);
	}

	&__avatar {
		flex-shrink: 0;
	}

	&__text {
		min-width: 0;
	}

	&__author {
		display: flex;
		flex-wrap: wrap;
		align-items: baseline;
		column-gap: calc(2 * var(--default-grid-baseline));
		color: var(--color-text-maxcontrast);
	}

	&__own {
		padding-inline: calc(1.5 * var(--default-grid-baseline));
		border: 1px solid currentColor;
		border-radius: var(--border-radius-pill);
		font-size: var(--font-size-small);
	}

	&__jump {
		position: absolute !important;
		bottom: calc(2 * var(--default-grid-baseline));
		inset-inline-start: 50%;
		translate: -50%;

		&:dir(rtl) {
			translate: 50%;
		}
	}

	&__block--pending &__chunks {
		font-style: italic;
		opacity: 0.7;
	}
}

// Next to the live transcription there is no room for the button anymore, so
// it moves above it
@media (max-width: $breakpoint-mobile-small) {
	.live-transcription-history__toggle {
		top: auto;
		bottom: calc(100% + 2 * var(--default-grid-baseline));
		inset-inline: auto 0;
	}
}
</style>
