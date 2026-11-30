<!--
  - SPDX-FileCopyrightText: 2026 Nextcloud GmbH and Nextcloud contributors
  - SPDX-License-Identifier: AGPL-3.0-or-later
-->

<script setup lang="ts">
import { getCurrentUser } from '@nextcloud/auth'
import { loadState } from '@nextcloud/initial-state'
import { onBeforeMount, onBeforeUnmount } from 'vue'
import { useRouter } from 'vue-router'
import { useStore } from 'vuex'
import { useGetMessagesProvider } from '../../composables/useGetMessages.ts'
import { SIGNALING } from '../../constants.ts'
import { EventBus } from '../../services/EventBus.ts'
import { leaveConversationSync } from '../../services/participantsService.js'
import SessionStorage from '../../services/SessionStorage.js'
import { useActorStore } from '../../stores/actor.ts'
import { useTokenStore } from '../../stores/token.ts'
import { signalingKill, signalingWebRtcKill } from '../../utils/webrtc/index.js'

const props = defineProps<{
	token: string
}>()

const emit = defineEmits<{
	/** Carries the leaving of the conversation, so the next one can wait for it */
	teardown: [Promise<void>]
}>()

const FETCH_CONVERSATION_INTERVAL = 30000

const store = useStore()
const router = useRouter()
const actorStore = useActorStore()
const tokenStore = useTokenStore()

useGetMessagesProvider()

let fetchConversationInterval: number | null = null

/**
 * Keep conversation and participant data in step with the server.
 */
async function fetchCurrentConversation() {
	await store.dispatch('fetchConversation', { token: props.token })
}

/**
 * End the session without waiting for the server. Unload handlers cannot await,
 * so leaving has to happen synchronously there.
 */
function syncLeaveConversation() {
	if (tokenStore.token !== props.token) {
		// Another conversation has taken the page over in the meantime
		return
	}

	tokenStore.updateToken('')
	SessionStorage.removeItem('joined_conversation')
	signalingKill()
	signalingWebRtcKill()
	leaveConversationSync(props.token)
}

onBeforeMount(async () => {
	actorStore.setCurrentUser(getCurrentUser())
	tokenStore.updateToken(props.token)

	// Drop what the page still holds for this conversation, so the embedded
	// view starts from server data rather than from an earlier visit
	await store.dispatch('deleteConversation', props.token)
	await store.dispatch('purgeParticipantsStore', props.token)

	await router.push({ name: 'conversation', params: { token: props.token } })
	await store.dispatch('joinConversation', { token: props.token })

	// The current participant comes with the conversation and the message list
	// waits for it, but it can only be fetched once the user has joined.
	await fetchCurrentConversation()

	if (loadState('spreed', 'signaling_mode') !== SIGNALING.MODE.INTERNAL) {
		EventBus.on('should-refresh-conversations', fetchCurrentConversation)
		EventBus.on('signaling-participant-list-changed', fetchCurrentConversation)
	} else {
		// The internal signaling server emits no such events, so participant
		// and call state have to be polled instead.
		fetchConversationInterval = window.setInterval(fetchCurrentConversation, FETCH_CONVERSATION_INTERVAL)
	}

	window.addEventListener('unload', syncLeaveConversation)
})

onBeforeUnmount(() => {
	emit('teardown', leaveConversation())
})

/**
 * Leave the conversation and stop following it.
 */
async function leaveConversation() {
	EventBus.off('should-refresh-conversations', fetchCurrentConversation)
	EventBus.off('signaling-participant-list-changed', fetchCurrentConversation)
	window.removeEventListener('unload', syncLeaveConversation)

	if (fetchConversationInterval) {
		window.clearInterval(fetchConversationInterval)
		fetchConversationInterval = null
	}

	try {
		await store.dispatch('leaveConversation', { token: props.token })
	} catch (error) {
		console.error(error)
	}

	syncLeaveConversation()
}
</script>

<template>
	<RouterView class="interactive-room" />
</template>

<style lang="scss" scoped>
.interactive-room {
	height: 100%;
	overflow: hidden;
}
</style>
