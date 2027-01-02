/*!
 * SPDX-FileCopyrightText: 2026 Nextcloud GmbH and Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

import { useDataStore } from '../../store/data.js'
import {
	TYPE_META_ID,
	TYPE_META_CREATED_BY,
	TYPE_META_UPDATED_BY,
	TYPE_META_CREATED_AT,
	TYPE_META_UPDATED_AT,
} from '../constants.ts'

/** The page size of a data widget when its settings name none. */
export const DEFAULT_PAGE_SIZE = 50

const META_SORT_FIELDS = {
	[TYPE_META_ID]: 'id',
	[TYPE_META_CREATED_BY]: 'createdBy',
	[TYPE_META_UPDATED_BY]: 'updatedBy',
	[TYPE_META_CREATED_AT]: 'createdAt',
	[TYPE_META_UPDATED_AT]: 'updatedAt',
}

/**
 * The sort parameter of the rows listing for a list of sort rules.
 *
 * @param {Array<{columnId: number, mode: string}>} sorting Sort rules as the view setting holds them
 * @return {string|null} Comma separated fields, a minus sorts descending; null without rules
 */
export function sortParameter(sorting) {
	const fields = (sorting ?? [])
		.filter(rule => rule?.columnId !== null && rule?.columnId !== undefined)
		.map(rule => {
			const field = META_SORT_FIELDS[rule.columnId] ?? String(rule.columnId)
			return (rule.mode === 'DESC' ? '-' : '') + field
		})
	return fields.length > 0 ? fields.join(',') : null
}

/**
 * Whether a column is filtered by option id: a selection column that is not a yes/no one.
 *
 * @param {Array} columns The columns of the table
 * @param {number} columnId The filtered column
 * @return {boolean} True for a single or multiple selection column
 */
function isOptionColumn(columns, columnId) {
	const column = (columns ?? []).find(c => c.id === columnId)
	return column?.type === 'selection' && column.subtype !== 'check'
}

/**
 * The id of the option a filter value names on a selection column, as a string.
 *
 * @param {Array} columns The columns of the table
 * @param {number} columnId The filtered column
 * @param {string} value The filter value: an option label or @selection-id-<id>
 * @return {string|null} The option id, or null when the column is no selection column or no option matches
 */
function selectionOptionId(columns, columnId, value) {
	if (!isOptionColumn(columns, columnId)) {
		return null
	}
	const column = columns.find(c => c.id === columnId)
	const marked = /^@selection-id-(\d+)$/.exec(value)
	if (marked) {
		return marked[1]
	}
	const option = (column.selectionOptions ?? []).find(o => o.label === value)
	return option ? String(option.id) : null
}

/**
 * The sort rules a server paged table is read in: the sort a list page or the saved sort of
 * the table gives, which the table also shows first, else the sort the viewer picked.
 *
 * @param {object} viewSetting The view setting of the table
 * @return {Array|null} Sort rules as the view setting holds them; null without any
 */
export function listingSorting(viewSetting) {
	if (viewSetting?.presetSorting?.length > 0) {
		return viewSetting.presetSorting
	}
	return viewSetting?.sorting?.length > 0 ? viewSetting.sorting : null
}

/**
 * Splits the filters chosen in the table's column menu into those the rows listing takes and
 * those it cannot express: a list of values, a magic value such as @my-name, and a second
 * filter with the same field and operator.
 *
 * A selection column is filtered by the id of an option: a label the user typed or picked
 * is replaced by the id of the option with that label, and @selection-id-7 by 7.
 *
 * @param {Array} filters Filters as the view setting holds them
 * @param {Array} columns The columns of the table, to find the options of a selection column
 * @return {{filter: object, pageOnly: Array}} The listing's filters by field and operator, and the filters left out
 */
function splitFilters(filters, columns) {
	const filter = {}
	const pageOnly = []
	for (const rule of filters ?? []) {
		const operator = rule?.operator?.id
		if (rule?.columnId === null || rule?.columnId === undefined || !operator) {
			continue
		}
		const rawValue = rule.value ?? ''
		if (typeof rawValue !== 'string') {
			pageOnly.push(rule)
			continue
		}
		const value = selectionOptionId(columns, rule.columnId, rawValue) ?? rawValue
		if (value.startsWith('@') || (isOptionColumn(columns, rule.columnId) && !/^\d+$/.test(value) && value !== '')) {
			pageOnly.push(rule)
			continue
		}
		const field = META_SORT_FIELDS[rule.columnId] ?? String(rule.columnId)
		filter[field] = filter[field] ?? {}
		if (operator in filter[field]) {
			pageOnly.push(rule)
			continue
		}
		filter[field][operator] = value
	}
	return { filter, pageOnly }
}

/**
 * The filter parameter of the rows listing for the filters chosen in the table's column menu.
 *
 * A filter becomes filter[field][operator]=value. The filters the listing cannot express are
 * left out, see pageOnlyFilters.
 *
 * @param {Array<{columnId: number, operator: {id: string}, value: string|Array}>} filters Filters as the view setting holds them
 * @param {Array<{id: number, type?: string, subtype?: string, selectionOptions?: Array<{id: number, label: string}>}>} [columns] The columns of the table, to find the options of a selection column
 * @return {object|null} The filters by field and operator; null without any the listing takes
 */
export function filterParameter(filters, columns = []) {
	const { filter } = splitFilters(filters, columns)
	return Object.keys(filter).length > 0 ? filter : null
}

/**
 * The filters the rows listing cannot express; a server paged table applies them to the rows
 * of the page it shows.
 *
 * @param {Array} filters Filters as the view setting holds them
 * @param {Array} [columns] The columns of the table
 * @return {Array} The filters filterParameter leaves out
 */
export function pageOnlyFilters(filters, columns = []) {
	return splitFilters(filters, columns).pageOnly
}

/**
 * The query parameters of one page of the rows listing.
 *
 * The listing applies the filter and sort of a view itself, so a widget on a view only
 * sends what the viewer changed on top of it.
 *
 * @param {object} request The page to read
 * @param {number} request.page The page, starting at 1
 * @param {number} request.limit Rows per page
 * @param {Array} [request.sorting] Sort rules chosen in the widget
 * @param {string} [request.search] Words to look for
 * @param {Array} [request.filters] Filters chosen in the table's column menu
 * @param {string} [request.sortField] The listing's sort as is, in place of sort rules
 * @param {object} [request.filter] Filters by field and operator as the listing takes them, added to the others
 * @param {Array} [request.columns] The columns of the table, for the options of selection filters
 * @return {object} The query parameters
 */
export function rowsListingParams({ page = 1, limit = DEFAULT_PAGE_SIZE, sorting = null, search = '', filters = null, sortField = '', filter: extraFilter = null, columns = [] }) {
	const params = { page, limit }
	const sort = sortField ? sortField : sortParameter(sorting)
	if (sort !== null) {
		params.sort = sort
	}
	if (search && search.trim() !== '') {
		params.search = search.trim()
	}
	const filter = filterParameter(filters, columns)
	if (filter !== null || extraFilter) {
		params.filter = { ...(filter ?? {}) }
		for (const [field, operators] of Object.entries(extraFilter ?? {})) {
			params.filter[field] = { ...(params.filter[field] ?? {}), ...operators }
		}
	}
	return params
}

/** The most rows the rows listing returns in one page. */
export const MAX_PAGE_SIZE = 500

/**
 * Read one page of rows of a table or view through the api/2 rows listing, by way of the data
 * store, so every widget shares its page cache and its request sharing.
 *
 * @param {{type: 'table'|'view', id: number}} target The table or view
 * @param {object} request See rowsListingParams
 * @param {object} [options] How the page is read
 * @param {boolean} [options.force] Read from the server even when the store holds the page
 * @return {Promise<{rows: Array, total: number, page: number, pages: number, limit: number}>} The page and the total
 * @throws {Error} When the page could not be read; the store has reported the error
 */
export async function fetchRowsPage(target, request, { force = false } = {}) {
	const query = rowsListingParams(request)
	const data = await useDataStore().fetchRowPage({ isView: target.type === 'view', elementId: target.id, query, force })
	if (data === null) {
		throw new Error('The rows could not be read')
	}
	return {
		rows: data.results ?? [],
		total: data.total ?? 0,
		page: data.page ?? 1,
		pages: data.pages ?? 0,
		limit: data.limit ?? request.limit ?? DEFAULT_PAGE_SIZE,
	}
}

/**
 * Read every row of a table or view that matches a request, page by page at the listing's
 * largest page size.
 *
 * @param {{type: 'table'|'view', id: number}} target The table or view
 * @param {object} request See rowsListingParams; page and limit are set here
 * @return {Promise<Array>} The rows in the listing's order
 */
export async function fetchAllRows(target, request) {
	const rows = []
	let page = 1
	let pages = 1
	do {
		const result = await fetchRowsPage(target, { ...request, page, limit: MAX_PAGE_SIZE }, { force: true })
		rows.push(...result.rows)
		pages = result.pages
		page++
	} while (page <= pages)
	return rows
}
