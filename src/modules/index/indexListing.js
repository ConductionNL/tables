/*!
 * SPDX-FileCopyrightText: 2026 Nextcloud GmbH and Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

import { NODE_TYPE_TABLE } from '../../shared/constants.ts'

/** The page type of an index page, as the API returns it. */
export const PAGE_TYPE_INDEX = 'index'

/** Rows per page when the settings of the page name none. */
export const DEFAULT_PAGE_SIZE = 25

/**
 * The api/2 route that lists the rows of the table or view an index page is bound to.
 *
 * @param {object} context the application the page belongs to
 * @param {object} page the index page
 * @return {string|null} the path below the OCS base, null while the page has no binding
 */
export function rowsPath(context, page) {
	const nodeRelId = page?.nodeRelId ?? page?.node_rel_id
	const node = nodeRelId ? context?.nodes?.[nodeRelId] : null
	if (!node) {
		return null
	}
	const collection = parseInt(node.node_type) === NODE_TYPE_TABLE ? 'tables' : 'views'
	return `/apps/tables/api/2/${collection}/${node.node_id}/rows`
}

/**
 * The query of one page of the listing. The server lowers a limit above its maximum.
 *
 * @param {object} page the index page
 * @param {number} pageNumber the page to load, counted from 1
 * @param {string} [search] the words typed in the search box, sent only when they are not blank
 * @return {object} the query parameters
 */
export function listingQuery(page, pageNumber, search = '') {
	const settings = page?.settings ?? {}
	const limit = Number.isInteger(settings.limit) && settings.limit > 0 ? settings.limit : DEFAULT_PAGE_SIZE
	const query = { page: Math.max(1, pageNumber), limit, shape: 'object' }
	if (typeof settings.order === 'string' && settings.order !== '') {
		query.sort = settings.order
	}
	const words = typeof search === 'string' ? search.trim() : ''
	if (words !== '') {
		query.search = words
	}
	return query
}

/**
 * The columns of the list: the ones the settings name, else every property of the first row.
 *
 * @param {object} page the index page
 * @param {Array<object>} rows the rows of the loaded page
 * @return {Array<string>} the property names, without the metadata
 */
export function listColumns(page, rows) {
	const named = page?.settings?.columns
	if (Array.isArray(named) && named.length > 0) {
		return named.filter(name => typeof name === 'string')
	}
	return rows.length > 0 ? Object.keys(rows[0]).filter(key => key !== '@self') : []
}

/**
 * The labels of the list headers: the title of every column, keyed by the property name
 * the listing gives its cells (`column_<id>`).
 *
 * @param {Array<{id: number, title: string}>} columns the columns of the table or view
 * @return {object} the titles by property name
 */
export function columnTitles(columns) {
	const titles = {}
	for (const column of Array.isArray(columns) ? columns : []) {
		if (Number.isInteger(column?.id) && typeof column.title === 'string' && column.title !== '') {
			titles['column_' + column.id] = column.title
		}
	}
	return titles
}

/**
 * The route that lists the columns of the table or view an index page is bound to.
 *
 * @param {string|null} rowsRoute the rows route of the page, see rowsPath
 * @return {string|null} the columns route, null while the page has no binding
 */
export function columnsPath(rowsRoute) {
	return rowsRoute ? rowsRoute.replace(/\/api\/2\/(tables|views)\/(\d+)\/rows$/, '/api/1/$1/$2/columns') : null
}
