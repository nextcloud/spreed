/*!
 * SPDX-FileCopyrightText: 2026 Nextcloud GmbH and Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

import { shallowMount } from '@vue/test-utils'
import { createPinia, setActivePinia } from 'pinia'
import { afterEach, beforeEach, describe, expect, test, vi } from 'vitest'
import LiveTranscriptionRenderer from './LiveTranscriptionRenderer.vue'

/**
 * @param {string} peerId the peer ID of the participant
 */
function createModel(peerId) {
	const handlers = []
	return {
		attributes: { peerId, actorId: peerId, actorType: 'users', userId: peerId, name: peerId },
		on: (event, handler) => handlers.push(handler),
		off: () => {},
		say(message, final = true) {
			handlers.forEach((handler) => handler(this, message, 'en', final))
		},
	}
}

describe('LiveTranscriptionRenderer.vue', () => {
	let wrapper
	let alice
	let bob
	let jane

	const describeRegion = (blocks) => blocks.map((block) => `${block.model.attributes.peerId}: ${block.chunks.map((chunk) => chunk.message).join(' ')}`)
	const floor = () => describeRegion(wrapper.vm.floorBlocks)
	const interjections = () => describeRegion(wrapper.vm.interjectionBlocks)

	beforeEach(() => {
		vi.useFakeTimers()
		setActivePinia(createPinia())

		alice = createModel('alice')
		bob = createModel('bob')
		jane = createModel('jane')

		wrapper = shallowMount(LiveTranscriptionRenderer, {
			props: {
				token: 'theToken',
				callParticipantModels: [alice, bob, jane],
			},
		})
	})

	afterEach(() => {
		wrapper.unmount()
		vi.useRealTimers()
	})

	test('overlapping partials keep updating the block of their speaker', () => {
		alice.say('so that', false)
		vi.advanceTimersByTime(300)
		bob.say('yeah', false)
		vi.advanceTimersByTime(300)
		alice.say('so that was hilarious', true)
		vi.advanceTimersByTime(300)
		bob.say('yeah yeah it was so funny', true)

		expect(floor()).toEqual(['alice: so that was hilarious'])
		expect(interjections()).toEqual(['bob: yeah yeah it was so funny'])
	})

	test('the floor holder continues in the same block after being interrupted', () => {
		alice.say('first sentence')
		vi.advanceTimersByTime(500)
		bob.say('right')
		vi.advanceTimersByTime(500)
		alice.say('second sentence')

		expect(floor()).toEqual(['alice: first sentence second sentence'])
		expect(interjections()).toEqual(['bob: right'])
	})

	test('a short interjection expires after its display time', () => {
		alice.say('long talk', false)
		bob.say('mm-hmm')

		vi.advanceTimersByTime(3900)
		expect(interjections()).toEqual(['bob: mm-hmm'])

		vi.advanceTimersByTime(100)
		expect(interjections()).toEqual([])
		expect(floor()).toEqual(['alice: long talk'])
	})

	test('a long interjection without spaces between words stays longer', () => {
		const sentence = '我觉得我们应该把截止日期往后推因为测试还没有做完而且翻译人员也需要更多的时间'

		alice.say('long talk', false)
		bob.say(sentence)

		// 22 words, so it needs more than the minimum of 4 s to be read
		vi.advanceTimersByTime(6000)
		expect(interjections()).toEqual([`bob: ${sentence}`])

		vi.advanceTimersByTime(600)
		expect(interjections()).toEqual([])
	})

	test('two speakers talking non-stop keep their own regions', () => {
		alice.say('i am talking', false)
		bob.say('one thing', false)

		for (let elapsed = 0; elapsed < 30000; elapsed += 1000) {
			vi.advanceTimersByTime(1000)
			alice.say('i am still talking', false)
			bob.say('one thing though the translations', false)
		}

		expect(floor()).toEqual(['alice: i am still talking'])
		expect(interjections()).toEqual(['bob: one thing though the translations'])
	})

	test('several short final utterances do not take the floor', () => {
		alice.say('i am talking', false)

		for (let elapsed = 0; elapsed < 6000; elapsed += 1000) {
			bob.say('yes')
			vi.advanceTimersByTime(1000)
			alice.say('i am still talking', false)
		}

		expect(floor()).toEqual(['alice: i am still talking'])
		expect(interjections()).toEqual(['bob: yes yes yes yes yes yes'])
	})

	test('the next speaker takes the floor once its holder is silent', () => {
		alice.say('done talking')
		vi.advanceTimersByTime(3000)
		bob.say('my turn')

		expect(floor()).toEqual(['alice: done talking', 'bob: my turn'])
		expect(interjections()).toEqual([])
	})

	test('an interjection is promoted when the floor holder falls silent', () => {
		alice.say('done talking')
		vi.advanceTimersByTime(1000)
		bob.say('but', false)
		vi.advanceTimersByTime(2000)
		bob.say('but what about', false)

		expect(floor()).toEqual(['alice: done talking', 'bob: but what about'])
		expect(interjections()).toEqual([])
	})

	test('a final interjection takes the floor when the floor becomes idle', () => {
		alice.say('done talking')
		vi.advanceTimersByTime(500)
		bob.say('my turn')

		expect(floor()).toEqual(['alice: done talking'])
		expect(interjections()).toEqual(['bob: my turn'])

		vi.advanceTimersByTime(2500)
		expect(floor()).toEqual(['alice: done talking', 'bob: my turn'])
		expect(interjections()).toEqual([])

		// The expired interjection timer does not remove the promoted block.
		vi.advanceTimersByTime(1500)
		expect(floor()).toEqual(['alice: done talking', 'bob: my turn'])
		expect(interjections()).toEqual([])
	})

	test('an interjection older than the floor holder does not take the floor', () => {
		alice.say('talking', false)
		bob.say('mm-hmm')
		vi.advanceTimersByTime(500)
		alice.say('still talking')

		vi.advanceTimersByTime(3100)
		expect(floor()).toEqual(['alice: still talking'])
		expect(interjections()).toEqual(['bob: mm-hmm'])

		vi.advanceTimersByTime(500)
		expect(floor()).toEqual(['alice: still talking'])
		expect(interjections()).toEqual([])
	})

	test('each interjecting speaker gets their own block', () => {
		alice.say('talking', false)
		bob.say('mm-hmm')
		jane.say('wait, which one?')

		expect(interjections()).toEqual(['bob: mm-hmm', 'jane: wait, which one?'])
	})
})
