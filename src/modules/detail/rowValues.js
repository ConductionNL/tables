/*!
 * SPDX-FileCopyrightText: 2026 Nextcloud GmbH and Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

import { translate as t } from '@nextcloud/l10n'
import { generateUrl } from '@nextcloud/router'

const PREVIEW_SIZE = 128

/**
 * The files of a row, one per filled file column, in the order of the columns. A file the
 * reader may not open reads as {accessible: false} and is listed as such, without name or id.
 *
 * @param {object|null} row the row as api/2 returns it, with data as a list of {columnId, value}
 * @param {Array} columns the columns of its table
 * @param {Array<number>} columnIds the file columns to show, all when empty
 * @return {Array<{key: string, name: string, column: string, url: string, preview: string, noAccess: boolean}>} the files
 */
export function rowFiles(row, columns, columnIds = []) {
	const cells = new Map((row?.data ?? []).map(cell => [cell?.columnId, cell?.value]))
	return (columns ?? [])
		.filter(column => column.type === 'file' && (columnIds.length === 0 || columnIds.includes(column.id)))
		.flatMap(column => {
			const value = cells.get(column.id)
			if (value?.accessible === false) {
				return [{ key: column.id + ':no-access', name: t('tables', 'No access'), column: column.title, url: '', preview: '', noAccess: true }]
			}
			const id = typeof value === 'number' ? value : value?.id
			if (!/^\d+$/.test(String(id ?? ''))) {
				return []
			}
			return [{
				key: column.id + ':' + id,
				name: value?.name ?? String(id),
				column: column.title,
				url: generateUrl('/f/{id}', { id }),
				preview: generateUrl('/core/preview?fileId={id}&x={size}&y={size}&a=1', { id, size: PREVIEW_SIZE }),
				noAccess: false,
			}]
		})
}

/**
 * The text of a value the audit trail stored, as the row shows it: the label of an option, the
 * name of a file the reader may open ("No access" for any other file, never its id), the name
 * or title of a contact or calendar item the reader may see ("No access" for any other), the title
 * of a link, the display name of a user or group. Empty when the column has no better text than
 * the value itself.
 *
 * @param {string|number|boolean|Array|object|null} value the value as stored
 * @param {object} column the column, as parsed for the table views
 * @return {string} the text, or empty
 */
export function activityValueText(value, column) {
	if (column.type === 'file') {
		// the trail gives a file as the reader may read it; anything without a name is not shown
		if (value === null || value === undefined || value === '') {
			return ''
		}
		return (typeof value === 'object' ? value?.name : null) ?? t('tables', 'No access')
	}
	if (column.type === 'text' && (column.subtype === 'contact' || column.subtype === 'calendar')) {
		// the trail gives an item as the reader may see it; anything else is not shown
		if (value === null || value === undefined || value === '') {
			return ''
		}
		const shown = value?.available === true ? (column.subtype === 'contact' ? value.displayName : value.title) : null
		return shown || (value?.available === true ? t('tables', 'Untitled') : t('tables', 'No access'))
	}
	if (column.type === 'selection') {
		const toId = item => (typeof item === 'string' && /^-?\d+$/.test(item) ? Number(item) : item)
		const ids = (Array.isArray(value) ? value : [value]).map(toId)
		return ids.map(id => (column.selectionOptions ?? []).find(option => option.id === id)?.label ?? String(id)).join(', ')
	}
	if (Array.isArray(value) && value.every(item => item && typeof item === 'object')) {
		return value.map(item => item.displayName ?? item.label ?? item.id ?? '').join(', ')
	}
	if (typeof column.getValueString !== 'function') {
		return ''
	}
	try {
		return String(column.getValueString({ columnId: column.id, value }) ?? '')
	} catch (e) {
		return ''
	}
}
