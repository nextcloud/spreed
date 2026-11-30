/*!
 * SPDX-FileCopyrightText: 2026 Nextcloud GmbH and Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

import type { CallReference } from '../../types/index.ts'

import { getCSPNonce, getCurrentUser } from '@nextcloud/auth'
import { showError } from '@nextcloud/dialogs'
import { t } from '@nextcloud/l10n'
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
	render: (live: boolean) => Promise<void>
	destroy: () => void
}

type Snapshot = {
	node: HTMLElement
	scrollTop: number
}

/**
 * Height contract of an embedded conversation. It is set on the element the
 * widget is rendered into, because that is where the reference widget reads
 * the bounds of its resize handle from.
 *
 * The conversation sizes itself against this height, so it has to be a
 * definite one rather than a share of a container that grows with its content.
 * Growing to a height the reader drags the widget to is what `flex` is for.
 */
const hostStyle: Record<string, string> = {
	height: '50vh',
	'min-height': '300px',
	'max-height': '80vh',
	flex: '1 1 auto',
	// Anchors the sidebar toggle the conversation places here, see
	// mountInteractiveRoom().
	position: 'relative',
}

/**
 * Talk holds one app instance, one signaling connection and one current
 * conversation per page, so at most one widget can be live at a time. Opening
 * another conversation sends the previous one to sleep.
 */
const widgets = new Map<Element, Widget>()
let liveElement: Element | null = null

// Talk's own page already owns the page-wide Talk instance, so a widget there
// can never go live and must not advertise an interactive view.
const isTalkPage = !!document.querySelector('#content.app-spreed')

/**
 * Give the widget host the size of an embedded conversation, or take it away.
 *
 * @param el - element the widget is rendered into
 * @param embedded - whether the element holds a conversation rather than a card
 */
function setHostSize(el: HTMLElement, embedded: boolean) {
	for (const [property, value] of Object.entries(hostStyle)) {
		if (embedded) {
			el.style.setProperty(property, value)
		} else {
			el.style.removeProperty(property)
		}
	}
}

/**
 * Freeze what a live conversation shows, so a sleeping widget keeps showing
 * the messages it last loaded. Only one Talk app can be mounted per page, so a
 * sleeping conversation cannot stay a running component.
 *
 * @param el - element the live conversation is mounted in
 */
function takeSnapshot(el: Element): Snapshot | null {
	// Not the first child: the conversation puts its sidebar toggle here too.
	const root = el.querySelector<HTMLElement>('.embedded-conversation')
	if (!root) {
		return null
	}

	return {
		node: root.cloneNode(true) as HTMLElement,
		scrollTop: root.querySelector('.scroller')?.scrollTop ?? 0,
	}
}

/**
 * Conversations are opened and closed one after another. Mounting one while the
 * previous is still leaving would hand the page to a session that is about to
 * be ended.
 */
let pending: Promise<unknown> = Promise.resolve()

/**
 * Show one widget's conversation live and send any other live one to sleep.
 *
 * @param el - element of the widget to show live
 */
function setLive(el: Element) {
	pending = pending.then(async () => {
		if (liveElement && liveElement !== el) {
			await widgets.get(liveElement)?.render(false)
		}
		liveElement = el
		await widgets.get(el)?.render(true)
	})
}

registerWidget('call', async (el, { richObject, accessible, interactive }) => {
	const reference = richObject as unknown as CallReference | null
	const token = reference?.id
	// A guest has no session of their own to join a conversation with, so a
	// public share page only ever shows the card. A conversation linked from
	// within an embedded conversation cannot take the page from the one showing
	// it either.
	const canOpen = Boolean(interactive && accessible && token && getCurrentUser()
		&& !el.closest('.embedded-conversation'))

	const { createApp } = await import('vue')
	const { default: TalkReferenceWidget } = await import('./TalkReferenceWidget.vue')

	let unmount: (() => void) | undefined
	let isLive = false

	const renderCard = () => {
		setHostSize(el as HTMLElement, false)

		const app = createApp(TalkReferenceWidget, {
			richObject,
			accessible,
			canOpen,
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
		const snapshot = isLive && !live ? takeSnapshot(el) : null

		await unmount?.()
		unmount = undefined
		isLive = false

		if (live && token) {
			const { mountInteractiveRoom } = await import('./mountInteractiveRoom.js')

			setHostSize(el as HTMLElement, true)
			const handle = mountInteractiveRoom(el, token)
			if (handle) {
				unmount = handle.unmount
				isLive = true
				return
			}

			// A Talk instance we do not own holds the page: stay a card
			liveElement = null
			showError(t('spreed', 'Talk is already open elsewhere on this page'))
		}

		if (snapshot) {
			const { default: SleepingRoomView } = await import('./SleepingRoomView.vue')

			const app = createApp(SleepingRoomView, {
				...snapshot,
				onResume: () => setLive(el),
			})
			app.mount(el)
			unmount = () => app.unmount()
			return
		}

		renderCard()
	}

	widgets.set(el, {
		render,
		destroy: () => {
			pending = pending.then(() => unmount?.())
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
