/*!
 * SPDX-FileCopyrightText: 2026 Nextcloud GmbH and Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

import axios from '@nextcloud/axios'
import { emit } from '@nextcloud/event-bus'
import { generateOcsUrl, generateUrl } from '@nextcloud/router'
import { useTablesStore } from '../../../store/store.js'
import { parseCol } from '../../../shared/components/ncTable/mixins/columnParser.js'
import { isMultiRelation, relationTargetsOf, relationValueAfter, rowDestination } from './listWidgetCells.js'

export * from './listWidgetCells.js'

// Column reads on their way, by source, so widgets on one source that load together read once
const columnReads = new Map()

/**
 * @param {{type: string, id: number}} target the table or view
 * @return {Promise<Array>} the columns of the table or view the viewer may read
 */
export function fetchColumns(target) {
	const nodeType = target.type === 'view' ? 'view' : 'table'
	const key = nodeType + '/' + target.id
	if (!columnReads.has(key)) {
		const read = axios.get(generateOcsUrl('/apps/tables/api/2/columns/{nodeType}/{nodeId}', { nodeType, nodeId: target.id }))
			.then(response => response.data.ocs.data)
			.finally(() => columnReads.delete(key))
		columnReads.set(key, read)
	}
	return columnReads.get(key)
}

/**
 * Opens a row of a list widget: in the detail page of its table when the application has one,
 * otherwise at the row's address on the page, in the row modal the table views use.
 *
 * @param {object} router the router
 * @param {object} route the current route
 * @param {{type: string, id: number}} target the table or view
 * @param {object} row the row of the listing
 * @param {Array} columns the columns of the source
 * @param {((row: {isView: boolean, elementId: number, rowId: number}) => object|null)|null} rowLink the detail page route of a row, as the grid page provides it
 */
export async function openRow(router, route, target, row, columns, rowLink = null) {
	const { location, isDetailPage } = rowDestination(route, target, row.id, rowLink)
	await router.push(location).catch(() => {})
	if (isDetailPage) {
		return
	}
	const store = useTablesStore()
	const isView = target.type === 'view'
	// The dialog reads the user's rights from the table or view, so it is in the store first
	try {
		await (isView ? store.loadContextView({ id: target.id }) : store.loadContextTable({ id: target.id }))
	} catch (e) {
		// without it the dialog shows the row read only
	}
	emit('tables:row:edit', {
		// the row's address was pushed here, so closing the dialog goes back
		routePushed: true,
		row,
		columns: columns.map(parseCol),
		isView,
		element: isView ? store.getView(target.id) : store.getTable(target.id),
	})
}

/**
 * @param {number} rowId the row
 * @return {Promise<{id: number, tableId: number, data: Array}>} the row, when the viewer may read it
 */
export async function fetchRow(rowId) {
	const response = await axios.get(generateUrl('/apps/tables/api/1/rows/' + rowId))
	return response.data
}

/**
 * Add a target to the relation cell of a row, or remove one, through the ordinary row update
 * of the table that holds the relation column, which needs the right to update its rows. The
 * cell is read first, so the other targets of a relation with several are kept.
 *
 * @param {{id: number, tableId: number, customSettings: (object|string|null)}} column the relation column
 * @param {number} rowId the row whose cell is written
 * @param {{add: (number|undefined), remove: (number|undefined)}} change the target to add or to remove
 * @return {Promise<object>} the updated row
 */
export async function writeRelation(column, rowId, change) {
	const row = await fetchRow(rowId)
	const value = relationValueAfter(relationTargetsOf(row, column), isMultiRelation(column), change)
	const url = generateOcsUrl(`/apps/tables/api/2/tables/${column.tableId}/rows/${rowId}`)
	const response = await axios.put(url, { data: { [column.id]: value } })
	return response.data.ocs.data
}
