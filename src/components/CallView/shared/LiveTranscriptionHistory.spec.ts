/*!
 * SPDX-FileCopyrightText: 2026 Nextcloud GmbH and Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

import type * as LiveTranscriptionHistoryUtils from '../../../utils/liveTranscriptionHistory.ts'

import { flushPromises, mount } from '@vue/test-utils'
import { createPinia, setActivePinia } from 'pinia'
import { afterEach, beforeEach, describe, expect, it, vi } from 'vitest'
import { useStore } from 'vuex'
import LiveTranscriptionHistory from './LiveTranscriptionHistory.vue'
import { useActorStore } from '../../../stores/actor.ts'
import { useLiveTranscriptionStore } from '../../../stores/liveTranscription.ts'
import { useLiveTranscriptionHistoryStore } from '../../../stores/liveTranscriptionHistory.ts'
import { groupLiveTranscriptionHistory } from '../../../utils/liveTranscriptionHistory.ts'

vi.mock('vuex', async (importOriginal) => ({
	...(await importOriginal()),
	useStore: vi.fn(),
}))

vi.mock('../../../utils/liveTranscriptionHistory.ts', async (importOriginal) => {
	const original = await importOriginal<typeof LiveTranscriptionHistoryUtils>()
	return {
		...original,
		groupLiveTranscriptionHistory: vi.fn(original.groupLiveTranscriptionHistory),
	}
})

const TOKEN = 'XXTOKENXX'
// The call started at 10:00:00
const CALL_START = 1794564000

const ATTENDEES = [
	{ attendeeId: 1, actorType: 'users', actorId: 'alice', displayName: 'Alice' },
	{ attendeeId: 2, actorType: 'users', actorId: 'bob', displayName: 'Bob' },
]

describe('LiveTranscriptionHistory.vue', () => {
	let liveTranscriptionHistoryStore: ReturnType<typeof useLiveTranscriptionHistoryStore>
	let callParticipantModels: { attributes: { peerId: string, actorType?: string, actorId?: string, name?: string } }[]

	/**
	 * @param expanded whether the history is shown
	 */
	function mountHistory(expanded: boolean) {
		return mount(LiveTranscriptionHistory, {
			props: { token: TOKEN, expanded, callParticipantModels, ownSignalingSessionId: 'bob-session' },
			global: {
				stubs: { AvatarWrapper: true },
			},
		})
	}

	/**
	 * Get the texts of the rows, with a space between their elements
	 *
	 * @param wrapper the mounted component
	 */
	function shownRows(wrapper: ReturnType<typeof mountHistory>) {
		return wrapper.findAll('.live-transcription-history__join, .live-transcription-history__block')
			.map((row) => row.findAll('span').map((element) => element.text()).join(' '))
	}

	beforeEach(() => {
		setActivePinia(createPinia())
		callParticipantModels = []

		vi.mocked(useStore).mockReturnValue({
			getters: {
				conversation: () => ({ token: TOKEN, callStartTime: CALL_START }),
				findParticipant: (token: string, identifier: { actorType?: string, actorId?: string }) => {
					return ATTENDEES.find((attendee) => attendee.actorType === identifier.actorType && attendee.actorId === identifier.actorId) ?? null
				},
			},
		} as ReturnType<typeof useStore>)

		const actorStore = useActorStore()
		actorStore.actorType = 'users'
		actorStore.actorId = 'bob'

		useLiveTranscriptionStore().languages = {
			en: { name: 'English', metadata: { separator: ' ', rtl: false } },
			ar: { name: 'Arabic', metadata: { separator: ' ', rtl: true } },
		}

		liveTranscriptionHistoryStore = useLiveTranscriptionHistoryStore()
		liveTranscriptionHistoryStore.entries = [
			{ seq: 1, type: 'join', speakerSessionId: 'alice-session', t: (CALL_START + 42) * 1000, actorType: 'users', actorId: 'alice' },
			{ seq: 2, type: 'final', speakerSessionId: 'alice-session', t: (CALL_START + 45) * 1000, message: 'And', langId: 'en', actorType: 'users', actorId: 'alice' },
			{ seq: 3, type: 'final', speakerSessionId: 'alice-session', t: (CALL_START + 47) * 1000, message: 'so, my fellow Americans.', langId: 'en', actorType: 'users', actorId: 'alice' },
			{ seq: 4, type: 'join', speakerSessionId: 'bob-session', t: (CALL_START + 125) * 1000, actorType: 'users', actorId: 'bob' },
			{ seq: 5, type: 'final', speakerSessionId: 'bob-session', t: (CALL_START + 3725) * 1000, message: 'Sorry I am late.', langId: 'en', actorType: 'users', actorId: 'bob' },
			{ seq: 6, type: 'final', speakerSessionId: 'carol-session', t: (CALL_START + 3730) * 1000, message: 'No problem.', langId: 'en', actorType: 'users', actorId: 'carol' },
		]
		liveTranscriptionHistoryStore.head = 6
	})

	describe('collapsed', () => {
		it('only shows a button to show the history', () => {
			const wrapper = mountHistory(false)

			const button = wrapper.get('button')
			expect(button.attributes('aria-label')).toBe('Show transcription history')
			expect(button.attributes('aria-expanded')).toBe('false')
			expect(wrapper.find('.live-transcription-history__panel').exists()).toBe(false)
		})

		it('asks to be expanded when the button is clicked', async () => {
			const wrapper = mountHistory(false)

			await wrapper.get('button').trigger('click')

			expect(wrapper.emitted('update:expanded')).toEqual([[true]])
		})

		it('does not group the texts', async () => {
			vi.mocked(groupLiveTranscriptionHistory).mockClear()
			mountHistory(false)

			liveTranscriptionHistoryStore.entries.push({ seq: 7, type: 'final', speakerSessionId: 'alice-session', t: (CALL_START + 3740) * 1000, message: 'Good.', langId: 'en', actorType: 'users', actorId: 'alice' })
			liveTranscriptionHistoryStore.partials['alice-session'] = { speakerSessionId: 'alice-session', message: 'Let us', langId: 'en', actorType: 'users', actorId: 'alice' }
			await flushPromises()

			expect(groupLiveTranscriptionHistory).not.toHaveBeenCalled()
		})
	})

	describe('expanded', () => {
		it('shows a button to go back to the live transcription', async () => {
			const wrapper = mountHistory(true)

			const button = wrapper.get('button.live-transcription-history__toggle')
			expect(button.attributes('aria-label')).toBe('Hide transcription history')
			expect(button.attributes('aria-expanded')).toBe('true')

			await button.trigger('click')

			expect(wrapper.emitted('update:expanded')).toEqual([[false]])
		})

		it('shows the history with speakers, joins and the time since the call started', () => {
			const wrapper = mountHistory(true)

			expect(wrapper.get('.live-transcription-history__header').text()).toContain('Transcription of this call')
			expect(shownRows(wrapper)).toEqual([
				'Alice joined · 00:42',
				'Alice 00:45 And so, my fellow Americans.',
				'You joined here · 02:05',
				'Bob you 1:02:05 Sorry I am late.',
				'Unknown user 1:02:10 No problem.',
			])
		})

		it('names a speaker Talk does not know as the call does, also after they left', async () => {
			callParticipantModels = [{ attributes: { peerId: 'carol-session', actorType: 'users', actorId: 'carol', name: 'Carol' } }]
			const wrapper = mountHistory(true)

			expect(shownRows(wrapper).at(-1)).toBe('Carol 1:02:10 No problem.')

			await wrapper.setProps({ callParticipantModels: [] })

			expect(shownRows(wrapper).at(-1)).toBe('Carol 1:02:10 No problem.')
		})

		it('names a guest without a name like everywhere else', () => {
			liveTranscriptionHistoryStore.entries = [
				{ seq: 1, type: 'final', speakerSessionId: 'guest-session', t: (CALL_START + 45) * 1000, message: 'Hello', langId: 'en', actorType: 'guests', actorId: 'abc' },
			]

			const wrapper = mountHistory(true)

			expect(shownRows(wrapper)).toEqual(['Guest 00:45 Hello'])
		})

		it('shows the rows as a list', () => {
			const wrapper = mountHistory(true)

			expect(wrapper.findAll('ul.live-transcription-history__rows > li')).toHaveLength(5)
		})

		it('passes the speaker to the avatar', () => {
			const wrapper = mountHistory(true)

			const avatar = wrapper.findComponent({ name: 'AvatarWrapper' })
			expect(avatar.props()).toMatchObject({ id: 'alice', source: 'users', name: 'Alice', token: TOKEN })
		})

		it('shows a text that may still change as a row of its own after the final texts', () => {
			liveTranscriptionHistoryStore.partials = {
				'carol-session': { speakerSessionId: 'carol-session', message: 'We just', langId: 'en', actorType: 'users', actorId: 'carol' },
			}

			const wrapper = mountHistory(true)

			expect(shownRows(wrapper).slice(-2)).toEqual(['Unknown user 1:02:10 No problem.', 'Unknown user We just'])
			expect(wrapper.findAll('.live-transcription-history__block--pending').map((row) => row.get('.live-transcription-history__chunks').text())).toEqual(['We just'])
		})

		it('does not group the final texts again when a text that may still change is updated', async () => {
			const wrapper = mountHistory(true)
			vi.mocked(groupLiveTranscriptionHistory).mockClear()

			liveTranscriptionHistoryStore.partials['carol-session'] = { speakerSessionId: 'carol-session', message: 'We just', langId: 'en', actorType: 'users', actorId: 'carol' }
			await flushPromises()

			expect(shownRows(wrapper).at(-1)).toContain('We just')
			expect(vi.mocked(groupLiveTranscriptionHistory).mock.calls.map(([entries]) => entries.length)).toEqual([0])
		})

		it('shows a text that may still change of a speaker without final text', () => {
			liveTranscriptionHistoryStore.partials = {
				'alice-session-2': { speakerSessionId: 'alice-session-2', message: 'Ask not', langId: 'en', actorType: 'users', actorId: 'alice' },
			}

			const wrapper = mountHistory(true)

			expect(shownRows(wrapper).at(-1)).toBe('Alice Ask not')
		})

		it('sets the direction and the language of the texts', () => {
			liveTranscriptionHistoryStore.entries = [
				{ seq: 1, type: 'final', speakerSessionId: 'alice-session', t: (CALL_START + 45) * 1000, message: 'مرحبا', langId: 'ar', actorType: 'users', actorId: 'alice' },
			]

			const wrapper = mountHistory(true)

			expect(wrapper.get('.live-transcription-history__block').attributes('dir')).toBe('rtl')
			expect(wrapper.get('.live-transcription-history__block span[lang]').attributes('lang')).toBe('ar')
		})

		it('shows no time when the start of the call is not known', () => {
			vi.mocked(useStore).mockReturnValue({
				getters: {
					conversation: () => ({ token: TOKEN, callStartTime: 0 }),
					findParticipant: () => null,
				},
			} as ReturnType<typeof useStore>)
			liveTranscriptionHistoryStore.entries = liveTranscriptionHistoryStore.entries.slice(0, 2)

			const wrapper = mountHistory(true)

			expect(shownRows(wrapper)).toEqual(['Unknown user joined', 'Unknown user And'])
		})

		describe('scrolling', () => {
			/**
			 * Mount the history with a list that is higher than what is
			 * visible of it, as the test environment has no layout
			 */
			async function mountScrollableHistory() {
				const wrapper = mountHistory(false)
				Object.defineProperty(HTMLElement.prototype, 'scrollHeight', { configurable: true, get: () => 1000 })
				Object.defineProperty(HTMLElement.prototype, 'clientHeight', { configurable: true, get: () => 400 })
				await wrapper.setProps({ expanded: true })

				return { wrapper, list: wrapper.get('.live-transcription-history__list') }
			}

			/**
			 * @param seq position of the text to add
			 */
			async function addText(seq: number) {
				liveTranscriptionHistoryStore.entries.push({ seq, type: 'final', speakerSessionId: 'alice-session', t: (CALL_START + 4000) * 1000, message: 'More', langId: 'en', actorType: 'users', actorId: 'alice' })
				await flushPromises()
			}

			afterEach(() => {
				// @ts-expect-error the properties were only added for the test
				delete HTMLElement.prototype.scrollHeight
				// @ts-expect-error the properties were only added for the test
				delete HTMLElement.prototype.clientHeight
			})

			it('opens at the end', async () => {
				const { wrapper, list } = await mountScrollableHistory()

				expect(list.element.scrollTop).toBe(1000)
				expect(wrapper.find('.live-transcription-history__jump').exists()).toBe(false)
			})

			it('stays at the end when a text is added', async () => {
				const { wrapper, list } = await mountScrollableHistory()
				list.element.scrollTop = 600
				await list.trigger('scroll')

				await addText(7)

				expect(list.element.scrollTop).toBe(1000)
				expect(wrapper.find('.live-transcription-history__jump').exists()).toBe(false)
			})

			it('stays where it was scrolled to and counts the added texts', async () => {
				const { wrapper, list } = await mountScrollableHistory()
				list.element.scrollTop = 100
				await list.trigger('scroll')

				expect(wrapper.get('.live-transcription-history__jump').text()).toBe('Follow latest')

				await addText(7)
				await addText(8)

				expect(list.element.scrollTop).toBe(100)
				expect(wrapper.get('.live-transcription-history__jump').text()).toBe('Follow latest (2 new)')
			})

			it('goes back to the end when asked to', async () => {
				const { wrapper, list } = await mountScrollableHistory()
				list.element.scrollTop = 100
				await list.trigger('scroll')
				await addText(7)

				const focus = vi.spyOn(list.element as HTMLElement, 'focus')
				await wrapper.get('.live-transcription-history__jump').trigger('click')

				expect(focus).toHaveBeenCalled()
				expect(list.element.scrollTop).toBe(1000)
				expect(wrapper.find('.live-transcription-history__jump').exists()).toBe(false)

				await addText(8)

				expect(wrapper.find('.live-transcription-history__jump').exists()).toBe(false)
			})

			it('follows again after being scrolled back to the end', async () => {
				const { wrapper, list } = await mountScrollableHistory()
				list.element.scrollTop = 100
				await list.trigger('scroll')
				await addText(7)

				list.element.scrollTop = 595
				await list.trigger('scroll')

				expect(wrapper.find('.live-transcription-history__jump').exists()).toBe(false)
			})

			it('opens at the end again after it was closed', async () => {
				const { wrapper, list } = await mountScrollableHistory()
				list.element.scrollTop = 100
				await list.trigger('scroll')

				await wrapper.setProps({ expanded: false })
				await wrapper.setProps({ expanded: true })

				expect(wrapper.get('.live-transcription-history__list').element.scrollTop).toBe(1000)
				expect(wrapper.find('.live-transcription-history__jump').exists()).toBe(false)
			})
		})

		it('tells that there is no transcription yet', () => {
			liveTranscriptionHistoryStore.entries = []

			const wrapper = mountHistory(true)

			expect(wrapper.get('.live-transcription-history__empty').text()).toBe('No transcription yet')
		})

		it('tells that the transcription is being loaded', () => {
			liveTranscriptionHistoryStore.entries = []
			liveTranscriptionHistoryStore.isReading = true

			const wrapper = mountHistory(true)

			expect(wrapper.get('.live-transcription-history__empty').text()).toBe('Loading transcription …')
		})
	})
})
