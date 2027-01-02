/*!
 * SPDX-FileCopyrightText: 2026 Nextcloud GmbH and Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

import { flushPromises, shallowMount } from '@vue/test-utils'
import { cloneDeep } from 'es-toolkit'
import { createPinia, setActivePinia } from 'pinia'
import { beforeEach, describe, expect, test, vi } from 'vitest'
import { nextTick, ref } from 'vue'
import { createStore } from 'vuex'
import NcNoteCard from '@nextcloud/vue/components/NcNoteCard'
import NcRichContenteditable from '@nextcloud/vue/components/NcRichContenteditable'
import NewMessage from './NewMessage.vue'
import NewMessageAbsenceInfo from './NewMessageAbsenceInfo.vue'
import router from '../../__mocks__/router.js'
import * as useIsInCallModule from '../../composables/useIsInCall.js'
import { ATTENDEE, CONVERSATION, PARTICIPANT } from '../../constants.ts'
import storeConfig from '../../store/storeConfig.js'
import { useChatExtrasStore } from '../../stores/chatExtras.ts'
import { useGroupwareStore } from '../../stores/groupware.ts'
import { useTokenStore } from '../../stores/token.ts'

const TOKEN = 'XXTOKENXX'

describe('NewMessage.vue', () => {
	let store
	let conversation

	/**
	 * @param {number} attendeeId Unique attendee id
	 * @param {string} actorType Actor type of the participant
	 */
	function addParticipant(attendeeId, actorType = ATTENDEE.ACTOR_TYPE.USERS) {
		store.dispatch('addParticipant', {
			token: TOKEN,
			participant: {
				attendeeId,
				actorType,
				actorId: `actor-${attendeeId}`,
				displayName: `Participant ${attendeeId}`,
			},
		})
	}

	/**
	 * @param {object} [props] Additional props of the component
	 * @return {import('@vue/test-utils').VueWrapper}
	 */
	function mountNewMessage(props) {
		return shallowMount(NewMessage, {
			global: {
				plugins: [router, store],
			},
			props: {
				token: TOKEN,
				...props,
			},
		})
	}

	beforeEach(() => {
		setActivePinia(createPinia())

		const tokenStore = useTokenStore()
		tokenStore.updateToken(TOKEN)
		tokenStore.updateLastJoinedConversationToken(TOKEN)

		conversation = ref({
			token: TOKEN,
			type: CONVERSATION.TYPE.GROUP,
			readOnly: CONVERSATION.STATE.READ_WRITE,
			permissions: PARTICIPANT.PERMISSIONS.CHAT,
			mentionPermissions: CONVERSATION.MENTION_PERMISSIONS.EVERYONE,
			participantType: PARTICIPANT.TYPE.USER,
		})
		const testStoreConfig = cloneDeep(storeConfig)
		testStoreConfig.modules.conversationsStore.getters.conversation = () => () => conversation.value
		store = createStore(testStoreConfig)
	})

	test('uses the sidebar participant count for the mention-all warning threshold', async () => {
		for (let attendeeId = 1; attendeeId <= 16; attendeeId++) {
			addParticipant(attendeeId)
		}
		addParticipant(17, ATTENDEE.ACTOR_TYPE.GUESTS)
		addParticipant(18, ATTENDEE.ACTOR_TYPE.EMAILS)
		addParticipant(19, ATTENDEE.ACTOR_TYPE.FEDERATED_USERS)
		addParticipant(101, ATTENDEE.ACTOR_TYPE.GROUPS)
		addParticipant(102, ATTENDEE.ACTOR_TYPE.CIRCLES)
		addParticipant(103, ATTENDEE.ACTOR_TYPE.TEAMS)
		addParticipant(104, ATTENDEE.ACTOR_TYPE.BOTS)
		addParticipant(105, ATTENDEE.ACTOR_TYPE.BRIDGED)

		const wrapper = mountNewMessage()
		await wrapper.setData({ text: '@all hello' })

		expect(wrapper.vm.participantCount).toBe(19)
		expect(wrapper.vm.showMentionAllWarning).toBe(false)

		addParticipant(20)

		expect(wrapper.vm.participantCount).toBe(20)
		expect(wrapper.vm.showMentionAllWarning).toBe(true)
		expect(wrapper.vm.mentionAllWarningText).toBe('This will notify 20 participants.')
	})

	test('shows the mention-all warning when the participant count is unknown', async () => {
		const wrapper = mountNewMessage()
		await wrapper.setData({ text: '@all hello' })

		expect(wrapper.vm.showMentionAllWarning).toBe(true)
		expect(wrapper.vm.mentionAllWarningText).toBe('This will notify all participants.')
	})

	test('labels the message field in a regular chat', () => {
		const field = mountNewMessage().findComponent(NcRichContenteditable)

		expect(field.attributes('aria-label')).toBe('Write a message …')
	})

	test.each([
		['1 week', 604800],
		['90 days', 7776000],
	])('hints that messages expire in %s', (duration, messageExpiration) => {
		conversation.value.messageExpiration = messageExpiration

		const noteCard = mountNewMessage().findComponent(NcNoteCard)

		expect(noteCard.props('type')).toBe('info')
		expect(noteCard.props('text')).toBe(`Message will expire in ${duration}`)
	})

	test.each([
		['expiration is off', { messageExpiration: 0 }],
		['expiration is longer than 90 days', { messageExpiration: 7862400 }],
		['conversation is read-only', { readOnly: CONVERSATION.STATE.READ_ONLY }],
		['participant can not post messages', { permissions: PARTICIPANT.PERMISSIONS.CUSTOM }],
		['message is broadcasted to breakout rooms', {}, { dialog: true, broadcast: true }],
	])('does not hint about expiration when %s', (_, attributes, props) => {
		Object.assign(conversation.value, { messageExpiration: 604800 }, attributes)

		expect(mountNewMessage(props).findComponent(NcNoteCard).exists()).toBe(false)
	})

	test('does not hint about expiration when in call', () => {
		vi.spyOn(useIsInCallModule, 'useIsInCall').mockReturnValueOnce(ref(true))
		conversation.value.messageExpiration = 604800

		expect(mountNewMessage().findComponent(NcNoteCard).exists()).toBe(false)
	})

	test('does not hint about expiration when a sent message is edited', async () => {
		conversation.value.messageExpiration = 604800
		const wrapper = mountNewMessage()

		useChatExtrasStore().setMessageIdToEdit(TOKEN, 1)
		await nextTick()

		expect(wrapper.findComponent(NcNoteCard).exists()).toBe(false)
	})

	test('hints that messages expire when a scheduled message is edited', async () => {
		conversation.value.messageExpiration = 604800
		const wrapper = mountNewMessage()

		const chatExtrasStore = useChatExtrasStore()
		vi.spyOn(chatExtrasStore, 'getScheduledMessage').mockReturnValue({ message: 'text', timestamp: 0 })
		chatExtrasStore.setShowScheduledMessages(true)
		await nextTick()
		chatExtrasStore.setMessageIdToEdit(TOKEN, '1')
		await nextTick()

		expect(wrapper.vm.messageToEdit).toBeDefined()
		expect(wrapper.findComponent(NcNoteCard).props('text')).toBe('Message will expire in 1 week')
	})

	describe('out of office', () => {
		let groupwareStore

		/**
		 * @param {string} status User status of the other participant
		 */
		function setOneToOneConversation(status) {
			conversation.value = {
				...conversation.value,
				type: CONVERSATION.TYPE.ONE_TO_ONE,
				name: 'alice',
				displayName: 'Alice',
				status,
			}
		}

		beforeEach(() => {
			groupwareStore = useGroupwareStore()
			vi.spyOn(groupwareStore, 'getUserAbsence').mockResolvedValue(null)
		})

		test('is requested once the conversation is loaded', async () => {
			conversation.value = undefined
			mountNewMessage()
			expect(groupwareStore.getUserAbsence).not.toHaveBeenCalled()

			setOneToOneConversation('dnd')
			await flushPromises()

			expect(groupwareStore.getUserAbsence).toHaveBeenCalledExactlyOnceWith({ token: TOKEN, userId: 'alice' })
		})

		test('is cleared when opening a private chat from a group', async () => {
			const wrapper = mountNewMessage()
			groupwareStore.absence.private = { userId: 'alice' }
			setOneToOneConversation('online')
			await wrapper.setProps({ token: 'private' })

			expect(groupwareStore.absence.private).toBeUndefined()
			expect(wrapper.findComponent(NewMessageAbsenceInfo).exists()).toBe(false)
		})

		test('is shown only while the user is absent', async () => {
			groupwareStore.absence[TOKEN] = { userId: 'alice' }
			setOneToOneConversation('dnd')
			const wrapper = mountNewMessage()
			expect(groupwareStore.getUserAbsence).toHaveBeenCalledTimes(1)
			expect(wrapper.findComponent(NewMessageAbsenceInfo).exists()).toBe(true)

			setOneToOneConversation('online')
			await flushPromises()

			expect(wrapper.findComponent(NewMessageAbsenceInfo).exists()).toBe(false)
			expect(groupwareStore.absence[TOKEN]).toBeUndefined()
		})
	})
})
