/*!
 * SPDX-FileCopyrightText: 2026 Nextcloud GmbH and Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

import type { CallReference } from '../../types/index.ts'

import { getCSPNonce } from '@nextcloud/auth'
import { generateFilePath } from '@nextcloud/router'
import { registerWidget } from '@nextcloud/vue/functions/reference'
import { routeLocationKey, routerKey } from 'vue-router'

if (!IS_DESKTOP) {
	// CSP config for webpack dynamic chunk loading
	__webpack_nonce__ = getCSPNonce()

	// Correct the root of the app for chunk loading
	__webpack_public_path__ = generateFilePath('spreed', '', 'js/')
}

type Widget = {
	render: (live: boolean) => void
	destroy: () => void
}

/**
 * Talk holds one app instance, one signaling connection and one current
 * conversation per page, so at most one widget can show a live conversation.
 * Opening another widget sends the previous one back to its card.
 */
const widgets = new Map<Element, Widget>()
let liveElement: Element | null = null

// Talk's own page already owns the page-wide Talk instance, so a widget there
// can never go live and must not offer an interactive view.
const isTalkPage = !!document.querySelector('#content.app-spreed')

/**
 * Show one widget's conversation live and send any other live one back to its card.
 *
 * @param el - element of the widget to show live
 */
function setLive(el: Element) {
	if (liveElement && liveElement !== el) {
		widgets.get(liveElement)?.render(false)
	}
	liveElement = el
	widgets.get(el)?.render(true)
}

registerWidget('call', async (el, { richObject, accessible, interactive }) => {
	const reference = richObject as unknown as CallReference | null
	const token = reference?.id

	const { createApp } = await import('vue')
	const { default: TalkReferenceWidget } = await import('./TalkReferenceWidget.vue')

	let unmount: (() => void) | undefined

	const renderCard = () => {
		const app = createApp(TalkReferenceWidget, {
			richObject,
			accessible,
			canOpen: Boolean(interactive && accessible && token),
			onOpen: () => setLive(el),
		})
		// Talk page: reuse its router, so the card navigates without a page reload
		const talkRouter = window.OCA.Talk?.instance?.$router
		if (talkRouter) {
			app.provide(routerKey, talkRouter)
			app.provide(routeLocationKey, talkRouter.currentRoute.value)
		}
		app.mount(el)
		unmount = () => app.unmount()
	}

	const render = async (live: boolean) => {
		unmount?.()
		unmount = undefined

		if (live && token) {
			const { mountInteractiveRoom } = await import('./mountInteractiveRoom.js')
			const handle = mountInteractiveRoom(el, token)
			if (handle) {
				unmount = handle.unmount
				return
			}
			// A Talk instance we do not own holds the page: stay a card
			liveElement = null
		}

		renderCard()
	}

	widgets.set(el, {
		render,
		destroy: () => {
			unmount?.()
			widgets.delete(el)
			if (liveElement === el) {
				liveElement = null
			}
		},
	})

	renderCard()
}, (root) => {
	// Upstream passes the widget root element here, not the element the widget
	// was rendered into, so match the element by containment.
	for (const [el, widget] of widgets) {
		if (root === el || root.contains(el)) {
			widget.destroy()
		}
	}
}, { hasInteractiveView: !isTalkPage, isResizable: true })
