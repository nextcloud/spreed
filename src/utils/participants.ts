/*!
 * SPDX-FileCopyrightText: 2026 Nextcloud GmbH and Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

import type { Participant } from '../types/index.ts'

import { ATTENDEE, PARTICIPANT } from '../constants.ts'

export const MODERATOR_TYPES: number[] = [PARTICIPANT.TYPE.OWNER, PARTICIPANT.TYPE.MODERATOR, PARTICIPANT.TYPE.GUEST_MODERATOR]

// Options to filter the participants of a conversation by their permissions
export const PARTICIPANT_FILTERS: Record<string, (participant: Pick<Participant, 'attendeePermissions' | 'permissions' | 'participantType'>) => boolean> = {
	CUSTOM: (participant) => participant.attendeePermissions !== PARTICIPANT.PERMISSIONS.DEFAULT,
	NONE: (participant) => (participant.permissions & ~PARTICIPANT.PERMISSIONS.CUSTOM) === 0,
	LOBBY: (participant) => !MODERATOR_TYPES.includes(participant.participantType)
		&& (participant.permissions & PARTICIPANT.PERMISSIONS.LOBBY_IGNORE) !== 0,
}

/**
 * Whether a participant is counted as an individual (not a group, team, bot or bridge)
 *
 * @param participant participant to check
 */
export function isCountedParticipant(participant: Pick<Participant, 'actorType'>): boolean {
	return participant.actorType !== ATTENDEE.ACTOR_TYPE.GROUPS
		&& participant.actorType !== ATTENDEE.ACTOR_TYPE.CIRCLES
		&& participant.actorType !== ATTENDEE.ACTOR_TYPE.TEAMS
		&& participant.actorType !== ATTENDEE.ACTOR_TYPE.BOTS
		&& participant.actorType !== ATTENDEE.ACTOR_TYPE.BRIDGED
}
