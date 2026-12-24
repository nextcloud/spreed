/*!
 * SPDX-FileCopyrightText: 2026 Nextcloud GmbH and Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

import { createApp } from 'vue'
import EmbeddedConversation from './EmbeddedConversation.vue'
import InteractiveRoomView from './InteractiveRoomView.vue'
import { initializeTalk } from '../../init.js'
import { createMemoryRouter } from '../../router/router.ts'
import store from '../../store/index.js'
import pinia from '../../stores/pinia.ts'

/**
 * Mount the interactive room view of the reference widget.
 *
 * @param {Element} el - element to mount into
 * @param {string} token - conversation token
 * @return {{ unmount: () => Promise<void> }|null} handle to unmount the view
 *         again, or null when another Talk instance already holds the page
 */
export function mountInteractiveRoom(el, token) {
	// Talk keeps one app instance per page, and joining the same conversation
	// twice as the same participant would conflict over the session.
	if (window.OCA?.Talk?.instance) {
		return null
	}

	initializeTalk()

	let teardown = Promise.resolve()
	const instance = createApp(InteractiveRoomView, {
		token,
		onTeardown: (promise) => {
			teardown = promise
		},
	})
		.use(store)
		.use(pinia)
		.use(createMemoryRouter(EmbeddedConversation, true))

	// NcAppSidebar renders its open button into the element NcContent hands it
	// through this key. Without one the button is dropped and the sidebar can
	// not be opened at all, so the host element takes that role here.
	instance.provide(Symbol.for('NcContent:selector'), el)

	window.OCA.Talk.instance = instance
	window.OCA.Talk.unmountInstance = function() {
		instance.unmount()
		delete window.OCA.Talk.instance
		delete window.OCA.Talk.unmountInstance
		delete window.OCA.Talk
	}

	instance.mount(el)

	return {
		// Leaving the conversation outlives the unmount, and the next
		// conversation cannot join the page until it has finished.
		unmount: async () => {
			window.OCA.Talk?.unmountInstance?.()
			await teardown
		},
	}
}
