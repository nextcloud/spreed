<!--
  - SPDX-FileCopyrightText: 2026 Nextcloud GmbH and Nextcloud contributors
  - SPDX-License-Identifier: AGPL-3.0-or-later
-->

<script setup lang="ts">
import type { Component } from 'vue'
import type { Participant } from '../../../types/index.ts'

import { t } from '@nextcloud/l10n'
import { computed } from 'vue'
import NcAppNavigationItem from '@nextcloud/vue/components/NcAppNavigationItem'
import NcCounterBubble from '@nextcloud/vue/components/NcCounterBubble'
import IconHandBackLeft from 'vue-material-design-icons/HandBackLeft.vue'
import IconMessageTextOutline from 'vue-material-design-icons/MessageTextOutline.vue'
import IconVideoOutline from 'vue-material-design-icons/VideoOutline.vue'
import { isCountedParticipant } from '../../../utils/participants.ts'

export type Section = {
	id: 'raised-hands' | 'in-call' | 'others'
	name: string
	participants: Participant[]
	collapsed: boolean
}

const props = defineProps<{
	section: Section
}>()

const emit = defineEmits<{
	toggle: []
}>()

const SECTION_ICONS: Record<Section['id'], Component> = {
	'raised-hands': IconHandBackLeft,
	'in-call': IconVideoOutline,
	others: IconMessageTextOutline,
}

// A section with only groups or teams has rows, but nobody to count
const count = computed(() => props.section.participants.filter(isCountedParticipant).length)
// Screen readers do not read the counter with the section name, because it is outside of the link
const countDescription = computed(() => count.value ? t('spreed', 'Participants ({count})', { count: count.value }) : undefined)
</script>

<template>
	<NcAppNavigationItem
		class="participants-section"
		:name="section.name"
		:ariaDescription="countDescription"
		allowCollapse
		:open="!section.collapsed"
		@update:open="emit('toggle')">
		<!-- NcAppNavigationItem shows the collapse chevron only when it has a child -->
		<li class="participants-section__spacer" />
		<template #icon>
			<component :is="SECTION_ICONS[section.id]" :size="20" />
		</template>
		<template #counter>
			<NcCounterBubble v-if="count" :count />
		</template>
	</NcAppNavigationItem>
</template>

<style lang="scss" scoped>
.participants-section {
	// Gap above each section; inline and bottom padding match the NcListItem row wrapper
	padding-block: calc(2 * var(--default-grid-baseline)) calc(var(--default-grid-baseline) / 2);
	padding-inline: var(--default-grid-baseline);

	&__spacer {
		display: none;
	}
}
</style>
