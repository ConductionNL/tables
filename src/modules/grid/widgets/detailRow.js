/*!
 * SPDX-FileCopyrightText: 2027 Nextcloud GmbH and Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

/**
 * Whether a data widget shows the fields of the page's row instead of a page of rows: on the
 * detail page of the table the widget shows.
 *
 * @param {{type: string, id: number}|null} target the table or view of the widget
 * @param {{tableId: number, rowId: number}|null} detailRow the row of the detail page, null on any other page
 * @return {boolean}
 */
export function showsDetailRow(target, detailRow) {
	return target?.type === 'table' && !!detailRow && detailRow.tableId === target.id
}
