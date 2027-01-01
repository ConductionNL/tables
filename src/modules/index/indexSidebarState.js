/*!
 * SPDX-FileCopyrightText: 2026 Nextcloud GmbH and Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

/**
 * The columns a list shows after one column is switched on or off. The last shown column
 * stays on, and the shown columns keep the order of the table.
 *
 * @param {Array<string>} order the keys of every column, in the table's order
 * @param {Array<string>} shown the keys shown now
 * @param {string} key the key that was toggled
 * @return {Array<string>} the keys to show
 */
export function toggleColumn(order, shown, key) {
	const next = shown.includes(key) ? shown.filter(entry => entry !== key) : [...shown, key]
	if (next.length === 0) {
		return shown
	}
	return order.filter(entry => next.includes(entry))
}

/**
 * The search term to send: trimmed, and nothing for an empty one so the listing stays unfiltered.
 *
 * @param {string} term what the reader typed
 * @return {string|null} the term, null for none
 */
export function searchTerm(term) {
	const trimmed = (term ?? '').trim()
	return trimmed === '' ? null : trimmed
}
