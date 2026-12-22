/*!
 * SPDX-FileCopyrightText: 2026 Nextcloud GmbH and Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

import type { Participant } from '../../../types/index.ts'

import { enableAutoUnmount, flushPromises, mount } from '@vue/test-utils'
import { createPinia, setActivePinia } from 'pinia'
import { afterEach, beforeAll, beforeEach, describe, expect, test, vi } from 'vitest'
import { defineComponent, h } from 'vue'
import NcCounterBubble from '@nextcloud/vue/components/NcCounterBubble'
import ParticipantsListVirtual from './ParticipantsListVirtual.vue'
import { ATTENDEE, PARTICIPANT } from '../../../constants.ts'
import { useParticipantActivityStore } from '../../../stores/participantActivity.ts'

// A participant in a call always has IN_CALL, together with the flags of the media
const IN_CALL = PARTICIPANT.CALL_FLAG.IN_CALL | PARTICIPANT.CALL_FLAG.WITH_AUDIO | PARTICIPANT.CALL_FLAG.WITH_VIDEO
const NOT_IN_CALL = PARTICIPANT.CALL_FLAG.DISCONNECTED

const ParticipantItemStub = defineComponent({
	name: 'ParticipantItem',
	props: {
		participant: { type: Object, required: true },
	},
	setup(props) {
		return () => h('li', { class: 'participant-stub' }, h('a', { href: '#' }, props.participant.displayName))
	},
})

enableAutoUnmount(afterEach)

describe('ParticipantsListVirtual.vue', () => {
	const OWN_TITLE = '.participants-rows .participants-section a'
	const ALL_ROWS = ['Raised hands 2', 'alice', 'admin', 'In this call 1', 'bob', 'Others 1', 'carol']

	let lastAttendeeId = 0

	beforeAll(() => {
		// jsdom has no `inert` property, so Vue would render inert="false".
		// Reflect the property to the attribute, as browsers do
		Object.defineProperty(HTMLElement.prototype, 'inert', {
			configurable: true,
			get() {
				return this.hasAttribute('inert')
			},
			set(value: boolean) {
				this.toggleAttribute('inert', value)
			},
		})
	})

	beforeEach(() => {
		setActivePinia(createPinia())
	})

	/**
	 * @param name - display name, also used for the session id
	 * @param inCall - call flag of the participant
	 */
	function createParticipant(name: string, inCall: number): Participant {
		return {
			attendeeId: ++lastAttendeeId,
			displayName: name,
			inCall,
			sessionIds: [`session-${name}`],
		} as Participant
	}

	/**
	 * @param prefix - display names are the prefix and a number from 0
	 * @param length - number of participants
	 * @param inCall - call flag of the participants
	 */
	function createParticipants(prefix: string, length: number, inCall: number): Participant[] {
		return Array.from({ length }, (_, i) => createParticipant(`${prefix}${i}`, inCall))
	}

	/**
	 * @param participants - participants to render
	 * @param showSections - whether to split the participants into sections
	 */
	async function mountList(participants: Participant[], showSections = true) {
		const wrapper = mount(ParticipantsListVirtual, {
			props: { participants, showSections },
			// Only elements in the document can get focus
			attachTo: document.body,
			global: { stubs: { ParticipantItem: ParticipantItemStub } },
		})
		await flushPromises()
		return wrapper
	}

	type ListWrapper = Awaited<ReturnType<typeof mountList>>

	/**
	 * Mount a call where alice and admin raised their hands, bob is in the call and carol is not.
	 * Rows from the top of the list in px: "Raised hands" 0, alice 44, admin 96,
	 * "In this call" 148, bob 192, "Others" 244, carol 288.
	 */
	async function mountCall() {
		const wrapper = await mountList([
			createParticipant('alice', IN_CALL),
			createParticipant('admin', IN_CALL),
			createParticipant('bob', IN_CALL),
			createParticipant('carol', NOT_IN_CALL),
		])
		await raiseHand('alice')
		await raiseHand('admin')
		return wrapper
	}

	/**
	 * Rendered rows in order: "<section name> <count>" for a section title (only the name when it has no counter),
	 * the display name for a participant.
	 *
	 * @param wrapper - the mounted list
	 */
	function renderedRows(wrapper: ListWrapper) {
		return wrapper.findAll('.participants-section:not(.participants-sticky__header), .participant-stub')
			.map((row) => {
				if (!row.classes('participants-section')) {
					return row.text()
				}
				const counter = row.findComponent(NcCounterBubble)
				return counter.exists() ? `${row.find('a').text()} ${counter.text()}` : row.find('a').text()
			})
	}

	/**
	 * Screen reader descriptions of the rendered section titles, without the sticky copy.
	 *
	 * @param wrapper - the mounted list
	 */
	function sectionDescriptions(wrapper: ListWrapper) {
		return wrapper.findAll(OWN_TITLE).map((link) => link.attributes('aria-description'))
	}

	/**
	 * Set the scroll position by hand, because jsdom has no layout.
	 *
	 * @param wrapper - the mounted list
	 * @param top - scroll position in px
	 */
	async function scrollList(wrapper: ListWrapper, top: number) {
		Object.defineProperty(wrapper.element, 'scrollTop', { value: top, configurable: true, writable: true })
		await wrapper.trigger('scroll')
	}

	/**
	 * Make scrollTo change the scroll position, because jsdom does not implement it.
	 *
	 * @param wrapper - the mounted list
	 */
	function mockScrollTo(wrapper: ListWrapper) {
		wrapper.element.scrollTo = vi.fn(({ top }: ScrollToOptions) => {
			Object.defineProperty(wrapper.element, 'scrollTop', { value: top, configurable: true, writable: true })
		})
	}

	/**
	 * @param name - display name of the participant
	 */
	async function raiseHand(name: string) {
		useParticipantActivityStore().setParticipantHandRaised({
			sessionId: `session-${name}`,
			raisedHand: { state: true, timestamp: Date.now() },
		})
		await flushPromises()
	}

	test('shows section titles only when showSections is true and somebody is in the call', async () => {
		const wrapper = await mountList([
			createParticipant('alice', IN_CALL),
			createParticipant('bob', NOT_IN_CALL),
		], false)
		expect(renderedRows(wrapper)).toEqual(['alice', 'bob'])

		await wrapper.setProps({ showSections: true })
		expect(renderedRows(wrapper)).toEqual(['In this call 1', 'alice', 'Others 1', 'bob'])

		await wrapper.setProps({ participants: [createParticipant('alice', NOT_IN_CALL), createParticipant('bob', NOT_IN_CALL)] })
		expect(renderedRows(wrapper)).toEqual(['alice', 'bob'])
	})

	test('splits the participants into sections by call state and raised hand, with a count on every section title', async () => {
		const wrapper = await mountList([
			createParticipant('alice', IN_CALL),
			createParticipant('admin', IN_CALL),
			createParticipant('bob', IN_CALL),
			createParticipant('carol', NOT_IN_CALL),
		])

		// The empty "Raised hands" section is not rendered
		expect(renderedRows(wrapper)).toEqual(['In this call 3', 'alice', 'admin', 'bob', 'Others 1', 'carol'])
		expect(sectionDescriptions(wrapper)).toEqual(['Participants (3)', 'Participants (1)'])

		await raiseHand('alice')
		expect(renderedRows(wrapper)).toEqual(['Raised hands 1', 'alice', 'In this call 2', 'admin', 'bob', 'Others 1', 'carol'])
		expect(sectionDescriptions(wrapper)).toEqual(['Participants (1)', 'Participants (2)', 'Participants (1)'])

		await raiseHand('admin')
		expect(renderedRows(wrapper)).toEqual(ALL_ROWS)
		expect(sectionDescriptions(wrapper)).toEqual(['Participants (2)', 'Participants (1)', 'Participants (1)'])

		// A raised hand can stay in the store after the participant left the call
		await raiseHand('carol')
		expect(renderedRows(wrapper)).toEqual(ALL_ROWS)
	})

	test('does not count groups, and shows no count for a section with only groups', async () => {
		const alice = createParticipant('alice', IN_CALL)
		const bob = createParticipant('bob', NOT_IN_CALL)
		const group = { ...createParticipant('design', NOT_IN_CALL), actorType: ATTENDEE.ACTOR_TYPE.GROUPS } as Participant
		const wrapper = await mountList([alice, bob, group])

		expect(renderedRows(wrapper)).toEqual(['In this call 1', 'alice', 'Others 1', 'bob', 'design'])

		await wrapper.setProps({ participants: [alice, { ...bob, inCall: IN_CALL }, group] })

		expect(renderedRows(wrapper)).toEqual(['In this call 2', 'alice', 'bob', 'Others', 'design'])
		expect(sectionDescriptions(wrapper)).toEqual(['Participants (2)', undefined])
	})

	test('keeps focus on a section title when its count changes', async () => {
		const wrapper = await mountCall()
		const link = wrapper.find<HTMLElement>(OWN_TITLE)
		link.element.focus()

		await raiseHand('bob')

		expect(renderedRows(wrapper)).toEqual(['Raised hands 3', 'alice', 'admin', 'bob', 'Others 1', 'carol'])
		expect(document.activeElement).toBe(link.element)
	})

	describe('sticky section title', () => {
		const STICKY = '.participants-sticky__header'

		/**
		 * Focus an element and press Tab on it.
		 *
		 * @param target - element to press the key on
		 * @param modifiers - modifier keys held with Tab
		 */
		async function pressTab(target: HTMLElement, modifiers: KeyboardEventInit = {}) {
			target.focus()
			const event = new KeyboardEvent('keydown', { key: 'Tab', bubbles: true, cancelable: true, ...modifiers })
			target.dispatchEvent(event)
			await flushPromises()
			return event
		}

		test('is hidden at the top, then shows the section under the top edge until the next section title pushes it out, and makes the own title row inert', async () => {
			const wrapper = await mountCall()
			const inertRows = () => wrapper.findAll('.participants-rows > [inert]')
				.map((row) => row.classes('participants-section') ? row.find('a').text() : row.text())
			expect(wrapper.find(STICKY).exists()).toBe(false)
			expect(inertRows()).toEqual([])

			await scrollList(wrapper, 50)
			expect(wrapper.find(`${STICKY} a`).text()).toBe('Raised hands')
			expect(wrapper.find(STICKY).attributes('style')).toContain('translateY(0px)')
			expect(inertRows()).toEqual(['Raised hands'])

			// "In this call" is 148 - 120 = 28px below the top edge, 16px closer than the sticky title height
			await scrollList(wrapper, 120)
			expect(wrapper.find(`${STICKY} a`).text()).toBe('Raised hands')
			expect(wrapper.find(STICKY).attributes('style')).toContain('translateY(-16px)')

			await scrollList(wrapper, 150)
			expect(wrapper.find(`${STICKY} a`).text()).toBe('In this call')
			expect(inertRows()).toEqual(['In this call'])
		})

		test('takes focus over from the title it replaces and gives it back at the top, but not from a title that is still in view', async () => {
			const wrapper = await mountCall()
			const [raisedHands, inCall] = wrapper.findAll<HTMLElement>(OWN_TITLE).map((link) => link.element)

			inCall.focus()
			await scrollList(wrapper, 50)
			await flushPromises()
			expect(document.activeElement).toBe(inCall)

			await scrollList(wrapper, 150)
			await flushPromises()
			expect(document.activeElement).toBe(wrapper.find(`${STICKY} a`).element)
			expect(document.activeElement?.textContent).toContain('In this call')

			await scrollList(wrapper, 50)
			await flushPromises()
			expect(document.activeElement).toBe(wrapper.find(`${STICKY} a`).element)
			expect(document.activeElement?.textContent).toContain('Raised hands')

			await scrollList(wrapper, 0)
			await flushPromises()
			expect(document.activeElement).toBe(raisedHands)
		})

		test('hides the participants of a collapsed section, places the next titles by its title height only, and shows them again when expanded', async () => {
			const wrapper = await mountCall()
			// Rows from the top in px: "Raised hands" 0, "In this call" 44, bob 88, "Others" 140, carol 184
			await wrapper.find(OWN_TITLE).trigger('click')
			expect(renderedRows(wrapper)).toEqual(['Raised hands 2', 'In this call 1', 'bob', 'Others 1', 'carol'])

			// "Others" is 140 - 120 = 20px below the top edge, 24px closer than the sticky title height
			await scrollList(wrapper, 120)
			expect(wrapper.find(`${STICKY} a`).text()).toBe('In this call')
			expect(wrapper.find(STICKY).attributes('style')).toContain('translateY(-24px)')

			await scrollList(wrapper, 150)
			expect(wrapper.find(`${STICKY} a`).text()).toBe('Others')

			await wrapper.find(OWN_TITLE).trigger('click')
			expect(renderedRows(wrapper)).toEqual(ALL_ROWS)
		})

		test.each([
			['Tab', {}],
			['Option+Tab, as Safari needs to reach links,', { altKey: true }],
		])('moves focus with %s from its last control to the first participant of its section, also when that row was not rendered', async (_, modifiers) => {
			const wrapper = await mountList(createParticipants('user', 40, IN_CALL))
			mockScrollTo(wrapper)
			await scrollList(wrapper, 1500)
			expect(renderedRows(wrapper)).not.toContain('user0')
			const link = wrapper.find<HTMLElement>(`${STICKY} a`).element
			const button = wrapper.find<HTMLElement>(`${STICKY} button`).element

			// Tab between the controls of the title and Shift+Tab back out of it stay with the browser
			expect((await pressTab(link)).defaultPrevented).toBe(false)
			expect((await pressTab(button, { shiftKey: true })).defaultPrevented).toBe(false)
			expect(document.activeElement).toBe(button)

			const event = await pressTab(button, modifiers)

			expect(event.defaultPrevented).toBe(true)
			expect(document.activeElement?.textContent).toBe('user0')
		})

		test('collapses its section, scrolls back to the own section title and moves focus there, also after a collapsed section and when the first rows are not rendered', async () => {
			const wrapper = await mountList([
				...createParticipants('hand', 2, IN_CALL),
				...createParticipants('user', 25, IN_CALL),
				...createParticipants('guest', 2, NOT_IN_CALL),
			])
			await raiseHand('hand0')
			await raiseHand('hand1')
			mockScrollTo(wrapper)
			// Rows from the top in px: "Raised hands" 0, "In this call" 44, user0 88, ..., user24 1336,
			// "Others" 88 + 25 * 52 = 1388, guest0 1432, guest1 1484
			await wrapper.find(OWN_TITLE).trigger('click')
			await scrollList(wrapper, 1400)
			expect(wrapper.find(`${STICKY} a`).text()).toBe('Others')

			await wrapper.find(`${STICKY} a`).trigger('click')
			await flushPromises()

			expect(wrapper.element.scrollTop).toBe(1388)
			// 10 rows are rendered above the top edge
			expect(renderedRows(wrapper)).toEqual([...Array.from({ length: 10 }, (_, i) => `user${i + 15}`), 'Others 2'])
			expect(wrapper.find(`${STICKY} a`).text()).toBe('In this call')
			expect(wrapper.find(`${STICKY} a`).attributes('aria-expanded')).toBe('true')
			expect(document.activeElement).toBe(wrapper.findAll(OWN_TITLE).at(-1)?.element)
		})
	})
})
