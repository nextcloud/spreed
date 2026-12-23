<!--
  - SPDX-FileCopyrightText: 2023 Nextcloud GmbH and Nextcloud contributors
  - SPDX-License-Identifier: AGPL-3.0-or-later
-->

<script setup lang="ts">
import type { Participant } from '../../../types/index.ts'
import type { Section } from './ParticipantsSectionHeader.vue'

import { t } from '@nextcloud/l10n'
import { useScroll, useVirtualList } from '@vueuse/core'
import { computed, nextTick, reactive, useTemplateRef, watch } from 'vue'
import LoadingPlaceholder from '../../UIShared/LoadingPlaceholder.vue'
import ParticipantItem from './ParticipantItem.vue'
import ParticipantsSectionHeader from './ParticipantsSectionHeader.vue'
import { AVATAR, PARTICIPANT } from '../../../constants.ts'
import { useParticipantActivityStore } from '../../../stores/participantActivity.ts'

type VirtualListItem = Section | Participant

type SectionHeader = {
	section: Section
	// Position of the section title in listItems
	index: number
	// Distance from the top of the list to the section title, in px
	top: number
}

const props = defineProps<{
	participants: Participant[]
	loading?: boolean
	showSections?: boolean
}>()

/* Consider:
 * avatar size (and two lines of text)
 * list-item padding
 * list-item__wrapper padding
 */
const ITEM_HEIGHT = AVATAR.SIZE.DEFAULT + 2 * 4 + 2 * 2
/* Must match the CSS of ParticipantsSectionHeader:
 * clickable area of the section title
 * participants-section padding above and below
 */
const SECTION_HEADER_HEIGHT = 34 + 2 * 4 + 2
// Scroll margin of a focused row: height of the sticky title plus the row padding
const SCROLL_MARGIN = `${SECTION_HEADER_HEIGHT + 2 * 4}px`

const participantActivityStore = useParticipantActivityStore()
const collapsedSections = reactive(new Set<Section['id']>())
const rows = useTemplateRef('rows')
const sticky = useTemplateRef('sticky')

/**
 * Split participants into sections when showSections is true and somebody is in the call.
 * Every participant is in exactly one section; the incoming sort order is kept.
 */
const sections = computed<Section[]>(() => {
	if (!props.showSections) {
		return []
	}

	const raisedHands: Participant[] = []
	const inCall: Participant[] = []
	const others: Participant[] = []

	for (const participant of props.participants) {
		if (participant.inCall === PARTICIPANT.CALL_FLAG.DISCONNECTED) {
			others.push(participant)
		} else if (participantActivityStore.getParticipantRaisedHand(participant.sessionIds).state) {
			raisedHands.push(participant)
		} else {
			inCall.push(participant)
		}
	}

	// The call state of participants can arrive later than showSections. Do not show "Others" alone
	if (!raisedHands.length && !inCall.length) {
		return []
	}

	return [
		createSection('raised-hands', t('spreed', 'Raised hands'), raisedHands),
		createSection('in-call', t('spreed', 'In this call'), inCall),
		createSection('others', t('spreed', 'Others'), others),
	].filter((section) => section.participants.length > 0)
})

const listItems = computed<VirtualListItem[]>(() => sections.value.length
	? sections.value.flatMap((section) => [section, ...(section.collapsed ? [] : section.participants)])
	: props.participants)

/**
 * Row index and top offset of every section title
 */
const sectionHeaders = computed(() => {
	const headers: SectionHeader[] = []
	let index = 0
	let top = 0
	for (const section of sections.value) {
		headers.push({ section, index, top })
		const visibleParticipants = section.collapsed ? 0 : section.participants.length
		index += 1 + visibleParticipants
		top += SECTION_HEADER_HEIGHT + visibleParticipants * ITEM_HEIGHT
	}
	return headers
})

const { list, containerProps, wrapperProps, scrollTo } = useVirtualList(listItems, {
	itemHeight: (index) => 'participants' in listItems.value[index] ? SECTION_HEADER_HEIGHT : ITEM_HEIGHT,
	overscan: 10,
})
const { y: scrollTop, measure } = useScroll(containerProps.ref)

/**
 * The section whose title is scrolled above the top edge.
 * The virtual list can remove that row, so a copy of the title is shown over the list.
 */
const stickyHeader = computed(() => {
	const current = sectionHeaders.value.findLastIndex(({ top }) => top < scrollTop.value)
	if (current === -1) {
		return null
	}

	// The next title pushes the sticky title up when it is closer than one title height
	const next = sectionHeaders.value[current + 1]
	const shift = next ? Math.min(0, next.top - scrollTop.value - SECTION_HEADER_HEIGHT) : 0
	return { ...sectionHeaders.value[current], shift }
})

/**
 * The own title row of this section can still be rendered above the top edge.
 * It gets `inert`, so keyboard and screen readers reach the title once, on the sticky copy.
 */
const stickySectionId = computed(() => stickyHeader.value?.section.id ?? null)

// A focused title becomes inert or is removed when the sticky title changes.
// Move focus to the title at the top edge, otherwise arrow keys stop scrolling the list
watch(stickySectionId, async () => {
	const control = document.activeElement
	if (!control?.closest('.participants-section')) {
		return
	}

	await nextTick()
	// The title is still in view, or focus has already moved to another element
	if (document.activeElement !== document.body && !control.closest('[inert]')) {
		return
	}
	const title = sticky.value ?? rows.value?.firstElementChild
	title?.querySelector<HTMLElement>(control.localName)?.focus({ preventScroll: true })
})

const count = computed(() => props.loading ? Math.max(6 - props.participants.length, 0) : 0)

/**
 * @param id - section id
 * @param name - translated section name
 * @param participants - participants of the section
 */
function createSection(id: Section['id'], name: string, participants: Participant[]): Section {
	return { id, name, participants, collapsed: collapsedSections.has(id) }
}

/**
 * @param id - section to collapse or expand
 */
function toggleSection(id: Section['id']) {
	if (!collapsedSections.delete(id)) {
		collapsedSections.add(id)
	}
}

/**
 * Move focus to the first control of a rendered row
 *
 * @param index - position of the row in listItems
 */
async function focusRow(index: number) {
	await nextTick()
	const position = list.value.findIndex((row) => row.index === index)
	rows.value?.children[position]?.querySelector<HTMLElement>('a, button')?.focus()
}

/**
 * Toggle the section of the sticky title, then scroll to its own title and focus it.
 * The sticky title disappears after the scroll, and focus would be lost with it.
 */
async function toggleStickySection() {
	if (!stickyHeader.value) {
		return
	}
	// Read before toggling: after that the sticky title can belong to another section
	const { section, index } = stickyHeader.value
	toggleSection(section.id)
	scrollTo(index)
	// scrollTop updates only on the next scroll event. Update it now:
	// while the sticky title is shown, the own title is inert and cannot get focus
	measure()
	await focusRow(index)
}

/**
 * Move focus from the last control of the sticky title to the first participant of its section.
 * The browser would move it to the first rendered row, which can be above the top edge.
 *
 * @param event - Tab key press inside the sticky title
 */
async function focusStickySectionStart(event: KeyboardEvent) {
	const controls = sticky.value?.querySelectorAll('a, button') ?? []
	// Option+Tab is how Safari reaches links, so only Shift+Tab is left to the browser
	if (!stickyHeader.value || event.shiftKey || event.target !== controls[controls.length - 1]) {
		return
	}

	event.preventDefault()
	const { index } = stickyHeader.value
	// The first participant can be out of the rendered rows. Scroll to the section to render it
	scrollTo(index)
	await focusRow(index + 1)
}
</script>

<template>
	<div
		:ref="containerProps.ref"
		:style="containerProps.style"
		@scroll="containerProps.onScroll">
		<LoadingPlaceholder v-if="loading" type="participants" :count />
		<template v-else>
			<ul
				v-if="stickyHeader"
				ref="sticky"
				class="participants-sticky"
				@keydown.tab="focusStickySectionStart">
				<ParticipantsSectionHeader
					:key="stickyHeader.section.id"
					class="participants-sticky__header"
					:style="{ transform: `translateY(${stickyHeader.shift}px)` }"
					:section="stickyHeader.section"
					@toggle="toggleStickySection" />
			</ul>
			<ul ref="rows" class="participants-rows" :style="wrapperProps.style">
				<template v-for="{ data: item } in list" :key="'participants' in item ? item.id : item.attendeeId">
					<ParticipantsSectionHeader
						v-if="'participants' in item"
						:inert="item.id === stickySectionId"
						:section="item"
						@toggle="toggleSection(item.id)" />
					<ParticipantItem v-else :participant="item" />
				</template>
			</ul>
		</template>
	</div>
</template>

<style lang="scss" scoped>
.participants-sticky {
	position: sticky;
	inset-block-start: 0;
	z-index: 1;
	// Takes no space, so the rows of the virtual list keep their positions
	block-size: 0;

	&__header {
		background-color: var(--color-main-background);
	}
}

.participants-rows {
	// NcAppNavigationItem sets z-index: 100 on its link. This keeps the link below the sticky title
	isolation: isolate;

	// A focused element scrolls into view below the sticky title, not under it
	:deep(*) {
		scroll-margin-block-start: v-bind(SCROLL_MARGIN);
	}
}
</style>
