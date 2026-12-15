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

export type SectionId = 'raised-hands' | 'in-call' | 'others'

export type Section = {
	id: SectionId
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

const SECTION_ICONS: Record<SectionId, Component> = {
	'raised-hands': IconHandBackLeft,
	'in-call': IconVideoOutline,
	others: IconMessageTextOutline,
}

// Screen readers do not read the counter with the section name, because it is outside of the link
const countDescription = computed(() => t('spreed', 'Participants ({count})', { count: props.section.participants.length }))
</script>

<template>
	<!-- NcAppNavigationItem updates its slots only when its own props change (nextcloud-libraries/nextcloud-vue#9320).
		The icon changes together with the name and the counter together with ariaDescription, so the slots stay up to date -->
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
			<NcCounterBubble :count="section.participants.length" />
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
