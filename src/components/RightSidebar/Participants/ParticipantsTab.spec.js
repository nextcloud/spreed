/*!
 * SPDX-FileCopyrightText: 2026 Nextcloud GmbH and Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

import { flushPromises, mount } from '@vue/test-utils'
import { createPinia, setActivePinia } from 'pinia'
import { describe, expect, test, vi } from 'vitest'
import { reactive } from 'vue'
import { createStore } from 'vuex'
import ParticipantsTab from './ParticipantsTab.vue'
import router from '../../../__mocks__/router.js'
import { CONVERSATION, PARTICIPANT } from '../../../constants.ts'
import { findNcActionButton } from '../../../test-helpers.js'

vi.mock('../../../composables/useGetParticipants.ts', () => ({
	useGetParticipants: () => ({ cancelableGetParticipants: vi.fn() }),
}))

describe('ParticipantsTab.vue', () => {
	test('filters the participants for moderators of group conversations only', async () => {
		setActivePinia(createPinia())
		await router.push({ name: 'conversation', params: { token: 'room' } })
		const room = reactive({ type: CONVERSATION.TYPE.GROUP, participantType: PARTICIPANT.TYPE.MODERATOR })
		const store = createStore({
			getters: {
				conversation: () => (token) => token === 'room' ? room : undefined,
				isModerator: () => room.participantType === PARTICIPANT.TYPE.MODERATOR,
				participantsInitialised: () => () => true,
				participantsList: () => () => [{
					attendeeId: 1,
					displayName: 'Alice',
					participantType: PARTICIPANT.TYPE.USER,
					permissions: PARTICIPANT.PERMISSIONS.CHAT,
				}],
			},
		})
		const wrapper = mount(ParticipantsTab, {
			props: { canAdd: false, canSearch: false },
			global: {
				plugins: [router, store],
				stubs: {
					NcPopover: { template: '<div><slot /></div>' },
					ParticipantItem: { props: ['participant'], template: '<span>{{ participant.displayName }}</span>' },
				},
			},
		})

		await flushPromises()
		expect(wrapper.text()).toContain('Alice')
		await findNcActionButton(wrapper, 'No permissions').get('button').trigger('click')
		expect(wrapper.text()).toContain('No participants match this filter')
		expect(wrapper.text()).not.toContain('Alice')

		room.participantType = PARTICIPANT.TYPE.USER
		await flushPromises()
		expect(wrapper.text()).toContain('Alice')
		expect(wrapper.text()).not.toContain('No permissions')

		room.type = CONVERSATION.TYPE.ONE_TO_ONE
		room.participantType = PARTICIPANT.TYPE.MODERATOR
		await flushPromises()
		expect(wrapper.text()).not.toContain('No permissions')
		wrapper.unmount()
	})
})
