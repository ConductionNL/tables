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
 * name of a file (known while the row still holds it), the title of a link, the display name of
 * a user or group. Empty when the column has no better text than the value itself.
 *
 * @param {string|number|boolean|Array|object|null} value the value as stored
 * @param {object} column the column, as parsed for the table views
 * @param {object|null} row the row as api/2 returns it now
 * @return {string} the text, or empty
 */
export function activityValueText(value, column, row = null) {
	if (column.type === 'file') {
		// A file the reader cannot open shows no name and no id
		if (value?.accessible === false) {
			return t('tables', 'No access')
		}
		const id = typeof value === 'object' ? value?.id : value
		const current = (row?.data ?? []).find(cell => cell?.columnId === column.id)?.value
		const name = (typeof value === 'object' ? value?.name : null)
			?? (current?.id !== undefined && String(current.id) === String(id) ? current.name : null)
		if (name) {
			return name
		}
		return current?.accessible === false ? t('tables', 'No access') : t('tables', 'File')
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
