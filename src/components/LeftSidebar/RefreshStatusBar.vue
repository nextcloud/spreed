<!--
  - SPDX-FileCopyrightText: 2026 Nextcloud GmbH and Nextcloud contributors
  - SPDX-License-Identifier: AGPL-3.0-or-later
-->

<script setup lang="ts">
import { t } from '@nextcloud/l10n'
import { computed } from 'vue'

const props = defineProps<{
	failedAttempts: number
	/** HTTP status of the last failed refresh, 0 when the server did not respond */
	status: number
	isOffline: boolean
}>()

const variant = computed(() => {
	if (props.isOffline) {
		return 'offline'
	}
	if (props.failedAttempts < 2) {
		return 'retrying'
	}
	return props.status === 503 ? 'warning' : 'error'
})

const message = computed(() => {
	if (props.isOffline) {
		return t('spreed', 'You are offline.')
	}
	if (props.failedAttempts < 2) {
		return ''
	}
	if (props.status === 503) {
		return t('spreed', 'The server is in maintenance mode.')
	}
	return props.status
		? t('spreed', 'Could not refresh conversations.')
		: t('spreed', 'The server is not reachable.')
})

const reconnectingLabel = t('spreed', 'Reconnecting …')
</script>

<template>
	<div
		v-if="isOffline || failedAttempts > 0"
		class="refresh-status"
		:class="`refresh-status--${variant}`"
		role="status">
		<template v-if="message">
			{{ message }}
		</template>
		<span v-else class="hidden-visually">{{ reconnectingLabel }}</span>
	</div>
</template>

<style lang="scss" scoped>
.refresh-status {
	position: relative;
	flex-shrink: 0;
	height: var(--default-grid-baseline);
	overflow: hidden;
	background-color: var(--color-background-dark);

	&--retrying::after {
		content: '';
		position: absolute;
		inset-block: 0;
		width: 30%;
		background-color: var(--color-primary-element);
		animation: refresh-status-progress 1.5s ease-in-out infinite;
	}

	&--offline,
	&--error,
	&--warning {
		height: auto;
		padding: var(--default-grid-baseline) calc(2 * var(--default-grid-baseline));
		text-align: center;
		font-weight: bold;
	}

	&--offline {
		background-color: var(--color-background-darker);
		color: var(--color-main-text);
	}

	&--error {
		background-color: var(--color-error);
		color: var(--color-error-text);
	}

	&--warning {
		background-color: var(--color-warning);
		color: var(--color-warning-text);
	}
}

@keyframes refresh-status-progress {
	from {
		inset-inline-start: -30%;
	}

	to {
		inset-inline-start: 100%;
	}
}

@media (prefers-reduced-motion: reduce) {
	.refresh-status--retrying::after {
		animation: none;
		inset-inline-start: 0;
		width: 100%;
	}
}
</style>
