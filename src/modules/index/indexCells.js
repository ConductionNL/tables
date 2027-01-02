/*!
 * SPDX-FileCopyrightText: 2026 Nextcloud GmbH and Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

/** The cell kinds the list renders, one per column type. */
export const CELL_KINDS = ['text', 'number', 'date', 'selection', 'relation']

/**
 * The cell kind of a column.
 *
 * @param {object} column a column as the columns route returns it
 * @return {string} one of CELL_KINDS; an unknown type renders as text
 */
export function cellKind(column) {
	switch (column?.type) {
	case 'number':
		return 'number'
	case 'datetime':
		return 'date'
	case 'selection':
		return 'selection'
	case 'relation':
		return 'relation'
	default:
		return 'text'
	}
}

/**
 * The columns of a listing by the property name their cells have (`column_<id>`).
 *
 * @param {Array<object>} columns the columns of the table or view
 * @return {object} the columns keyed by property name
 */
export function columnsByProperty(columns) {
	const byProperty = {}
	for (const column of Array.isArray(columns) ? columns : []) {
		if (Number.isInteger(column?.id)) {
			byProperty['column_' + column.id] = column
		}
	}
	return byProperty
}

/**
 * The options of a selection column by their id, as the column stores them.
 *
 * @param {object} column a selection column
 * @return {object} the option labels by id, as strings
 */
function selectionLabels(column) {
	let options = column?.selectionOptions
	if (typeof options === 'string') {
		try {
			options = JSON.parse(options)
		} catch (error) {
			options = []
		}
	}
	const labels = {}
	for (const option of Array.isArray(options) ? options : []) {
		if (option && option.id !== undefined && typeof option.label === 'string') {
			labels[String(option.id)] = option.label
		}
	}
	return labels
}

/**
 * The id a relation or selection value names: the value itself, or the `id` of an object.
 *
 * @param {string|number|object|null} value one value of a cell
 * @return {string|number|null|undefined} the id
 */
function idOf(value) {
	return value !== null && typeof value === 'object' ? value.id : value
}

/**
 * The title of a related row the listing returned in place of its id: its first non-empty text
 * property, without the metadata.
 *
 * @param {object} target the related row, in the object shape with its own `@self`
 * @return {string|null} the title, null when the row has no text property
 */
export function relatedTitle(target) {
	for (const [key, value] of Object.entries(target)) {
		if (key !== '@self' && typeof value === 'string' && value.trim() !== '') {
			return value
		}
	}
	return null
}

/**
 * The text a cell shows.
 *
 * A number keeps the decimals its column asks for, a date shows its day in the reader's locale,
 * a selection shows the labels of its options and a relation shows the label of the row it points
 * at, taken from the row the listing returned in place of the id. A value that cannot be resolved
 * shows as it is, so a cell never hides data.
 *
 * @param {string|number|object|Array|null} value the value of the cell
 * @param {object} column the column of the cell
 * @param {string} locale the locale to format dates and numbers in
 * @return {string} the text of the cell, empty for no value
 */
export function cellText(value, column, locale = 'en') {
	if (value === null || value === undefined || value === '') {
		return ''
	}
	const values = Array.isArray(value) ? value : [value]
	switch (cellKind(column)) {
	case 'number': {
		const decimals = Number.isInteger(column?.numberDecimals) ? column.numberDecimals : undefined
		const number = Number(value)
		if (Number.isNaN(number)) {
			return String(value)
		}
		return new Intl.NumberFormat(locale, { minimumFractionDigits: decimals, maximumFractionDigits: decimals }).format(number)
	}
	case 'date': {
		const date = new Date(String(value).replace(' ', 'T'))
		if (Number.isNaN(date.getTime())) {
			return String(value)
		}
		return new Intl.DateTimeFormat(locale, { dateStyle: 'medium', timeZone: 'UTC' }).format(date)
	}
	case 'selection': {
		const labels = selectionLabels(column)
		return values.map(item => labels[String(idOf(item))] ?? String(idOf(item))).join(', ')
	}
	case 'relation':
		return values.map(item => {
			if (item !== null && typeof item === 'object' && '@self' in item) {
				return relatedTitle(item) ?? String(item['@self']?.id ?? '')
			}
			return String(idOf(item))
		}).join(', ')
	default:
		return typeof value === 'object' ? JSON.stringify(value) : String(value)
	}
}
