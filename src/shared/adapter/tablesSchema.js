/*!
 * SPDX-FileCopyrightText: 2026 Nextcloud GmbH and Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

import axios from '@nextcloud/axios'
import { generateOcsUrl } from '@nextcloud/router'

const TEXT_FORMATS = {
	rich: 'html',
	long: 'textarea',
	link: 'uri',
}

const DATETIME_FORMATS = {
	'': 'date-time',
	date: 'date',
	time: 'time',
}

/**
 * The selection options of a column as JSON Schema `oneOf` entries.
 *
 * @param {object} column A Tables column
 * @return {Array<{const: number, title: string}>} One entry per option
 */
function optionsOf(column) {
	return (column.selectionOptions ?? []).map(option => ({ const: option.id, title: option.label }))
}

/**
 * The table or view a relation column points at, as the source `getSchema` takes.
 *
 * @param {object} column A relation column; its custom settings may come as an object or as JSON text
 * @return {{type: 'table'|'view', id: number}|null} The target, or null when the column names none
 */
export function relationTarget(column) {
	let settings = column.customSettings ?? {}
	if (typeof settings === 'string') {
		try {
			settings = JSON.parse(settings)
		} catch (e) {
			return null
		}
	}
	const id = Number(settings?.targetId)
	if (!['table', 'view'].includes(settings?.relationType) || !Number.isInteger(id) || id <= 0) {
		return null
	}
	return { type: settings.relationType, id }
}

/**
 * The JSON Schema property for one Tables column. A relation property carries a `$ref` to
 * its target as `{type}/{id}`, the source `getSchema` reads that target's schema from.
 *
 * @param {object} column A Tables column as the api/2 columns listing returns it
 * @return {object} The property: type, format, title, the options of a selection
 */
export function columnToProperty(column) {
	const base = { title: column.title, 'x-tables-column-id': column.id }
	if (column.description) {
		base.description = column.description
	}
	const subtype = column.subtype ?? ''
	switch (column.type) {
	case 'text': {
		const format = TEXT_FORMATS[subtype]
		return format ? { ...base, type: 'string', format } : { ...base, type: 'string' }
	}
	case 'number':
		if (subtype === 'stars') {
			return { ...base, type: 'integer', minimum: 0, maximum: 5 }
		}
		if (subtype === 'progress') {
			return { ...base, type: 'integer', minimum: 0, maximum: 100 }
		}
		return {
			...base,
			type: 'number',
			...(column.numberMin !== null && column.numberMin !== undefined ? { minimum: column.numberMin } : {}),
			...(column.numberMax !== null && column.numberMax !== undefined ? { maximum: column.numberMax } : {}),
		}
	case 'datetime':
		return { ...base, type: 'string', format: DATETIME_FORMATS[subtype] ?? 'date-time' }
	case 'selection':
		if (subtype === 'check') {
			return { ...base, type: 'boolean' }
		}
		if (subtype === 'multi') {
			return { ...base, type: 'array', items: { oneOf: optionsOf(column) }, uniqueItems: true }
		}
		return { ...base, oneOf: optionsOf(column) }
	case 'usergroup':
		return { ...base, type: 'array', items: { type: 'object', properties: { id: { type: 'string' }, type: { type: 'integer' } } } }
	case 'relation': {
		const target = relationTarget(column)
		return target ? { ...base, type: 'integer', $ref: `${target.type}/${target.id}` } : { ...base, type: 'integer' }
	}
	default:
		return { ...base }
	}
}

/**
 * The columns of a table or view as one JSON Schema object.
 *
 * @param {Array<object>} columns The columns of the source, in their order
 * @return {{type: 'object', properties: object, required: Array<string>}} The schema, keyed by column id
 */
export function columnsToSchema(columns) {
	const properties = {}
	const required = []
	for (const column of columns) {
		const key = String(column.id)
		properties[key] = columnToProperty(column)
		if (column.mandatory) {
			required.push(key)
		}
	}
	return { type: 'object', properties, required }
}

/**
 * The columns of a table or view, read through api/2 without reading a row.
 *
 * @param {{type: 'table'|'view', id: number}} source The table or view
 * @return {Promise<Array<object>>} The columns the reader may read
 */
export async function listFields(source) {
	const url = generateOcsUrl(`/apps/tables/api/2/columns/${source.type}/${source.id}`)
	const res = await axios.get(url)
	return res.data.ocs.data
}

/**
 * The columns of a table or view as JSON Schema; a view gives only its own columns.
 *
 * @param {{type: 'table'|'view', id: number}} source The table or view
 * @return {Promise<object>} See columnsToSchema
 */
export async function getSchema(source) {
	return columnsToSchema(await listFields(source))
}

/**
 * The column that names a row: the view's card title source, else the second column, else the first.
 * The card layout and every link to a row use this rule, so a row has one name everywhere.
 *
 * @param {Array<object>} columns The columns of the source, in their order
 * @param {{cardTitleSource?: number|null}|null} viewSettings The view settings, if any
 * @return {object|null} The title column, or null when there are no columns
 */
export function titleColumn(columns, viewSettings = null) {
	const preferredColumnId = viewSettings?.cardTitleSource ?? null
	// Without a configured source the second column is the better guess: the first one
	// commonly holds the image a card shows as its background.
	return columns.find(column => column.id === preferredColumnId) ?? columns[1] ?? columns[0] ?? null
}

/**
 * The display name of a row: the value of its title column (see titleColumn), else the row id.
 *
 * @param {{id: number, data: Array<{columnId: number, value: string|number|boolean|object|null}>}} row A row in the cells shape
 * @param {Array<object>} columns The columns of its source, in their order
 * @param {{cardTitleSource?: number|null}|null} viewSettings The view settings, if any
 * @return {string} The display name
 */
export function objectName(row, columns, viewSettings = null) {
	const column = titleColumn(columns, viewSettings)
	const cell = column ? row.data?.find(candidate => candidate.columnId === column.id) : undefined
	if (cell && cell.value !== null && cell.value !== undefined) {
		const value = typeof column.getValueString === 'function' ? column.getValueString(cell) : cell.value
		if (typeof value === 'string' && value.trim() !== '') {
			return value.trim()
		}
		if (typeof value === 'number') {
			return String(value)
		}
	}
	return String(row.id)
}
