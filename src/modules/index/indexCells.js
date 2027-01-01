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
 * The text a cell shows.
 *
 * A number keeps the decimals its column asks for, a date shows its day in the reader's locale,
 * a selection shows the labels of its options and a relation shows the label of the row it points
 * at. A value that cannot be resolved shows as it is, so a cell never hides data.
 *
 * @param {string|number|object|Array|null} value the value of the cell
 * @param {object} column the column of the cell
 * @param {object} relationLabels the labels of the related rows by id, for a relation column
 * @param {string} locale the locale to format dates and numbers in
 * @return {string} the text of the cell, empty for no value
 */
export function cellText(value, column, relationLabels = {}, locale = 'en') {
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
			const id = idOf(item)
			const related = relationLabels[id] ?? relationLabels[String(id)]
			return related?.label ?? String(id)
		}).join(', ')
	default:
		return typeof value === 'object' ? JSON.stringify(value) : String(value)
	}
}

/**
 * The route that lists the related rows of the table or view an index page is bound to.
 *
 * @param {string|null} rowsRoute the rows route of the page
 * @return {string|null} the relations route, null while the page has no binding
 */
export function relationsPath(rowsRoute) {
	return rowsRoute ? rowsRoute.replace(/\/api\/2\/(tables|views)\/(\d+)\/rows$/, '/api/1/$1/$2/relations') : null
}
