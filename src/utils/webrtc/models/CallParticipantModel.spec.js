/*!
 * SPDX-FileCopyrightText: 2026 Nextcloud GmbH and Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

import { describe, expect, test, vi } from 'vitest'
import { CallParticipantModel } from './CallParticipantModel.js'

/**
 * Stub of the WebRTC connection with just the methods used by
 * CallParticipantModel. Unlike EmitterMixin, it calls the handlers only with
 * the event data, like the real connection does.
 */
function WebRtcStub() {
	this.handlers = {}
	this.on = (event, handler) => {
		this.handlers[event] = handler
	}
	this.off = () => {}
	this.emit = (event, data) => {
		this.handlers[event]?.(data)
	}
}

describe('CallParticipantModel', () => {
	describe('transcript', () => {
		test('passes the position in the history on', () => {
			const webRtc = new WebRtcStub()
			const callParticipantModel = new CallParticipantModel({ peerId: 'peerId1', webRtc })
			const handler = vi.fn()
			callParticipantModel.on('transcript', handler)

			webRtc.emit('transcript', { id: 'peerId1', message: 'Hello', languageId: 'en', final: true, seq: 23 })

			expect(handler).toHaveBeenCalledWith(callParticipantModel, 'Hello', 'en', true, 23)
		})
	})
})
