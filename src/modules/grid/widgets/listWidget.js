/**
 * SPDX-FileCopyrightText: 2026 Nextcloud GmbH and Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
import axios from '@nextcloud/axios'
import { generateUrl } from '@nextcloud/router'

/**
 * @param {{type: string, id: number}} target the table or view
 * @return {Promise<Array>} the columns of the table or view the viewer may read
 */
export async function fetchColumns(target) {
	const collection = target.type === 'view' ? 'views' : 'tables'
	const response = await axios.get(generateUrl('/apps/tables/api/1/' + collection + '/' + target.id + '/columns'))
	return response.data
}

/**
 * The columns a list widget shows: those named in its settings, in that order, or the first
 * few when it names none. A name the viewer cannot read is left out.
 *
 * @param {Array} columns the columns of the source
 * @param {string} names technical names or column ids, separated by commas
 * @param {number} fallback how many columns to show without names
 * @return {Array} the columns to show
 */
export function chosenColumns(columns, names, fallback) {
	const wanted = String(names ?? '').split(',').map(name => name.trim()).filter(Boolean)
	if (wanted.length === 0) {
		return columns.slice(0, fallback)
	}
	return wanted
		.map(name => columns.find(column => column.technicalName === name || String(column.id) === name))
		.filter(Boolean)
}

/**
 * The sort after a click on a column heading: ascending first, then descending, then the
 * column's own sort is dropped.
 *
 * @param {string} sort the listing's sort, a field with a minus in front for descending
 * @param {{id: number, technicalName: string}} column the column clicked
 * @return {string} the new sort
 */
export function nextSort(sort, column) {
	const field = column.technicalName || String(column.id)
	if (sort === field) {
		return '-' + field
	}
	if (sort === '-' + field) {
		return ''
	}
	return field
}

/**
 * The text of a cell as the list shows it.
 *
 * @param {{data: Array<{columnId: number, value: (string|number|boolean|Array|object|null)}>}} row a row of the listing
 * @param {object} column the column
 * @return {string} the text
 */
export function cellText(row, column) {
	const value = (row.data ?? []).find(cell => cell.columnId === column.id)?.value
	if (value === null || value === undefined) {
		return ''
	}
	const label = item => {
		if (item && typeof item === 'object') {
			return item.label ?? item.title ?? item.displayName ?? item.id ?? ''
		}
		const option = (column.selectionOptions ?? []).find(candidate => String(candidate.id) === String(item))
		return option ? option.label : String(item)
	}
	if (column.type === 'selection' && column.subtype === 'check') {
		return value === 'true' || value === true ? '✓' : ''
	}
	if (Array.isArray(value)) {
		return value.map(label).join(', ')
	}
	if (column.type === 'text' && column.subtype === 'link' && typeof value === 'string' && value.startsWith('{')) {
		try {
			const link = JSON.parse(value)
			return link.title ?? link.value ?? value
		} catch (e) {
			return value
		}
	}
	return label(value)
}

/**
 * Where a row of a list widget opens: the row on the current page of the application, which
 * shows it in the row modal. A detail page for the table, when there is one, takes its place.
 *
 * @param {{params: object}} route the current route
 * @param {number} rowId the row
 * @param {{id: number}|null} detailPage the detail page bound to the row's table
 * @return {object} the route to push
 */
export function openRowLocation(route, rowId, detailPage = null) {
	const contextId = route.params.contextId
	const pageId = detailPage?.id ?? route.params.pageId
	if (pageId === undefined) {
		return { name: 'contextRow', params: { contextId, rowId } }
	}
	return { name: 'contextPageRow', params: { contextId, pageId, rowId } }
}
