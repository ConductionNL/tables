/*!
 * SPDX-FileCopyrightText: 2027 Nextcloud GmbH and Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

/**
 * The UID a calendar item or contact cell names: the value itself, or the `uid` of the item
 * as the cell reads it.
 *
 * @param {string|object|null} value the cell value
 * @return {string} the UID, empty when there is none
 */
export function uidOf(value) {
	if (value !== null && typeof value === 'object') {
		return typeof value.uid === 'string' ? value.uid : ''
	}
	return typeof value === 'string' ? value : ''
}

/**
 * Compares two contact cells by the name the reader sees, then by UID. A contact the
 * reader cannot see sorts by its UID.
 *
 * @param {string|object|null} a a cell value
 * @param {string|object|null} b a cell value
 * @return {number} negative, zero or positive
 */
export function compareContacts(a, b) {
	const name = value => (value && typeof value === 'object' && value.available !== false ? value.displayName : '') || ''
	return name(a).localeCompare(name(b)) || uidOf(a).localeCompare(uidOf(b))
}

/**
 * Compares two calendar item cells by start, then by title, then by UID. An item without
 * a start sorts after the items with one.
 *
 * @param {string|object|null} a a cell value
 * @param {string|object|null} b a cell value
 * @return {number} negative, zero or positive
 */
export function compareCalendarItems(a, b) {
	const field = (value, key) => (value && typeof value === 'object' && value.available !== false ? value[key] : null) || ''
	const startA = field(a, 'start')
	const startB = field(b, 'start')
	if (startA !== startB) {
		if (startA === '' || startB === '') {
			return startA === '' ? 1 : -1
		}
		return Date.parse(startA) - Date.parse(startB) || startA.localeCompare(startB)
	}
	return field(a, 'title').localeCompare(field(b, 'title')) || uidOf(a).localeCompare(uidOf(b))
}
