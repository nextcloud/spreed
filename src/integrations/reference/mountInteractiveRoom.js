/*!
 * SPDX-FileCopyrightText: 2026 Nextcloud GmbH and Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

import { createApp } from 'vue'
import InteractiveRoomView from './InteractiveRoomView.vue'
import { initializeTalk } from '../../init.js'
import { createMemoryRouter } from '../../router/router.ts'
import store from '../../store/index.js'
import pinia from '../../stores/pinia.ts'

/**
 * Height contract of the embedded room. It lives on the element the widget is
 * rendered into because that is where the reference widget reads the bounds of
 * its resize handle from.
 */
const hostStyle = {
	height: '100%',
	minHeight: '50vh',
	maxHeight: '80vh',
}

/**
 * Mount the interactive room view of the reference widget.
 *
 * @param el - element to mount into
 * @param token - conversation token
 * @return {object|null} handle with an unmount() method, or null when another
 *         Talk instance already holds the page
 */
export function mountInteractiveRoom(el, token) {
	// Talk keeps one app instance per page, and joining the same conversation
	// twice as the same participant would conflict over the session.
	if (window.OCA?.Talk?.instance) {
		return null
	}

	initializeTalk()

	const instance = createApp(InteractiveRoomView, { token })
		.use(store)
		.use(pinia)
		.use(createMemoryRouter())

	window.OCA.Talk.instance = instance
	window.OCA.Talk.unmountInstance = function() {
		instance.unmount()
		delete window.OCA.Talk.instance
		delete window.OCA.Talk.unmountInstance
		delete window.OCA.Talk
	}

	Object.assign(el.style, hostStyle)
	instance.mount(el)

	return {
		unmount: () => {
			window.OCA.Talk?.unmountInstance?.()
			for (const property of Object.keys(hostStyle)) {
				el.style[property] = ''
			}
		},
	}
}
