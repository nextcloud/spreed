/*!
 * SPDX-FileCopyrightText: 2026 Nextcloud GmbH and Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

import { describe, expect, test } from 'vitest'
import { PARTICIPANT } from '../../constants.ts'
import { PARTICIPANT_FILTERS } from '../participants.ts'

const { DEFAULT, CUSTOM, CHAT, LOBBY_IGNORE, MAX_DEFAULT } = PARTICIPANT.PERMISSIONS

describe('PARTICIPANT_FILTERS', () => {
	test.each([
		['CUSTOM', { attendeePermissions: CUSTOM | CHAT }, { attendeePermissions: DEFAULT }],
		['NONE', { permissions: CUSTOM }, { permissions: CUSTOM | CHAT }],
		['LOBBY', { participantType: PARTICIPANT.TYPE.USER, permissions: MAX_DEFAULT }, { participantType: PARTICIPANT.TYPE.USER, permissions: MAX_DEFAULT ^ LOBBY_IGNORE }],
	])('%s matches only the participants it is meant for', (filter, matching, other) => {
		expect(PARTICIPANT_FILTERS[filter](matching)).toBe(true)
		expect(PARTICIPANT_FILTERS[filter](other)).toBe(false)
	})

	test.each([
		PARTICIPANT.TYPE.OWNER,
		PARTICIPANT.TYPE.MODERATOR,
		PARTICIPANT.TYPE.GUEST_MODERATOR,
	])('excludes moderator role %i from the bypass lobby filter', (participantType) => {
		expect(PARTICIPANT_FILTERS.LOBBY({ participantType, permissions: MAX_DEFAULT })).toBe(false)
	})
})
