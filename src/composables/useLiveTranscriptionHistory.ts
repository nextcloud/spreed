/*!
 * SPDX-FileCopyrightText: 2026 Nextcloud GmbH and Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

import type { MaybeRefOrGetter } from 'vue'
import type { SignalingMessage } from '../types/index.ts'

import { onBeforeUnmount, toValue, watch } from 'vue'
import { getTalkConfig } from '../services/CapabilitiesManager.ts'
import { EventBus } from '../services/EventBus.ts'
import { useCallViewStore } from '../stores/callView.ts'
import { useLiveTranscriptionHistoryStore } from '../stores/liveTranscriptionHistory.ts'
import { isTranscriptSignalingMessage } from '../utils/liveTranscriptionHistory.ts'

/**
 * Keep the history of the live transcription of the call for as long as the
 * live transcription is enabled, whether or not the history is shown.
 *
 * The texts are taken directly from the signaling messages, as the call
 * participant models neither provide the own texts nor the position and the
 * actor of a text.
 *
 * @param token token of the conversation the call takes place in
 */
export function useLiveTranscriptionHistory(token: MaybeRefOrGetter<string>) {
	const callViewStore = useCallViewStore()
	const liveTranscriptionHistoryStore = useLiveTranscriptionHistoryStore()

	watch(() => callViewStore.isLiveTranscriptionEnabled, (isEnabled) => {
		if (isEnabled && getTalkConfig(toValue(token), 'call', 'live-transcription-history')) {
			// Listen first, so no text is missed while the history is read
			EventBus.on('signaling-message', handleSignalingMessage)
			liveTranscriptionHistoryStore.start(toValue(token))
		} else {
			stop()
		}
	}, { immediate: true })

	onBeforeUnmount(stop)

	/**
	 * Stop listening and drop the history
	 */
	function stop() {
		EventBus.off('signaling-message', handleSignalingMessage)
		liveTranscriptionHistoryStore.clear()
	}

	/**
	 * Handle signaling 'message' event
	 *
	 * @param payload
	 * @param payload."0" - message sent by another session
	 */
	function handleSignalingMessage([message]: [SignalingMessage]) {
		if (isTranscriptSignalingMessage(message)) {
			liveTranscriptionHistoryStore.handleTranscriptMessage(message)
		}
	}
}
