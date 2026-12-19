/**
 * SPDX-FileCopyrightText: 2026 Nextcloud GmbH and Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
import axios from '@nextcloud/axios'
import { generateOcsUrl } from '@nextcloud/router'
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
 * The filter parameter of the rows listing for the filters chosen in the table's column menu.
 *
 * A filter becomes filter[field][operator]=value. Filters the listing cannot express are left
 * out: a list of values, a magic value such as @my-name, and a second filter with the same
 * field and operator; the table still applies those to the rows of the page.
 *
 * @param {Array<{columnId: number, operator: {id: string}, value: string|Array}>} filters Filters as the view setting holds them
 * @return {object|null} The filters by field and operator; null without any the listing takes
 */
export function filterParameter(filters) {
	const filter = {}
	for (const rule of filters ?? []) {
		const operator = rule?.operator?.id
		if (rule?.columnId === null || rule?.columnId === undefined || !operator) {
			continue
		}
		const value = rule.value ?? ''
		if (typeof value !== 'string' || value.startsWith('@')) {
			continue
		}
		const field = META_SORT_FIELDS[rule.columnId] ?? String(rule.columnId)
		filter[field] = filter[field] ?? {}
		if (operator in filter[field]) {
			continue
		}
		filter[field][operator] = value
	}
	return Object.keys(filter).length > 0 ? filter : null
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
 * @return {object} The query parameters
 */
export function rowsListingParams({ page = 1, limit = DEFAULT_PAGE_SIZE, sorting = null, search = '', filters = null, sortField = '', filter: extraFilter = null }) {
	const params = { page, limit }
	const sort = sortField ? sortField : sortParameter(sorting)
	if (sort !== null) {
		params.sort = sort
	}
	if (search && search.trim() !== '') {
		params.search = search.trim()
	}
	const filter = filterParameter(filters)
	if (filter !== null || extraFilter) {
		params.filter = { ...(filter ?? {}) }
		for (const [field, operators] of Object.entries(extraFilter ?? {})) {
			params.filter[field] = { ...(params.filter[field] ?? {}), ...operators }
		}
	}
	return params
}

/**
 * Read one page of rows of a table or view through the api/2 rows listing.
 *
 * @param {{type: 'table'|'view', id: number}} target The table or view
 * @param {object} request See rowsListingParams
 * @return {Promise<{rows: Array, total: number, page: number, pages: number, limit: number}>} The page and the total
 */
export async function fetchRowsPage(target, request) {
	const collection = target.type === 'view' ? 'views' : 'tables'
	const url = generateOcsUrl(`/apps/tables/api/2/${collection}/${target.id}/rows`)
	const res = await axios.get(url, { params: rowsListingParams(request) })
	const data = res.data.ocs.data
	return {
		rows: data.results ?? [],
		total: data.total ?? 0,
		page: data.page ?? 1,
		pages: data.pages ?? 0,
		limit: data.limit ?? request.limit ?? DEFAULT_PAGE_SIZE,
	}
}
