/*!
 * SPDX-FileCopyrightText: 2026 Nextcloud GmbH and Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

import type { VueWrapper } from '@vue/test-utils'
import type { Mock } from 'vitest'
import type { Router } from 'vue-router'
import type { Store } from 'vuex'

import { flushPromises, mount } from '@vue/test-utils'
import { cloneDeep } from 'es-toolkit'
import { createPinia, setActivePinia } from 'pinia'
import { afterEach, beforeEach, describe, expect, test, vi } from 'vitest'
import { createMemoryHistory, createRouter } from 'vue-router'
import { createStore } from 'vuex'
import NcButton from '@nextcloud/vue/components/NcButton'
import CallEndLeaveButton from './CallEndLeaveButton.vue'
import { ATTENDEE, CONVERSATION, PARTICIPANT } from '../../constants.ts'
import storeConfig from '../../store/storeConfig.js'
import { useActorStore } from '../../stores/actor.ts'

describe('CallEndLeaveButton.vue', () => {
	const TOKEN = 'XXTOKENXX'
	let store: Store<unknown>
	let router: Router
	let leaveCallAction: Mock
	let wrapper: VueWrapper | undefined

	beforeEach(async () => {
		setActivePinia(createPinia())

		const testStoreConfig = cloneDeep(storeConfig)
		leaveCallAction = vi.fn()
		testStoreConfig.modules.participantsStore.actions.leaveCall = leaveCallAction
		store = createStore(testStoreConfig)

		router = createRouter({
			history: createMemoryHistory(),
			routes: [
				{ path: '/apps/spreed', name: 'root', component: { template: '<div />' } },
				{ path: '/apps/spreed/left-call', name: 'leftcall', component: { template: '<div />' } },
				{ path: '/call/:token', name: 'conversation', component: { template: '<div />' } },
			],
		})
		await router.push({ name: 'conversation', params: { token: TOKEN } })
	})

	afterEach(() => {
		// The token composable is shared, so it has to be released between tests
		wrapper?.unmount()
	})

	/**
	 * @param options options
	 * @param options.isVoiceRoom whether the conversation is a voice room
	 * @param options.isGuest whether the current actor is a guest
	 * @param options.actorType actor type of a guest (defaults to a regular guest)
	 */
	async function mountAndLeave({ isVoiceRoom, isGuest, actorType = ATTENDEE.ACTOR_TYPE.GUESTS }: { isVoiceRoom: boolean, isGuest: boolean, actorType?: string }) {
		store.dispatch('addConversation', {
			token: TOKEN,
			type: CONVERSATION.TYPE.PUBLIC,
			attributes: isVoiceRoom ? CONVERSATION.ATTRIBUTE.VOICE_ROOM : 0,
			participantType: isGuest ? PARTICIPANT.TYPE.GUEST : PARTICIPANT.TYPE.USER,
			objectType: '',
		})
		const actorStore = useActorStore()
		actorStore.actorType = isGuest ? actorType : ATTENDEE.ACTOR_TYPE.USERS
		actorStore.userId = isGuest ? null : 'user1'

		wrapper = mount(CallEndLeaveButton, {
			global: { plugins: [store, router] },
		})
		await wrapper.findComponent(NcButton).trigger('click')
		await flushPromises()
	}

	test('sends guests in a voice room to the left call page', async () => {
		await mountAndLeave({ isVoiceRoom: true, isGuest: true })

		expect(router.currentRoute.value.name).toBe('leftcall')
		expect(router.currentRoute.value.query.token).toBe(TOKEN)
		// Leaving the conversation (and the call) is handled by the route change
		expect(leaveCallAction).not.toHaveBeenCalled()
	})

	test('sends other actors that are not logged in to the left call page', async () => {
		await mountAndLeave({ isVoiceRoom: true, isGuest: true, actorType: ATTENDEE.ACTOR_TYPE.EMAILS })

		expect(router.currentRoute.value.name).toBe('leftcall')
		expect(router.currentRoute.value.query.token).toBe(TOKEN)
	})

	test('sends users in a voice room to the dashboard', async () => {
		await mountAndLeave({ isVoiceRoom: true, isGuest: false })

		expect(router.currentRoute.value.name).toBe('root')
		expect(leaveCallAction).not.toHaveBeenCalled()
	})

	test('keeps guests in other conversations and only leaves the call', async () => {
		await mountAndLeave({ isVoiceRoom: false, isGuest: true })

		expect(router.currentRoute.value.name).toBe('conversation')
		expect(leaveCallAction).toHaveBeenCalledTimes(1)
	})
})
