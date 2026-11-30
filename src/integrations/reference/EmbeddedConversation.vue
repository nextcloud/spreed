<!--
  - SPDX-FileCopyrightText: 2026 Nextcloud GmbH and Nextcloud contributors
  - SPDX-License-Identifier: AGPL-3.0-or-later
-->

<script setup lang="ts">
import { onBeforeMount } from 'vue'
import ConversationSettingsDialog from '../../components/ConversationSettings/ConversationSettingsDialog.vue'
import MediaSettings from '../../components/MediaSettings/MediaSettings.vue'
import PollManager from '../../components/PollViewer/PollManager.vue'
import RightSidebar from '../../components/RightSidebar/RightSidebar.vue'
import MainView from '../../views/MainView.vue'
import { useIsInCall } from '../../composables/useIsInCall.js'
import { useSidebarStore } from '../../stores/sidebar.ts'

defineProps<{
	token: string
}>()

const isInCall = useIsInCall()
const sidebarStore = useSidebarStore()

onBeforeMount(() => {
	// An embedded conversation has little room to spare, so it starts with the
	// conversation alone. Opening the sidebar here is not a lasting choice.
	sidebarStore.hideSidebar({ cache: false })
})
</script>

<template>
	<div class="embedded-conversation">
		<MainView :token />
		<RightSidebar :isInCall />
		<MediaSettings />
		<ConversationSettingsDialog />
		<PollManager />
	</div>
</template>

<style lang="scss" scoped>
.embedded-conversation {
	display: flex;
	height: 100%;
	min-height: 0;
	background-color: var(--color-main-background);

	:deep(.main-view) {
		flex: 1 1 auto;
		min-width: 0;
	}
}
</style>
