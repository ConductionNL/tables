/*!
 * SPDX-FileCopyrightText: 2026 Nextcloud GmbH and Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

/** What a reader sees for a relation whose target row they may not read. */
export const NOT_ACCESSIBLE = Symbol('not-accessible')

/**
 * The key a row object uses for a column: the technical name, else column_{id}.
 *
 * @param {object} column the column as the columns route returns it
 * @return {string} the property name in the object shape of a row
 */
export function columnKey(column) {
	return column.technicalName || `column_${column.id}`
}

/**
 * The kind of cell a column is drawn as.
 *
 * @param {object} column the column as the columns route returns it
 * @return {string} text, number, date, time, datetime, selection, multi-selection, check, relation, usergroup or text
 */
export function cellKind(column) {
	const subtype = column.subtype ?? ''
	switch (column.type) {
	case 'number':
		return 'number'
	case 'datetime':
		return subtype === 'date' ? 'date' : (subtype === 'time' ? 'time' : 'datetime')
	case 'selection':
		if (subtype === 'check') {
			return 'check'
		}
		return subtype === 'multi' ? 'multi-selection' : 'selection'
	case 'relation':
		return 'relation'
	case 'usergroup':
		return 'usergroup'
	default:
		return 'text'
	}
}

/**
 * The names of the relation columns, for the extend parameter of the rows listing, so the
 * target rows of a page come back with it instead of one request per cell.
 *
 * @param {Array<object>} columns the columns shown
 * @return {string} comma separated names, empty when no column is a relation
 */
export function extendParameter(columns) {
	return columns.filter(column => column.type === 'relation').map(columnKey).join(',')
}

/**
 * The title of an extended target row: its first text property that holds something.
 * A relation is extended to the columns the reader sees in the target, so the first text
 * value is what the reader sees first.
 *
 * @param {object} target the extended target row in the object shape
 * @return {string} the title, empty when the target has no text
 */
export function relationTitle(target) {
	for (const [key, value] of Object.entries(target)) {
		if (key !== '@self' && typeof value === 'string' && value !== '') {
			return value
		}
	}
	return ''
}

function optionLabel(column, id) {
	const option = (column.selectionOptions ?? []).find(candidate => String(candidate.id) === String(id))
	return option ? String(option.label) : String(id)
}

function formatDate(value, kind) {
	const moment = new Date(value)
	if (Number.isNaN(moment.getTime())) {
		return String(value)
	}
	const iso = moment.toISOString()
	if (kind === 'date') {
		return iso.slice(0, 10)
	}
	return kind === 'time' ? iso.slice(11, 16) : `${iso.slice(0, 10)} ${iso.slice(11, 16)}`
}

function formatNumber(column, value) {
	const decimals = Number.isInteger(column.numberDecimals) ? column.numberDecimals : null
	const text = decimals === null ? String(value) : Number(value).toFixed(decimals)
	return `${column.numberPrefix ?? ''}${text}${column.numberSuffix ?? ''}`
}

/**
 * What a cell shows: a text, or NOT_ACCESSIBLE for a relation the reader may not read.
 * A relation value that is a string stays a row id because the extend left it alone, which
 * the rows listing does for a target the reader cannot read.
 *
 * @param {object} column the column as the columns route returns it
 * @param {string|number|boolean|object|Array<object>|null} value the value of the row object at the column's key
 * @return {string|symbol} the text to show
 */
export function cellText(column, value) {
	if (value === null || value === undefined || value === '') {
		return ''
	}
	const kind = cellKind(column)
	switch (kind) {
	case 'number':
		return formatNumber(column, value)
	case 'date':
	case 'time':
	case 'datetime':
		return formatDate(value, kind)
	case 'selection':
		return optionLabel(column, value)
	case 'multi-selection':
		return (Array.isArray(value) ? value : [value]).map(id => optionLabel(column, id)).join(', ')
	case 'check':
		return value === true || value === 'true' ? '✓' : ''
	case 'relation': {
		const targets = Array.isArray(value) ? value : [value]
		const shown = targets.map(target => (typeof target === 'object' && target !== null ? relationTitle(target) : NOT_ACCESSIBLE))
		if (shown.includes(NOT_ACCESSIBLE)) {
			return NOT_ACCESSIBLE
		}
		return shown.join(', ')
	}
	case 'usergroup':
		return (Array.isArray(value) ? value : [value]).map(entry => (typeof entry === 'object' && entry !== null ? (entry.displayName ?? entry.id ?? '') : String(entry))).join(', ')
	default:
		return typeof value === 'object' ? JSON.stringify(value) : String(value)
	}
}
