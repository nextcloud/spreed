<!--
  - SPDX-FileCopyrightText: 2026 Nextcloud GmbH and Nextcloud contributors
  - SPDX-License-Identifier: AGPL-3.0-or-later
-->

<script setup lang="ts">
import { ref, watch } from 'vue'
import NcChip from '@nextcloud/vue/components/NcChip'
import IconHandBackLeft from 'vue-material-design-icons/HandBackLeft.vue'

const props = defineProps<{
	count: number
}>()

const isWaving = ref(false)

watch(() => props.count, (newCount, oldCount) => {
	if (newCount > oldCount) {
		isWaving.value = true
	}
})
</script>

<template>
	<NcChip class="raised-hands-counter" variant="warning" noClose>
		<template #icon>
			<IconHandBackLeft
				class="raised-hands-counter__icon"
				:class="{ 'raised-hands-counter__icon--waving': isWaving }"
				:size="16"
				@animationend="isWaving = false" />
		</template>
		{{ count }}
	</NcChip>
</template>

<style lang="scss" scoped>
.raised-hands-counter {
	font-size: var(--font-size-small);

	&__icon {
		transform-origin: bottom;

		&--waving {
			// --animation-slow is 0 when the user prefers reduced motion
			animation: wave calc(2.5 * var(--animation-slow)) cubic-bezier(0.77, 0, 0.175, 1);
		}
	}
}

@keyframes wave {
	20% {
		transform: rotate(-5deg);
	}
	45% {
		transform: rotate(4deg);
	}
	70% {
		transform: rotate(-2.5deg);
	}
}
</style>
