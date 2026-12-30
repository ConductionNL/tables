/*!
 * SPDX-FileCopyrightText: 2026 Nextcloud GmbH and Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

import Moment from '@nextcloud/moment'

/**
 * The value a new row gets for a column that no field asked for: the column's default, in
 * the shape the field of that column type would send.
 *
 * @param {object} column a column as the API returns it
 * @return {unknown} the default, or undefined when the column has none
 */
export function columnDefaultValue(column) {
	const type = column?.type
	const subtype = column?.subtype ?? ''
	if (type === 'text') {
		return column.textDefault ? column.textDefault : undefined
	}
	if (type === 'number') {
		return column.numberDefault !== null && column.numberDefault !== undefined ? column.numberDefault : undefined
	}
	if (type === 'selection' && subtype === 'check') {
		return column.selectionDefault === 'true' ? 'true' : undefined
	}
	if (type === 'selection' && subtype === 'multi') {
		try {
			const ids = JSON.parse(column.selectionDefault || '[]')
			return Array.isArray(ids) && ids.length > 0 ? ids : undefined
		} catch {
			return undefined
		}
	}
	if (type === 'selection') {
		const id = parseInt(column.selectionDefault)
		return Number.isNaN(id) ? undefined : id
	}
	if (type === 'datetime') {
		const formats = { '': ['now', 'YYYY-MM-DD HH:mm'], date: ['today', 'YYYY-MM-DD'], time: ['now', 'HH:mm'] }
		const [keyword, format] = formats[subtype] ?? []
		return keyword && column.datetimeDefault === keyword ? Moment().format(format) : undefined
	}
	if (type === 'usergroup') {
		return Array.isArray(column.usergroupDefault) && column.usergroupDefault.length > 0 ? column.usergroupDefault : undefined
	}
	return undefined
}

/**
 * The defaults of the columns a row was not given a value for.
 *
 * @param {Array} columns the columns of the table, as the API returns them
 * @param {object} row the values given, by column id
 * @return {object} the defaults, by column id
 */
export function missingColumnDefaults(columns, row) {
	const defaults = {}
	for (const column of columns ?? []) {
		if (row[column.id] !== undefined) {
			continue
		}
		const value = columnDefaultValue(column)
		if (value !== undefined) {
			defaults[column.id] = value
		}
	}
	return defaults
}
