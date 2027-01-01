/*!
 * SPDX-FileCopyrightText: 2026 Nextcloud GmbH and Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

/**
 * The line above the list that says how many rows there are and how many are shown.
 *
 * @param {number} total the rows the listing found, over every page
 * @param {number} shown the rows on the page now
 * @return {{total: number, shown: number, partial: boolean}} the figures; partial when the page holds fewer rows than found
 */
export function rowCount(total, shown) {
	const safeTotal = Number.isInteger(total) && total >= 0 ? total : shown
	return { total: safeTotal, shown, partial: shown < safeTotal }
}
