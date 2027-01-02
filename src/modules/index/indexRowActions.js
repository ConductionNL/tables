/*!
 * SPDX-FileCopyrightText: 2026 Nextcloud GmbH and Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

import { cellText } from './indexCells.js'

/**
 * The actions of one row in the menu of the row and on right click. An action that
 * navigates carries a route location so the menu draws a real link.
 *
 * @param {object} context the application the page belongs to
 * @param {object} page the index page
 * @param {object} row the row in the object shape
 * @return {Array<{id: string, to: object}>} the actions, empty for a row without an id
 */
export function rowActions(context, page, row) {
	const rowId = row?.['@self']?.id
	if (!rowId || !context?.id || !page?.id) {
		return []
	}
	return [
		{
			id: 'open',
			to: { name: 'contextPageRow', params: { contextId: context.id, pageId: page.id, rowId } },
		},
	]
}

/**
 * Whether a key press on a focused row asks for its menu: the context menu key, or Shift+F10.
 *
 * @param {{key: string, shiftKey: boolean}} event the key event
 * @return {boolean} true when the menu should open
 */
export function opensRowMenu(event) {
	return event.key === 'ContextMenu' || (event.shiftKey === true && event.key === 'F10')
}

/**
 * The lines of a row's sidebar: the title and the text of every column shown, drawn
 * the way the table draws the cell.
 *
 * @param {Array<{key: string, label: string}>} columns the columns of the table
 * @param {object} definitions the column definitions by property name
 * @param {object} row the row in the object shape
 * @param {string} locale the locale to format numbers and dates in
 * @return {Array<{key: string, label: string, text: string}>} one line per column
 */
export function rowSummary(columns, definitions, row, locale) {
	if (!row) {
		return []
	}
	return columns.map(column => ({
		key: column.key,
		label: column.label,
		text: cellText(row[column.key], definitions?.[column.key], locale),
	}))
}
