/*!
 * SPDX-FileCopyrightText: 2026 Nextcloud GmbH and Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

import { shallowMount } from '@vue/test-utils'
import { createPinia, setActivePinia } from 'pinia'
import { afterEach, beforeEach, describe, expect, it, vi } from 'vitest'
import { ref } from 'vue'
import { createStore } from 'vuex'
import PublicShareSidebar from '../publicShare/PublicShareSidebar.vue'
import PublicShareAuthSidebar from '../publicShareAuth/PublicShareAuthSidebar.vue'
import { leaveConversationSync } from '../../services/participantsService.js'
import { useTokenStore } from '../../stores/token.ts'
import { signalingKill } from '../../utils/webrtc/index.js'

const isLeavingAfterSessionIssue = ref(false)

vi.mock('../../composables/useGetMessages.ts', () => ({ useGetMessagesProvider: vi.fn() }))
vi.mock('../../composables/useHashCheck.js', () => ({ useHashCheck: vi.fn() }))
vi.mock('../../composables/useIsInCall.js', () => ({ useIsInCall: vi.fn(() => false) }))
vi.mock('../../composables/useRecordingStatusSync.ts', () => ({ useRecordingStatusSync: vi.fn() }))
vi.mock('../../composables/useSessionIssueHandler.ts', () => ({
	useSessionIssueHandler: vi.fn(() => isLeavingAfterSessionIssue),
}))
vi.mock('../../services/participantsService.js', () => ({
	leaveConversationSync: vi.fn(),
	setGuestUserName: vi.fn(),
}))
vi.mock('../../utils/webrtc/index.js', () => ({ signalingKill: vi.fn() }))

describe.each([
	['PublicShareSidebar', PublicShareSidebar, { shareToken: 'XXSHAREXX', state: { isOpen: false } }],
	['PublicShareAuthSidebar', PublicShareAuthSidebar, {}],
])('%s', (_, component, props) => {
	const TOKEN = 'XXTOKENXX'
	let tokenStore

	beforeEach(() => {
		setActivePinia(createPinia())
		tokenStore = useTokenStore()
		tokenStore.updateToken(TOKEN)
		isLeavingAfterSessionIssue.value = false

		shallowMount(component, {
			props,
			global: {
				plugins: [createStore({ getters: { conversation: () => () => undefined } })],
				stubs: { RouterView: true },
			},
		})
	})

	afterEach(() => {
		// Listeners of the component outlive the test, and do nothing without a token
		tokenStore.updateToken('')
		vi.clearAllMocks()
	})

	it('leaves the conversation on pagehide', () => {
		window.dispatchEvent(new Event('pagehide'))

		expect(signalingKill).toHaveBeenCalledTimes(1)
		expect(leaveConversationSync).toHaveBeenCalledExactlyOnceWith(TOKEN)
	})

	it('does not send the leave request after a session issue', () => {
		isLeavingAfterSessionIssue.value = true
		window.dispatchEvent(new Event('pagehide'))

		expect(signalingKill).toHaveBeenCalledTimes(1)
		expect(leaveConversationSync).not.toHaveBeenCalled()
	})

	it('does nothing without a conversation', () => {
		tokenStore.updateToken('')
		window.dispatchEvent(new Event('pagehide'))

		expect(signalingKill).not.toHaveBeenCalled()
		expect(leaveConversationSync).not.toHaveBeenCalled()
	})
})
