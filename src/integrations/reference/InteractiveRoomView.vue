<!--
  - SPDX-FileCopyrightText: 2026 Nextcloud GmbH and Nextcloud contributors
  - SPDX-License-Identifier: AGPL-3.0-or-later
-->

<script setup lang="ts">
import { getCurrentUser } from '@nextcloud/auth'
import { onBeforeMount, onBeforeUnmount } from 'vue'
import { useRouter } from 'vue-router'
import { useStore } from 'vuex'
import { useGetMessagesProvider } from '../../composables/useGetMessages.ts'
import { useActorStore } from '../../stores/actor.ts'
import { useTokenStore } from '../../stores/token.ts'

const props = defineProps<{
	token: string
}>()

const store = useStore()
const router = useRouter()
const actorStore = useActorStore()
const tokenStore = useTokenStore()

useGetMessagesProvider()

onBeforeMount(async () => {
	actorStore.setCurrentUser(getCurrentUser())
	tokenStore.updateToken(props.token)
	await router.push({ name: 'conversation', params: { token: props.token } })
	await store.dispatch('joinConversation', { token: props.token })
	// ponytail: single fetch, no signaling events and no polling (compare
	// FilesSidebarTabApp.joinConversation): participant and call state go stale
	// until the widget is remounted
	await store.dispatch('fetchConversation', { token: props.token })
})

onBeforeUnmount(async () => {
	try {
		await store.dispatch('leaveConversation', { token: props.token })
	} catch (error) {
		console.error(error)
	}
	tokenStore.updateToken('')
})
</script>

<template>
	<RouterView class="interactive-room" />
</template>

<style lang="scss" scoped>
// ponytail: fixed height; the real version should register the widget as
// isResizable and let the embedder own the height
.interactive-room {
	height: 500px;
	overflow: hidden;
}
</style>
