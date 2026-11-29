<!--
  - SPDX-FileCopyrightText: 2026 Nextcloud GmbH and Nextcloud contributors
  - SPDX-License-Identifier: AGPL-3.0-or-later
-->

<script setup lang="ts">
import { t } from '@nextcloud/l10n'
import { onMounted, useTemplateRef } from 'vue'
import NcButton from '@nextcloud/vue/components/NcButton'

const props = defineProps<{
	/** Frozen copy of the conversation as it was last shown */
	node: HTMLElement
	/** Scroll position of the message list when it was frozen */
	scrollTop: number
}>()

const emit = defineEmits<{
	resume: []
}>()

const container = useTemplateRef<HTMLElement>('container')

onMounted(() => {
	container.value!.appendChild(props.node)
	// Scroll positions are not part of the markup, so the message list has to
	// be put back where it was once the copy is in the document.
	const scroller = props.node.querySelector('.scroller')
	if (scroller) {
		scroller.scrollTop = props.scrollTop
	}
})
</script>

<template>
	<div class="sleeping-room">
		<div ref="container" class="sleeping-room__snapshot" inert />
		<div class="sleeping-room__overlay">
			<NcButton variant="secondary" @click="emit('resume')">
				{{ t('spreed', 'Resume chat') }}
			</NcButton>
		</div>
	</div>
</template>

<style lang="scss" scoped>
.sleeping-room {
	position: relative;
	height: 100%;
	overflow: hidden;

	&__snapshot {
		height: 100%;
		filter: grayscale(1);
		opacity: 0.5;
	}

	&__overlay {
		position: absolute;
		inset: 0;
		display: flex;
		align-items: center;
		justify-content: center;
		background-color: var(--color-main-background-blur, var(--color-main-background));
		opacity: 0.6;
	}

	&__overlay:hover {
		opacity: 0.8;
	}
}
</style>
