/*!
 * SPDX-FileCopyrightText: 2026 Nextcloud GmbH and Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

import { expect, test } from 'vitest'
import { PARTICIPANT } from '../../constants.ts'
import { PARTICIPANT_FILTERS } from '../participants.ts'

const { DEFAULT, CUSTOM, CHAT, LOBBY_IGNORE, MAX_DEFAULT } = PARTICIPANT.PERMISSIONS

test.each([
	['custom', { attendeePermissions: CUSTOM | CHAT }, { attendeePermissions: DEFAULT }],
	['none', { permissions: CUSTOM }, { permissions: CUSTOM | CHAT }],
	['lobby', { permissions: MAX_DEFAULT }, { permissions: MAX_DEFAULT ^ LOBBY_IGNORE }],
])('PARTICIPANT_FILTERS.%s matches only the participants it is meant for', (filter, matching, other) => {
	expect(PARTICIPANT_FILTERS[filter](matching)).toBe(true)
	expect(PARTICIPANT_FILTERS[filter](other)).toBe(false)
})
