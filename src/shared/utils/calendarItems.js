/*!
 * SPDX-FileCopyrightText: 2026 Nextcloud GmbH and Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

import axios from '@nextcloud/axios'
import { generateOcsUrl } from '@nextcloud/router'

const itemsByUid = new Map()

export const CALENDAR_KINDS = ['event', 'task']

/**
 * The kinds of item a calendar item column accepts; both when the column does not say.
 *
 * @param {object} column column with customSettings
 * @return {string[]}
 */
export function acceptedCalendarKinds(column) {
	const kinds = column?.customSettings?.calendarKinds
	if (!Array.isArray(kinds) || kinds.length === 0) {
		return [...CALENDAR_KINDS]
	}
	return CALENDAR_KINDS.filter(kind => kinds.includes(kind))
}

/**
 * The calendar item with this UID as the current user sees it, fetched once per page load.
 *
 * @param {string} uid iCalendar UID
 * @return {Promise<object>} the item, with available false when the user cannot see it
 */
export function fetchCalendarItem(uid) {
	if (!itemsByUid.has(uid)) {
		const url = generateOcsUrl('/apps/tables/api/2/calendar-items/item')
		itemsByUid.set(uid, axios.get(url, { params: { uid } })
			.then(response => response.data.ocs.data)
			.catch(() => ({ uid, available: false })))
	}
	return itemsByUid.get(uid)
}

/**
 * Events and tasks in the current user's calendars whose title contains the term.
 *
 * @param {string} search text to look for
 * @param {string[]} kinds the kinds of item to return
 * @return {Promise<object[]>}
 */
export async function searchCalendarItems(search, kinds = CALENDAR_KINDS) {
	const url = generateOcsUrl('/apps/tables/api/2/calendar-items')
	const response = await axios.get(url, { params: { search, limit: 20, kinds: kinds.join(',') } })
	const items = response.data.ocs.data
	items.forEach(item => itemsByUid.set(item.uid, Promise.resolve(item)))
	return items
}

/**
 * A short human readable time of an item.
 *
 * @param {object} item calendar item
 * @return {string}
 */
export function formatCalendarItemTime(item) {
	if (!item?.start) {
		return ''
	}
	return new Date(item.start).toLocaleString(undefined, { dateStyle: 'medium', timeStyle: 'short' })
}
