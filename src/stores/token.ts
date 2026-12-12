/*!
 * SPDX-FileCopyrightText: 2019 Nextcloud GmbH and Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

import { defineStore } from 'pinia'
import { computed, onScopeDispose, ref } from 'vue'
import BrowserStorage from '../services/BrowserStorage.js'
import { EventBus } from '../services/EventBus.ts'

const RECENT_TOKENS_LIMIT = 6

export const useTokenStore = defineStore('token', () => {
	const token = ref<'' | (string & {})>('')
	const fileIdForToken = ref<string | null>(null)
	/**
	 * The joining of a room with the signaling server always lags
	 * behind the "joining" of it in talk's UI. For this reason we
	 * might have a window of time in which we might be in
	 * conversation B in talk's UI while still leaving conversation
	 * A in the signaling server.
	 */
	const lastJoinedConversationToken = ref<'' | (string & {})>('')

	const recentTokens = ref(readRecentTokens())

	const currentConversationIsJoined = computed(() => token.value !== '' && lastJoinedConversationToken.value === token.value)

	EventBus.on('signaling-join-room', handleSignalingJoinRoom)

	onScopeDispose(() => {
		EventBus.off('signaling-join-room', handleSignalingJoinRoom)
	})

	/**
	 * Handle signaling 'joinRoom' event
	 *
	 * @param payload
	 * @param payload."0" - conversation token
	 */
	function handleSignalingJoinRoom([token]: [string]) {
		updateLastJoinedConversationToken(token)
	}

	/**
	 * @param newToken token of active conversation
	 */
	function updateToken(newToken: string) {
		token.value = newToken
	}

	/**
	 * Coupled function to update both token and file ID
	 *
	 * @param newToken token of active conversation
	 * @param newFileId file ID of active conversation
	 */
	function updateTokenAndFileIdForToken(newToken: string, newFileId: string | null) {
		token.value = newToken
		fileIdForToken.value = newFileId
	}

	/**
	 * @param newToken token of last joined conversation
	 */
	function updateLastJoinedConversationToken(newToken: string) {
		lastJoinedConversationToken.value = newToken
	}

	/**
	 * Move the token to the top of the recently opened conversations
	 *
	 * @param newToken token of opened conversation
	 */
	function addRecentToken(newToken: string) {
		recentTokens.value = [newToken, ...readRecentTokens().filter((recentToken) => recentToken !== newToken)].slice(0, RECENT_TOKENS_LIMIT)
		BrowserStorage.setItem('recentTokens', recentTokens.value.join(','))
	}

	/**
	 * Read the recently opened conversations again, as other tabs may have changed them
	 */
	function refreshRecentTokens() {
		recentTokens.value = readRecentTokens()
	}

	/**
	 * Read the recently opened conversations from browser storage
	 */
	function readRecentTokens(): string[] {
		return BrowserStorage.getItem('recentTokens')?.split(',').filter(Boolean) ?? []
	}

	/**
	 * Forget the recently opened conversations
	 */
	function clearRecentTokens() {
		recentTokens.value = []
		BrowserStorage.removeItem('recentTokens')
	}

	return {
		token,
		fileIdForToken,
		lastJoinedConversationToken,
		currentConversationIsJoined,
		recentTokens,

		updateToken,
		updateTokenAndFileIdForToken,
		updateLastJoinedConversationToken,
		addRecentToken,
		refreshRecentTokens,
		clearRecentTokens,
	}
})
