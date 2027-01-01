/*!
 * SPDX-FileCopyrightText: 2026 Nextcloud GmbH and Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

import type {
	UnifiedSearchResultEntry,
	UnifiedSearchResultEntryWithRouterLink,
} from '../types/index.ts'

/**
 * Extend a raw unified search entry with a router link to the message
 *
 * @param entry the unified search result entry
 */
export function mapMessageResultEntry(entry: UnifiedSearchResultEntry): UnifiedSearchResultEntryWithRouterLink {
	const threadId = entry.attributes.threadId !== entry.attributes.messageId
		? entry.attributes.threadId
		: undefined

	return {
		...entry,
		to: {
			name: 'conversation',
			hash: `#message_${entry.attributes.messageId}`,
			params: { token: entry.attributes.conversation },
			query: { threadId },
		},
	}
}

/**
 * Add a page of unified search entries to the known message results.
 * Results are paged by offset, so known ones are returned again if a message was sent meanwhile
 *
 * @param knownResults results of the previous pages
 * @param entries entries of the received page
 */
export function appendMessageResults(knownResults: UnifiedSearchResultEntryWithRouterLink[], entries: UnifiedSearchResultEntry[]): UnifiedSearchResultEntryWithRouterLink[] {
	const knownMessageIds = new Set(knownResults.map((entry) => entry.attributes.messageId))
	return knownResults.concat(entries
		.filter((entry) => !knownMessageIds.has(entry.attributes.messageId))
		.map(mapMessageResultEntry))
}
