/*!
 * SPDX-FileCopyrightText: 2026 Nextcloud GmbH and Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

/**
 * A stat value as its number column shows values: its prefix, its decimals and its suffix.
 * Without a format (a count, or a column that is not a number) it shows at most two decimals.
 *
 * @param {number|null|undefined} value the computed value
 * @param {{prefix: string, suffix: string, decimals: number|null}|null} format the column's number format
 * @param {string|undefined} locale the locale to group digits for, the browser's when not given
 * @return {string} the value as text, a dash when there is none
 */
export function formatStatValue(value, format = null, locale = undefined) {
	if (value === null || value === undefined || value === '' || Number.isNaN(Number(value))) {
		return '–'
	}
	const decimals = Number.isInteger(format?.decimals) && format.decimals >= 0 ? format.decimals : null
	const options = decimals === null
		? { maximumFractionDigits: 2 }
		: { minimumFractionDigits: decimals, maximumFractionDigits: decimals }
	const number = Number(value).toLocaleString(locale, options)
	return (format?.prefix ?? '') + number + (format?.suffix ?? '')
}
