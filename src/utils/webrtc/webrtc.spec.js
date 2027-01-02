/*!
 * SPDX-FileCopyrightText: 2026 Nextcloud GmbH and Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

import { afterEach, beforeEach, describe, expect, test, vi } from 'vitest'
import { CallParticipantCollection } from './models/CallParticipantCollection.js'
import { LocalCallParticipantModel } from './models/LocalCallParticipantModel.js'

vi.mock('../sounds.js', () => ({
	Sounds: {
		playJoin: vi.fn(),
		playLeave: vi.fn(),
	},
}))

vi.mock('./simplewebrtc/simplewebrtc.js', () => ({
	default: class FakeSimpleWebRTC {
		constructor(options) {
			this.connection = options.connection
			this.webrtc = {
				localStreams: [],
				peers: [],
				getPeers: () => [],
				createPeer: () => ({ start() {}, end() {} }),
				on() {},
				off() {},
				isAudioEnabled: () => true,
				isSpeaking: () => false,
				isVideoEnabled: () => false,
				leaveCall() {},
				disconnect() {},
			}
			this.on = () => {}
			this.off = () => {}
			this.joinCall = () => {}
			this.leaveCall = () => {}
			this.disconnect = () => {}
			this.sendDirectlyToAll = () => {}
			this.sendToAll = () => {}
			this.getLocalScreen = () => null
		}
	},
}))

const CALL_FLAGS = {
	IN_CALL: 1,
	WITH_AUDIO: 2,
}

function createSignaling() {
	const listeners = new Map()

	return {
		settings: {
			turnservers: [],
		},
		on(event, callback) {
			if (!listeners.has(event)) {
				listeners.set(event, [])
			}
			listeners.get(event).push(callback)
		},
		emit(event, ...args) {
			(listeners.get(event) || []).forEach((callback) => callback(...args))
		},
		hasFeature: vi.fn((feature) => feature === 'mcu'),
		getSessionId: () => 'local-session',
		requestOffer: vi.fn(),
	}
}

describe('subscriptions for participants with late streams', () => {
	let signaling
	let callParticipantCollection
	let localCallParticipantModel
	let webRtc

	beforeEach(async () => {
		vi.resetModules()
		vi.clearAllMocks()
		vi.useFakeTimers()

		signaling = createSignaling()
		callParticipantCollection = new CallParticipantCollection()
		localCallParticipantModel = new LocalCallParticipantModel()

		const { initWebRtc } = await import('./webrtc.js')
		initWebRtc(signaling, callParticipantCollection, localCallParticipantModel)

		webRtc = window.OCA.Talk.SimpleWebRTC
		webRtc.webrtc.getPeers = vi.fn(() => [])
		signaling.emit('beforeJoinCall', 'room-token')
	})

	afterEach(() => {
		vi.clearAllMocks()
		vi.useRealTimers()
	})

	test('requests an offer when an existing participant gets streams later', () => {
		const localUser = {
			sessionId: 'local-session',
			inCall: CALL_FLAGS.IN_CALL | CALL_FLAGS.WITH_AUDIO,
		}
		const remoteUser = {
			sessionId: 'remote-session',
			inCall: CALL_FLAGS.IN_CALL,
		}

		signaling.emit('usersChanged', [localUser, remoteUser])

		expect(signaling.requestOffer).not.toHaveBeenCalled()

		const remoteUserWithAudio = {
			...remoteUser,
			inCall: CALL_FLAGS.IN_CALL | CALL_FLAGS.WITH_AUDIO,
		}
		signaling.emit('usersChanged', [localUser, remoteUserWithAudio])

		expect(signaling.requestOffer).toHaveBeenCalledTimes(1)
		expect(signaling.requestOffer).toHaveBeenCalledWith(expect.objectContaining({
			sessionId: 'remote-session',
			inCall: CALL_FLAGS.IN_CALL | CALL_FLAGS.WITH_AUDIO,
		}), 'video')

		signaling.emit('usersChanged', [localUser, remoteUserWithAudio])

		expect(signaling.requestOffer).toHaveBeenCalledTimes(1)

		vi.advanceTimersByTime(10000)

		expect(signaling.requestOffer).toHaveBeenCalledTimes(2)
		expect(signaling.requestOffer).toHaveBeenLastCalledWith(expect.objectContaining({
			sessionId: 'remote-session',
		}), 'video')
	})

	test('does not request an offer for an existing participant that already has a peer', () => {
		const localUser = {
			sessionId: 'local-session',
			inCall: CALL_FLAGS.IN_CALL | CALL_FLAGS.WITH_AUDIO,
		}
		const remoteUser = {
			sessionId: 'remote-session',
			inCall: CALL_FLAGS.IN_CALL,
		}

		signaling.emit('usersChanged', [localUser, remoteUser])

		webRtc.webrtc.getPeers = vi.fn(() => [{}])
		signaling.emit('usersChanged', [localUser, {
			...remoteUser,
			inCall: CALL_FLAGS.IN_CALL | CALL_FLAGS.WITH_AUDIO,
		}])

		expect(signaling.requestOffer).not.toHaveBeenCalled()
	})
})
