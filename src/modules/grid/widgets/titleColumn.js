/*!
 * SPDX-FileCopyrightText: 2026 Nextcloud GmbH and Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

// Columns whose value says what a row is about, best first.
const TITLE_KINDS = [
	column => column.type === 'text' && (column.subtype === 'line' || !column.subtype),
	column => column.type === 'text' && column.subtype !== 'link' && column.subtype !== 'rich',
	column => !['selection', 'file', 'usergroup', 'datetime', 'number', 'json'].includes(column.type),
]

/**
 * The column that names a row when a widget names none: the first one-line text column, else
 * another text column, else a column that is not a status, a file, a person, a date or a number,
 * else the first column. A status as title makes every card read "Open" or "Closed".
 *
 * @param {Array<{type: string, subtype: string}>} columns the columns of the source, in order
 * @return {object|null} the column, or null when there are none
 */
export function defaultTitleColumn(columns) {
	for (const kind of TITLE_KINDS) {
		const column = (columns ?? []).find(kind)
		if (column) {
			return column
		}
	}
	return columns?.[0] ?? null
}

/**
 * The first few columns of a list without chosen columns, with the column that names a row in
 * front, so the first cell of a row says which row it is.
 *
 * @param {Array} columns the columns of the source, in order
 * @param {number} count how many columns to show
 * @return {Array} the columns to show
 */
export function defaultColumns(columns, count) {
	const title = defaultTitleColumn(columns)
	if (!title) {
		return []
	}
	return [title, ...columns.filter(column => column !== title)].slice(0, count)
}
