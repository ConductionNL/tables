/*!
 * SPDX-FileCopyrightText: 2026 Nextcloud GmbH and Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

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
