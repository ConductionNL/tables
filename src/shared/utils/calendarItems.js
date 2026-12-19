/**
 * SPDX-FileCopyrightText: 2026 Nextcloud GmbH and Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
import axios from '@nextcloud/axios'
import { generateOcsUrl } from '@nextcloud/router'

const itemsByUid = new Map()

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
 * @return {Promise<object[]>}
 */
export async function searchCalendarItems(search) {
	const url = generateOcsUrl('/apps/tables/api/2/calendar-items')
	const response = await axios.get(url, { params: { search, limit: 20 } })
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
