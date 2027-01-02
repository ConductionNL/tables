/*!
 * SPDX-FileCopyrightText: 2023 Nextcloud GmbH and Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

import { rowsListingParams } from '../shared/api/rowsListing.js'
import axios from '@nextcloud/axios'
import { defineStore } from 'pinia'
import { generateUrl, generateOcsUrl } from '@nextcloud/router'
import displayError from '../shared/utils/displayError.js'
import { parseCol } from '../shared/components/ncTable/mixins/columnParser.js'
import { MetaColumns } from '../shared/components/ncTable/mixins/metaColumns.js'
import { showError } from '@nextcloud/dialogs'
import { emit } from '@nextcloud/event-bus'
import { getCurrentUser } from '@nextcloud/auth'
import { useTablesStore } from './store.js'
import { translate as t } from '@nextcloud/l10n'

function genStateKey(isView, elementId) {
	elementId = elementId.toString()
	return isView ? 'view-' + elementId : elementId
}

const VIEW_COUNT_REFRESH_DELAY = 500
const viewCountRefreshTimers = new Map()

/**
 * Requests for row pages that are on their way, keyed like `rowPages`.
 * A page that is invalidated while its request runs is removed here,
 * so the late answer is not stored.
 */
const rowPageRequests = new Map()
// Schema reads in flight, by source key
const schemaRequests = new Map()

/**
 * The cache key of a row source: its collection and id, then the query with its keys sorted.
 *
 * @param {boolean} isView Whether the source is a view
 * @param {number} elementId The id of the table or view
 * @param {object} query The parameters of the rows listing (page, limit, sort, search, filter, ...)
 * @return {string}
 */
export function rowPageKey(isView, elementId, query = {}) {
	return (isView ? 'views' : 'tables') + '/' + elementId + '?' + canonicalQuery(query)
}

/**
 * The key of a row in the row cache: by the table or view it was read through, as a view
 * holds only the columns it shows.
 *
 * @param {boolean} isView Whether the row was read through a view
 * @param {number} elementId The id of the table or view
 * @param {number} rowId The id of the row
 * @return {string} The key
 */
export function rowItemKey(isView, elementId, rowId) {
	return (isView ? 'views' : 'tables') + '/' + elementId + '/' + rowId
}

function canonicalQuery(value) {
	if (value === null || typeof value !== 'object') {
		return JSON.stringify(value ?? null)
	}
	const keys = Object.keys(value).filter(key => value[key] !== undefined && value[key] !== null && value[key] !== '').sort()
	return '{' + keys.map(key => JSON.stringify(key) + ':' + canonicalQuery(value[key])).join(',') + '}'
}

function canManageTable(table) {
	if (!table.isShared) {
		return true
	}
	return !!table.onSharePermissions?.manage || table.ownership === getCurrentUser()?.uid
}

/**
 * Why a save was refused because someone else holds the row's lock.
 *
 * @param {object|undefined} lock the lock from the 423 answer
 * @return {string}
 */
export function lockedRowMessage(lock) {
	if (!lock?.userId) {
		return t('tables', 'This row is locked by someone else. Your changes were not saved.')
	}
	const time = lock.expiresAt ? new Date(lock.expiresAt).toLocaleTimeString(undefined, { timeStyle: 'short' }) : ''
	return time
		? t('tables', 'Locked by {user} until {time}. Your changes were not saved.', { user: lock.userId, time })
		: t('tables', 'Locked by {user}. Your changes were not saved.', { user: lock.userId })
}

/** The largest page the api/2 rows listing answers */
const ROWS_PAGE_LIMIT = 500

/** Reads under way, by url, so callers that ask at the same time share one request */
const readsInFlight = new Map()

/**
 * A GET request that callers asking for the same url while it runs share.
 *
 * @param {string} url The url
 * @return {Promise<object>} The axios response
 */
function sharedRead(url) {
	if (!readsInFlight.has(url)) {
		readsInFlight.set(url, axios.get(url).finally(() => readsInFlight.delete(url)))
	}
	return readsInFlight.get(url)
}

/**
 * Whether the table or view is federated, as far as the tables store knows it.
 *
 * @param {boolean} isView Whether the node is a view
 * @param {number} id The id of the table or view
 * @return {boolean} True for a federated node
 */
function isFederatedNode(isView, id) {
	const tablesStore = useTablesStore()
	const node = isView ? tablesStore.getView(id) : tablesStore.getTable(id)
	return node?.isFederated === true
}

/**
 * Every row of a table or view in the cells shape, read page by page through the api/2 rows listing.
 *
 * @param {boolean} isView Whether the node is a view
 * @param {number} id The id of the table or view
 * @return {Promise<Array<object>>} The rows
 */
async function readAllRows(isView, id) {
	const url = generateOcsUrl('/apps/tables/api/2/' + (isView ? 'views' : 'tables') + '/' + id + '/rows')
	const rows = []
	let page = 1
	let pages = 1
	do {
		const res = await sharedRead(url + '?page=' + page + '&limit=' + ROWS_PAGE_LIMIT)
		const data = res.data.ocs.data
		rows.push(...(data.results ?? []))
		pages = data.pages ?? 0
		page++
	} while (page <= pages)
	return rows
}

export const useDataStore = defineStore('data', {
	state: () => ({
		loading: {},
		rows: {},
		rowPages: {},
		rowItems: {},
		rowLinks: {},
		// Columns of a table or view, by source key
		schemas: {},
		// Sources registered under a name, kept across clearState
		types: {},
		columns: {},
		publicToken: null,
		relations: {},
		relationsLoading: {},
		// How often rows of each table changed through the store, so what shows them reads again
		rowChanges: {},
		rowChangesTotal: 0,
	}),

	getters: {
		getColumns: (state) => (isView, elementId) => {
			const stateId = typeof elementId === 'string' && elementId.startsWith('public-') ? elementId : genStateKey(isView, elementId)
			return state.columns[stateId] ?? []
		},
		getRows: (state) => (isView, elementId) => {
			const stateId = typeof elementId === 'string' && elementId.startsWith('public-') ? elementId : genStateKey(isView, elementId)
			return state.rows[stateId] ?? []
		},
		hasRows: (state) => (isView, elementId) => {
			const stateId = typeof elementId === 'string' && elementId.startsWith('public-') ? elementId : genStateKey(isView, elementId)
			return Object.hasOwn(state.rows, stateId)
		},
		getRelations: (state) => (columnId) => {
			if (state.relations[columnId] === undefined) {
				state.relations[columnId] = {}
			}
			return state.relations[columnId]
		},
		/**
		 * A number that grows each time a row of the table changes through the store; for an
		 * unknown table, each time any row changes.
		 *
		 * @param {object} state the store state
		 * @return {(tableId: number|null) => number} the count
		 */
		rowChangesOf: (state) => (tableId) => tableId === null || tableId === undefined ? state.rowChangesTotal : (state.rowChanges[tableId] ?? 0),
		getRelationsLoading: (state) => (isView, elementId) => {
			const stateId = genStateKey(isView, elementId)
			return state.relationsLoading[stateId] === true
		},
	},

	actions: {
		clearState() {
			this.loading = {}
			this.columns = {}
			this.rows = {}
			this.rowPages = {}
			this.rowItems = {}
			this.rowLinks = {}
			rowPageRequests.clear()
			this.schemas = {}
			schemaRequests.clear()
			this.publicToken = null
			this.relations = {}
			this.relationsLoading = {}
		},

		setPublicToken(token) {
			this.publicToken = token
		},

		// COLUMNS
		async getColumnsFromBE({ tableId, viewId, quiet = false }) {
			const stateId = genStateKey(!!(viewId), viewId ?? tableId)
			if (!quiet) {
				this.loading[stateId] = true
			}
			let res = null

			let data = null
			try {
				if (tableId && viewId) {
					// All table columns with the settings of the view, for who manages it; api/2 has no such read
					res = await axios.get(generateUrl('/apps/tables/api/1/tables/' + tableId + '/columns') + '?viewId=' + viewId)
					data = res.data
				} else if (isFederatedNode(!tableId, viewId ?? tableId)) {
					// api/2 does not serve federated tables and views
					res = await axios.get(generateUrl(tableId ? '/apps/tables/api/1/tables/' + tableId + '/columns' : '/apps/tables/api/1/views/' + viewId + '/columns'))
					data = res.data
				} else if (tableId || viewId) {
					res = await sharedRead(generateOcsUrl(tableId ? '/apps/tables/api/2/columns/table/' + tableId : '/apps/tables/api/2/columns/view/' + viewId))
					data = res.data?.ocs?.data
				}
				if (!Array.isArray(data)) {
					if (!quiet) {
						displayError(new Error('Expected array, but is not'), 'Format for loaded columns not valid.')
					}
					return []
				}
			} catch (e) {
				if (!quiet) {
					displayError(e, t('tables', 'Could not load columns.'))
				}
				return []
			}

			const columns = data.map(col => parseCol(col))
			if (!quiet) {
				this.loading[stateId] = false
			}
			return columns
		},

		async loadViewWithColumnSettings(view) {
			if (!view || Array.isArray(view.columnSettings)) {
				return view
			}

			const cachedView = useTablesStore().getView(parseInt(view.id))
			if (cachedView && Array.isArray(cachedView.columnSettings)) {
				return { ...view, ...cachedView }
			}

			try {
				const res = await axios.get(generateUrl('/apps/tables/view/' + view.id))
				return { ...view, ...res.data }
			} catch (e) {
				displayError(e, t('tables', 'Could not load view.'))
				return view
			}
		},

		async loadColumnsFromBE({ view, tableId }) {
			const viewWithColumnSettings = await this.loadViewWithColumnSettings(view)
			let allColumns = await this.getColumnsFromBE({ tableId, viewId: viewWithColumnSettings?.id })
			if (viewWithColumnSettings) {
				// Meta columns aren't real DB columns, so they never come back
				// from the fetch above -- append any this view has settings for.
				const columnSettingsMap = viewWithColumnSettings.columnSettings?.reduce((acc, item) => {
					acc[item.columnId] = item
					return acc
				}, {}) ?? {}
				allColumns = allColumns.concat(MetaColumns.filter(col => columnSettingsMap[col.id]))

				// Real columns carry their own order via viewColumnInformation;
				// meta columns fall back to columnSettingsMap since they were
				// just concatenated above and never went through server-side
				// enhancement.
				allColumns = allColumns.sort((a, b) => {
					const orderA = a.viewColumnInformation?.order ?? columnSettingsMap[a.id]?.order ?? Number.MAX_SAFE_INTEGER
					const orderB = b.viewColumnInformation?.order ?? columnSettingsMap[b.id]?.order ?? Number.MAX_SAFE_INTEGER
					return orderA - orderB
				})
			} else {
				// no view: keep the backend-ordered result (ColumnService::findAllByTable already applies columnOrder)
			}
			const stateId = genStateKey(!!(viewWithColumnSettings?.id), viewWithColumnSettings?.id ?? tableId)
			this.columns[stateId] = allColumns
			return true
		},

		async loadPublicColumnsFromBE({ token }) {
			const stateId = 'public-' + token
			this.loading[stateId] = true
			let res = null

			try {
				res = await axios.get(generateOcsUrl('/apps/tables/api/2/public/' + token + '/columns'))
				if (!res?.data?.ocs?.data || !Array.isArray(res.data.ocs.data)) {
					throw new Error('Expected array')
				}
			} catch (e) {
				displayError(e, t('tables', 'Could not load columns.'))
				return []
			}
			const columns = [...res.data.ocs.data]
				.sort((a, b) => {
					const orderA = a.viewColumnInformation?.order ?? Number.MAX_SAFE_INTEGER
					const orderB = b.viewColumnInformation?.order ?? Number.MAX_SAFE_INTEGER
					return orderA - orderB
				})
				.map(col => parseCol(col))
			this.columns[stateId] = columns
			this.loading[stateId] = false
			return columns
		},

		async insertNewColumn({ isView, elementId, data }) {
			const stateId = genStateKey(isView, elementId)
			this.loading[stateId] = true
			let res = null

			try {
				res = await axios.post(generateUrl('/apps/tables/api/1/columns'), data)
			} catch (e) {
				displayError(e, t('tables', 'Could not insert column.'))
				return false
			}

			this.dropSchemas()
			if (stateId) {
				this.columns[stateId].push(parseCol(res.data))
				this.loading[stateId] = false
			}
			return true
		},

		async updateColumn({ id, isView, elementId, data }) {
			data.selectionOptions = JSON.stringify(data.selectionOptions)
			data.usergroupDefault = JSON.stringify(data.usergroupDefault)
			let res = null

			try {
				res = await axios.put(generateUrl('/apps/tables/api/1/columns/' + id), data)
			} catch (e) {
				displayError(e, t('tables', 'Could not update column.'))
				return false
			}

			this.dropSchemas()
			const stateId = genStateKey(isView, elementId)
			if (stateId && this.columns[stateId]) {
				const col = parseCol(res.data)
				this.columns[stateId] = this.columns[stateId].map(c => c.id === col.id ? col : c)
			}

			return true
		},

		async removeColumn({ id, isView, elementId }) {
			try {
				await axios.delete(generateUrl('/apps/tables/api/1/columns/' + id))
			} catch (e) {
				displayError(e, t('tables', 'Could not remove column.'))
				return false
			}

			this.dropSchemas()
			const stateId = genStateKey(isView, elementId)
			if (stateId && this.columns[stateId]) {
				const filteredColumns = this.columns[stateId].filter(c => c.id !== id)
				this.columns[stateId] = filteredColumns
			}

			return true
		},

		// RELATIONS
		async loadRelationsFromBE({ tableId, viewId, force = false }) {
			const stateId = genStateKey(!!(viewId), viewId ?? tableId)

			// prevent double-loading
			if (this.relationsLoading[stateId] === true || (this.relationsLoading[stateId] === false && !force)) {
				return
			}

			this.relationsLoading[stateId] = true

			let res = null

			try {
				if (viewId) {
					res = await axios.get(generateUrl('/apps/tables/api/1/views/' + viewId + '/relations'))
				} else {
					res = await axios.get(generateUrl('/apps/tables/api/1/tables/' + tableId + '/relations'))
				}
			} catch (e) {
				displayError(e, t('tables', 'Could not load relation data.'))
				this.relationsLoading[stateId] = false
				return {}
			}

			Object.entries(res.data).forEach(([columnId, relations]) => {
				this.relations[columnId] = relations
			})
			this.relationsLoading[stateId] = false
		},

		// ROWS
		syncElementRowsCount({ isView, elementId }) {
			const stateId = genStateKey(isView, elementId)
			const count = (this.rows[stateId] ?? []).length
			useTablesStore().setElementRowsCount({ isView, elementId, count })
		},

		refreshTableViewCounts(tableId) {
			if (!tableId) {
				return
			}
			const table = useTablesStore().getTable(tableId)
			if (!table || !canManageTable(table)) {
				return
			}
			const existingTimer = viewCountRefreshTimers.get(tableId)
			if (existingTimer) {
				clearTimeout(existingTimer)
			}
			viewCountRefreshTimers.set(tableId, setTimeout(() => {
				viewCountRefreshTimers.delete(tableId)
				useTablesStore().refreshViewsRowsCount({ tableId })
			}, VIEW_COUNT_REFRESH_DELAY))
		},

		/**
		 * One page of rows for the server-paged table view, read through the row page cache.
		 *
		 * @param {object} params The source and page
		 * @param {number} params.tableId The id of the table, when no view is open
		 * @param {number} params.viewId The id of the view, if one is open
		 * @param {object} params.request See rowsListingParams
		 * @param {boolean} params.force Read from the server even when the page is cached
		 * @return {Promise<object|null>} The page ({ rows, total, page, pages, limit }) or null on an error
		 */
		async loadRowsPageFromBE({ tableId, viewId, request, force = false }) {
			const isView = !!(viewId)
			const stateId = genStateKey(isView, viewId ?? tableId)
			this.loading[stateId] = true
			try {
				const query = rowsListingParams(request)
				const page = await this.fetchRowPage({ isView, elementId: viewId ?? tableId, query, force })
				if (page === null) {
					return null
				}
				this.rows[stateId] = page.results ?? []
				return {
					rows: this.rows[stateId],
					total: page.total ?? 0,
					page: page.page ?? 1,
					pages: page.pages ?? 0,
					limit: page.limit ?? query.limit,
				}
			} finally {
				this.loading[stateId] = false
			}
		},

		/**
		 * Registers a table or view under a name, so consumers ask for the name instead of the ids.
		 *
		 * @param {string} name The name consumers use
		 * @param {object} source The source
		 * @param {boolean} source.isView Whether the source is a view
		 * @param {number} source.elementId The id of the table or view
		 */
		registerType(name, { isView, elementId }) {
			this.types[name] = { isView: !!isView, elementId }
		},

		/**
		 * The columns of a table or view, from the cache when they were read before.
		 * Two calls while the read runs share it.
		 *
		 * @param {object} params The source, by registered name or by ids
		 * @param {string} [params.type] A name given to registerType
		 * @param {boolean} [params.isView] Whether the source is a view
		 * @param {number} [params.elementId] The id of the table or view
		 * @param {boolean} [params.force] Read from the server even when the columns are cached
		 * @return {Promise<Array|null>} The parsed columns, or null on an error or an unknown name
		 */
		async fetchSchema({ type = null, isView = false, elementId = null, force = false }) {
			const source = type !== null ? this.types[type] : { isView: !!isView, elementId }
			if (!source || source.elementId === null || source.elementId === undefined) {
				return null
			}
			const key = (source.isView ? 'views' : 'tables') + '/' + source.elementId
			if (!force && this.schemas[key]) {
				return this.schemas[key]
			}
			if (!force && schemaRequests.has(key)) {
				return schemaRequests.get(key)
			}
			const request = axios.get(generateOcsUrl('/apps/tables/api/2/columns/' + (source.isView ? 'view' : 'table') + '/' + source.elementId))
				.then(res => {
					const columns = (res.data.ocs.data ?? []).map(col => parseCol(col))
					if (schemaRequests.get(key) === request) {
						this.schemas[key] = columns
					}
					return columns
				})
				.catch(e => {
					displayError(e, t('tables', 'Could not load columns.'))
					return null
				})
				.finally(() => {
					if (schemaRequests.get(key) === request) {
						schemaRequests.delete(key)
					}
				})
			schemaRequests.set(key, request)
			return request
		},

		/**
		 * Drops every cached schema, also those still being read. A column change can reach
		 * the views of its table, and a view's table is not always known here.
		 */
		dropSchemas() {
			this.schemas = {}
			schemaRequests.clear()
		},

		/**
		 * One page of the rows listing (api/2), from the cache when it holds the same source and query.
		 * Two calls for the same page while its request runs share that request.
		 *
		 * @param {object} params The source and query
		 * @param {boolean} params.isView Whether the source is a view
		 * @param {number} params.elementId The id of the table or view
		 * @param {object} params.query The parameters of the rows listing
		 * @param {boolean} params.force Read from the server even when the page is cached
		 * @return {Promise<object|null>} The page ({ results, total, page, pages, ... }) or null on an error
		 */
		async fetchRowPage({ isView, elementId, query = {}, force = false }) {
			const key = rowPageKey(isView, elementId, query)
			if (!force && this.rowPages[key]) {
				return this.rowPages[key].page
			}
			if (!force && rowPageRequests.has(key)) {
				return rowPageRequests.get(key)
			}

			const tableId = isView ? (useTablesStore().getView(elementId)?.tableId ?? null) : elementId
			const request = axios.get(generateOcsUrl('/apps/tables/api/2/' + (isView ? 'views' : 'tables') + '/' + elementId + '/rows'), { params: query })
				.then(res => {
					const page = res.data.ocs.data
					if (rowPageRequests.get(key) === request) {
						this.rowPages[key] = { isView, elementId, tableId, page }
						for (const row of page.results ?? []) {
							const rowId = row.id ?? row['@self']?.id
							if (rowId !== undefined) {
								this.rowItems[rowItemKey(isView, elementId, rowId)] = row
							}
						}
					}
					return page
				})
				.catch(e => {
					displayError(e, t('tables', 'Could not load rows.'))
					return null
				})
				.finally(() => {
					if (rowPageRequests.get(key) === request) {
						rowPageRequests.delete(key)
					}
				})
			rowPageRequests.set(key, request)
			return request
		},

		/**
		 * One row by its id, from the cache when a page or an earlier read brought it.
		 *
		 * @param {object} params The source and row
		 * @param {boolean} params.isView Whether the source is a view
		 * @param {number} params.elementId The id of the table or view the row is read through
		 * @param {number} params.rowId The id of the row
		 * @param {boolean} params.force Read from the server even when the row is cached
		 * @return {Promise<object|null>}
		 */
		async fetchRowItem({ isView, elementId, rowId, force = false }) {
			const key = rowItemKey(isView, elementId, rowId)
			if (!force && this.rowItems[key]) {
				return this.rowItems[key]
			}
			try {
				const res = await axios.get(generateOcsUrl('/apps/tables/api/2/' + (isView ? 'views' : 'tables') + '/' + elementId + '/rows/' + rowId))
				this.rowItems[key] = res.data.ocs.data
				return this.rowItems[key]
			} catch (e) {
				// a row the user may not read, or that is gone, is no error to report
				if (![403, 404].includes(e?.response?.status)) {
					displayError(e, t('tables', 'Could not load row.'))
				}
				return null
			}
		},

		/**
		 * Reads the rows that the relation cells of some rows point at, through the row cache.
		 * A row read before, or brought by a page, costs no request.
		 *
		 * @param {object} params The rows and their columns
		 * @param {Array} params.rows Rows in the cells shape ({ id, data: [{ columnId, value }] })
		 * @param {Array} params.columns The columns of those rows, as fetchSchema answers them
		 * @return {Promise<object>} By relation column id, then by referenced row id, the row or null
		 */
		async resolveReferences({ rows, columns }) {
			const targets = {}
			for (const column of columns ?? []) {
				const settings = column.customSettings ?? {}
				if (column.type === 'relation' && settings.targetId && ['table', 'view'].includes(settings.relationType)) {
					targets[column.id] = { isView: settings.relationType === 'view', elementId: Number(settings.targetId) }
				}
			}
			const resolved = {}
			const reads = []
			for (const row of rows ?? []) {
				for (const cell of row.data ?? []) {
					const target = targets[cell.columnId]
					const rowId = Number(cell.value)
					if (!target || cell.value === null || cell.value === '' || !Number.isInteger(rowId)) {
						continue
					}
					resolved[cell.columnId] = resolved[cell.columnId] ?? {}
					if (rowId in resolved[cell.columnId]) {
						continue
					}
					resolved[cell.columnId][rowId] = null
					reads.push(this.fetchRowItem({ ...target, rowId }).then(found => {
						resolved[cell.columnId][rowId] = found
					}))
				}
			}
			await Promise.all(reads)
			return resolved
		},

		/**
		 * Drops the cached pages of a table and of every view on it, also those still being read.
		 * A page of a view whose table is not known is dropped as well.
		 *
		 * @param {number} tableId The id of the table whose rows changed
		 */
		invalidateRowPages(tableId) {
			for (const key of [...Object.keys(this.rowPages), ...rowPageRequests.keys()]) {
				const cached = this.rowPages[key]
				const sourceTableId = cached ? cached.tableId : this.rowPageTableId(key)
				if (sourceTableId === null || sourceTableId === tableId) {
					delete this.rowPages[key]
					rowPageRequests.delete(key)
				}
			}
			// rows read with those pages may have been changed by others since
			for (const key of Object.keys(this.rowItems)) {
				const sourceTableId = this.rowPageTableId(key)
				if (sourceTableId === null || sourceTableId === tableId) {
					delete this.rowItems[key]
				}
			}
		},

		rowPageTableId(key) {
			const [collection, id] = key.split('?')[0].split('/')
			const elementId = Number(id)
			return collection === 'views' ? (useTablesStore().getView(elementId)?.tableId ?? null) : elementId
		},

		/**
		 * Updates the cache after a row was created, changed or deleted through the store.
		 *
		 * @param {object} params The change
		 * @param {boolean} params.isView Whether the change went through a view
		 * @param {number} params.elementId The id of the table or view
		 * @param {number} params.rowId The id of the row
		 * @param {object|null} params.row The row as the server returned it, null after a delete
		 */
		rowChanged({ isView, elementId, rowId, row }) {
			const tableId = row?.tableId ?? (isView ? (useTablesStore().getView(elementId)?.tableId ?? null) : elementId)
			this.rowChangesTotal++
			if (tableId !== null) {
				this.rowChanges[tableId] = (this.rowChanges[tableId] ?? 0) + 1
			}
			if (rowId != null) {
				for (const key of Object.keys(this.rowItems)) {
					if (key.endsWith('/' + rowId)) {
						delete this.rowItems[key]
					}
				}
			}
			if (tableId === null) {
				for (const key of Object.keys(this.rowPages)) {
					delete this.rowPages[key]
				}
				rowPageRequests.clear()
			} else {
				this.invalidateRowPages(tableId)
			}
			// the row the server just returned is current, so it stays cached after the invalidation
			if (row && rowId != null) {
				this.rowItems[rowItemKey(isView, elementId, rowId)] = row
			} else if (!row) {
				delete this.rowLinks[rowId]
			}
		},

		async loadRowsFromBE({ tableId, viewId }) {
			const stateId = genStateKey(!!(viewId), viewId ?? tableId)
			this.loading[stateId] = true
			let res = null

			let rows = null
			try {
				if (isFederatedNode(!!viewId, viewId ?? tableId)) {
					// api/2 does not serve federated tables and views
					res = await axios.get(generateUrl(viewId ? '/apps/tables/row/view/' + viewId : '/apps/tables/row/table/' + tableId))
					rows = res.data
				} else {
					rows = await readAllRows(!!viewId, viewId ?? tableId)
				}
			} catch (e) {
				displayError(e, t('tables', 'Could not load rows.'))
				return false
			}

			this.rows[stateId] = rows
			this.loading[stateId] = false
			this.syncElementRowsCount({ isView: !!viewId, elementId: viewId ?? tableId })
			return true
		},

		async loadPublicRowsFromBE({ token }) {
			const stateId = 'public-' + token
			this.loading[stateId] = true
			let res

			try {
				res = await axios.get(generateOcsUrl('/apps/tables/api/2/public/' + token + '/rows'))
			} catch (e) {
				return false
			}

			this.rows[stateId] = res.data.ocs.data
			this.loading[stateId] = false
			return true
		},

		removeRows({ isView, elementId }) {
			const stateId = genStateKey(isView, elementId)
			this.rows[stateId] = []
		},

		async updateRow({ id, isView, elementId, data }) {
			let res = null
			const viewId = isView ? elementId : null
			const nodeCollection = isView ? 'views' : 'tables'

			try {
				res = await axios.put(generateOcsUrl('apps/tables/api/2/' + nodeCollection + '/' + elementId + '/rows/' + id), { data })
			} catch (e) {
				if (e?.response?.status === 404) {
					showError(t('tables', 'Outdated data. View is reloaded'))
					await this.loadRowsFromBE({ tableId: isView ? null : elementId, viewId })
				} else if (e?.response?.status === 423) {
					showError(lockedRowMessage(e.response.data?.ocs?.data?.lock))
				} else {
					displayError(e, t('tables', 'Could not update row.'))
				}
				return false
			}

			this.rowChanged({ isView, elementId, rowId: id, row: res.data.ocs.data })
			const stateId = genStateKey(isView, elementId)
			if (stateId && this.rows[stateId]) {
				const row = res.data.ocs.data
				const updatedRows = this.rows[stateId].map(r => r.id === row.id ? row : r)
				this.rows[stateId] = updatedRows
				await this.removeRowIfNotInView({ rowId: row?.id, viewId, stateId })
				this.syncElementRowsCount({ isView, elementId })
				if (!isView) {
					this.refreshTableViewCounts(elementId)
				}
			}

			return true
		},

		async updatePublicRow({ token, rowId, data }) {
			let res = null
			try {
				res = await axios.put(generateOcsUrl('/apps/tables/api/2/public/' + token + '/rows/' + rowId), { data })
			} catch (e) {
				if (e?.response?.status === 423) {
					showError(lockedRowMessage(e.response.data?.ocs?.data?.lock))
					return false
				}
				displayError(e, t('tables', 'Could not update row.'))
				return false
			}
			const stateId = 'public-' + token
			if (this.rows[stateId]) {
				const row = res?.data?.ocs?.data
				this.rows[stateId] = this.rows[stateId].map(r => r.id === rowId ? row : r)
			}
			return true
		},

		async insertNewRow({ viewId, tableId, data }) {
			let res = null

			try {
				const collection = viewId == null ? 'tables' : 'views'
				const nodeId = viewId == null ? tableId : viewId
				res = await axios.post(generateOcsUrl('/apps/tables/api/2/' + collection + '/' + nodeId + '/rows'), { data })
			} catch (e) {
				displayError(e, t('tables', 'Could not insert row.'))
				return false
			}

			const insertedRow = res?.data?.ocs?.data
			this.rowChanged({ isView: viewId != null, elementId: viewId ?? tableId, rowId: insertedRow?.id, row: insertedRow })
			const stateId = genStateKey(!!(viewId), viewId ?? tableId)
			if (stateId && this.rows[stateId]) {
				const row = res?.data?.ocs?.data
				const newIndex = this.rows[stateId].length
				this.rows[stateId][newIndex] = row
				await this.removeRowIfNotInView({ rowId: row?.id, viewId, stateId })
				this.syncElementRowsCount({ isView: !!viewId, elementId: viewId ?? tableId })
				const tablesStore = useTablesStore()
				const parentTableId = viewId ? (row?.tableId ?? tablesStore.getView(viewId)?.tableId) : tableId
				if (viewId && parentTableId) {
					tablesStore.addToTableRowsCount({ tableId: parentTableId, delta: 1 })
				}
				if (!viewId) {
					this.refreshTableViewCounts(tableId)
				}
			}

			return true
		},

		async insertPublicRow({ token, data }) {
			let res = null

			try {
				res = await axios.post(generateOcsUrl('/apps/tables/api/2/public/' + token + '/rows'), { data })
			} catch (e) {
				displayError(e, t('tables', 'Could not insert row.'))
				return false
			}

			const stateId = 'public-' + token
			if (this.rows[stateId]) {
				const row = res?.data?.ocs?.data
				const newIndex = this.rows[stateId].length
				this.rows[stateId][newIndex] = row
			}

			return true
		},

		async removeRow({ rowId, isView, elementId }) {
			const viewId = isView ? elementId : null
			const nodeCollection = isView ? 'views' : 'tables'
			try {
				await axios.delete(generateOcsUrl('apps/tables/api/2/' + nodeCollection + '/' + elementId + '/rows/' + rowId))
			} catch (e) {
				if (e?.response?.status === 404) {
					showError(t('tables', 'Outdated data. View is reloaded'))
					await this.loadRowsFromBE({ tableId: isView ? null : elementId, viewId })
				} else {
					displayError(e, t('tables', 'Could not remove row.'))
				}
				return false
			}

			this.rowChanged({ isView, elementId, rowId, row: null })
			const stateId = genStateKey(isView, elementId)
			if (stateId && this.rows[stateId]) {
				const filteredRows = this.rows[stateId].filter(r => r.id !== rowId)
				this.rows[stateId] = filteredRows
				this.syncElementRowsCount({ isView, elementId })
				const tablesStore = useTablesStore()
				const parentTableId = viewId ? tablesStore.getView(viewId)?.tableId : elementId
				if (viewId && parentTableId) {
					tablesStore.addToTableRowsCount({ tableId: parentTableId, delta: -1 })
				}
				if (!isView) {
					this.refreshTableViewCounts(elementId)
				}
			}
			return true
		},

		async removePublicRow({ token, rowId }) {
			try {
				await axios.delete(generateOcsUrl('/apps/tables/api/2/public/' + token + '/rows/' + rowId))
			} catch (e) {
				displayError(e, t('tables', 'Could not remove row.'))
				return false
			}
			const stateId = 'public-' + token
			if (this.rows[stateId]) {
				const filteredRows = this.rows[stateId].filter(r => r.id !== rowId)
				this.rows[stateId] = filteredRows
			}
			return true
		},

		/**
		 * Reads one row of a table through api/2.
		 *
		 * @param {{tableId: number, rowId: number}} target the row
		 * @return {Promise<object|null>} the row, or null when the user cannot read it or it does not exist
		 */
		async loadRowFromBE({ tableId, rowId }) {
			try {
				const res = await axios.get(generateOcsUrl('apps/tables/api/2/tables/' + tableId + '/rows/' + rowId))
				return res.data.ocs.data
			} catch (e) {
				if (e?.response?.status !== 404 && e?.response?.status !== 403) {
					displayError(e, t('tables', 'Could not load the row.'))
				}
				return null
			}
		},

		async checkRowInView({ rowId, viewId }) {
			try {
				const res = await axios.get(generateUrl('/apps/tables/view/{viewId}/row/{rowId}/present', { viewId, rowId }))
				return res.data.present
			} catch (e) {
				showError(t('tables', 'Could not verify row. View is reloaded'))
				await this.loadRowsFromBE({ viewId })
			}
		},

		async removeRowIfNotInView({ rowId, viewId, stateId }) {
			if (!rowId || !viewId) {
				return
			}

			const rowInView = await this.checkRowInView({ rowId, viewId })
			if (rowInView === false) {
				emit('tables:row:animate')
				this.rows[stateId] = this.rows[stateId].filter(r => r.id !== rowId)
			}
		},

		seedRows({ isView, elementId, rows }) {
			const stateId = genStateKey(isView, elementId)
			if (stateId) {
				this.rows[stateId] = rows
			}
		},
	},

})
