/*!
 * SPDX-FileCopyrightText: 2026 Nextcloud GmbH and Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

import axios from '@nextcloud/axios'
import { beforeEach, describe, expect, test, vi } from 'vitest'
import { PARTICIPANT } from '../../constants.ts'
import Signaling from '../signaling.js'
import { CallParticipantCollection } from './models/CallParticipantCollection.js'
import { LocalCallParticipantModel } from './models/LocalCallParticipantModel.js'
import { initWebRtc } from './webrtc.js'

const { IN_CALL, WITH_AUDIO, WITH_VIDEO } = PARTICIPANT.CALL_FLAG

const { localMedia, webRtcHandlers } = vi.hoisted(() => ({
	localMedia: { audio: true, video: false },
	webRtcHandlers: {},
}))

vi.mock('@nextcloud/axios', () => ({
	default: { put: vi.fn() },
	isCancel: vi.fn(),
}))

vi.mock('./LocalStateBroadcasterNoMcu.ts', () => ({
	LocalStateBroadcasterNoMcu: class {
		destroy() {}
	},
}))

vi.mock('./simplewebrtc/simplewebrtc.js', () => ({
	default: class {
		constructor() {
			this.webrtc = {
				peers: [],
				localStreams: [],
				on: vi.fn(),
				off: vi.fn(),
				getPeers: () => [],
				hasAudioTrack: () => localMedia.audio,
				hasVideoTrack: () => localMedia.video,
			}
			this.on = (event, handler) => {
				(webRtcHandlers[event] ??= []).push(handler)
			}
			this.off = vi.fn()
		}
	},
}))

describe('call flags', () => {
	const TOKEN = 'XXTOKENXX'

	let signaling
	let pendingUpdates

	/**
	 * Simulates that a local track was added or removed.
	 *
	 * @param {string} kind "audio" or "video"
	 * @param {boolean} available whether there is a track now or not
	 */
	function setLocalTrack(kind, available) {
		localMedia[kind] = available
		const track = { kind }
		webRtcHandlers.localTrackReplaced.forEach((handler) => handler(available ? track : null, available ? null : track))
	}

	/**
	 * Finishes the oldest pending request to update the call flags.
	 */
	async function finishUpdate() {
		pendingUpdates.shift()()
		await new Promise((resolve) => setTimeout(resolve))
	}

	/**
	 * Returns the flags sent to the server, in order.
	 */
	function getSentFlags() {
		return axios.put.mock.calls.map(([, { flags }]) => flags)
	}

	beforeEach(() => {
		localMedia.audio = true
		localMedia.video = false
		Object.keys(webRtcHandlers).forEach((event) => delete webRtcHandlers[event])

		pendingUpdates = []
		axios.put.mockReset()
		axios.put.mockImplementation(() => new Promise((resolve) => {
			pendingUpdates.push(resolve)
		}))

		signaling = new Signaling.Base({ stunservers: [], turnservers: [] })
		signaling.hasFeature = () => false
		signaling.getSessionId = () => 'local-session'

		initWebRtc(signaling, new CallParticipantCollection(), new LocalCallParticipantModel())

		signaling.currentCallToken = TOKEN
		signaling.currentCallFlags = IN_CALL | WITH_AUDIO
		signaling._trigger('beforeJoinCall', [TOKEN])
	})

	test('restores the flags if the audio track is added again before the update finishes', async () => {
		setLocalTrack('audio', false)
		setLocalTrack('audio', true)

		expect(getSentFlags()).toEqual([IN_CALL])

		await finishUpdate()

		expect(getSentFlags()).toEqual([IN_CALL, IN_CALL | WITH_AUDIO])

		await finishUpdate()

		expect(getSentFlags()).toHaveLength(2)
		expect(signaling.getCurrentCallFlags()).toBe(IN_CALL | WITH_AUDIO)
	})

	test('restores the flags if the video track is added again before the update finishes', async () => {
		localMedia.video = true
		signaling.currentCallFlags = IN_CALL | WITH_AUDIO | WITH_VIDEO

		setLocalTrack('video', false)
		setLocalTrack('video', true)
		await finishUpdate()

		expect(getSentFlags()).toEqual([IN_CALL | WITH_AUDIO, IN_CALL | WITH_AUDIO | WITH_VIDEO])
	})

	test('does not send another update if the flags match the local media', async () => {
		setLocalTrack('audio', false)
		await finishUpdate()

		expect(getSentFlags()).toEqual([IN_CALL])
		expect(signaling.getCurrentCallFlags()).toBe(IN_CALL)
	})

	test('does not send another update if the call was left before the update finishes', async () => {
		setLocalTrack('audio', false)
		setLocalTrack('audio', true)
		signaling._trigger('beforeLeaveCall', [TOKEN])
		await finishUpdate()

		expect(getSentFlags()).toEqual([IN_CALL])
	})
})
