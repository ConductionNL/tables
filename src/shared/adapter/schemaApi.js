/*!
 * SPDX-FileCopyrightText: 2026 Nextcloud GmbH and Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

import axios from '@nextcloud/axios'
import { generateOcsUrl } from '@nextcloud/router'
import { columnRequestFields } from './columnRequestFields.js'

/**
 * A table still holds rows, so deleting it would delete them too.
 */
export class TableHasRowsError extends Error {
	/**
	 * @param {number} rowCount How many rows the delete would remove
	 */
	constructor(rowCount) {
		super('The table still holds rows.')
		this.name = 'TableHasRowsError'
		this.rowCount = Number(rowCount) || 0
	}
}

/**
 * Deletes a table. A table with rows is refused until the caller passes `deleteRows`
 * after the user has seen how many rows go with it; never pass it on the first call.
 *
 * @param {{id: number, rowsCount?: number}} table The table as loaded
 * @param {{deleteRows?: boolean}} [options] Options
 * @return {Promise<object>} The deleted table
 * @throws {TableHasRowsError} When the table holds rows and deleteRows was not given
 */
export async function deleteSchema(table, options = {}) {
	if ((table.rowsCount ?? 0) > 0 && !options.deleteRows) {
		throw new TableHasRowsError(table.rowsCount)
	}
	const res = await axios.delete(generateOcsUrl(`/apps/tables/api/2/tables/${table.id}`))
	return res.data.ocs.data
}

/**
 * Saving would remove columns, and with them their value in every row.
 */
export class ColumnsRemovalError extends Error {
	/**
	 * @param {Array<{id: number, title: string}>} columns The columns the save would remove
	 */
	constructor(columns) {
		super('The save removes columns and their values.')
		this.name = 'ColumnsRemovalError'
		this.columns = columns
	}
}

/**
 * Someone changed a column after it was loaded; saving would overwrite that change.
 */
export class SchemaConflictError extends Error {
	/**
	 * @param {Array<object>} columns The columns as they are on the server now
	 */
	constructor(columns) {
		super('A column changed since it was loaded.')
		this.name = 'SchemaConflictError'
		this.columns = columns
	}
}

/**
 * Some requests of a save failed; the others were written.
 */
export class SchemaSaveError extends Error {
	/**
	 * @param {{created: Array, updated: Array, removed: Array}} saved The columns as the server answered the requests that succeeded
	 * @param {Array<{action: 'created'|'updated'|'removed', column: object, error: Error}>} failed The changes that were not saved
	 */
	constructor(saved, failed) {
		super('Not every change of the columns was saved.')
		this.name = 'SchemaSaveError'
		this.saved = saved
		this.failed = failed
	}
}

// Fields the server keeps itself; a save never sends them
const SERVER_FIELDS = ['id', 'tableId', 'createdAt', 'createdBy', 'createdByDisplayName', 'lastEditAt', 'lastEditBy', 'lastEditByDisplayName', 'type']

function changedFields(column, loaded) {
	const changes = {}
	for (const [key, value] of Object.entries(column)) {
		if (!SERVER_FIELDS.includes(key) && JSON.stringify(value) !== JSON.stringify(loaded[key])) {
			changes[key] = value
		}
	}
	return changes
}

function columnUrl(path) {
	return generateOcsUrl(`/apps/tables/api/2/columns/${path}`)
}

/**
 * Saves the columns of a table against the columns as they were loaded, through the api/2
 * column routes: removed columns are deleted, changed ones send only what changed, and new
 * ones (without an id) are created.
 *
 * Nothing is written when a changed or removed column was edited on the server since it was
 * loaded (SchemaConflictError), or when columns would be removed and `confirmRemovals` was
 * not given after the user saw which (ColumnsRemovalError).
 *
 * Changes are sent in the order update, create, remove, each in its own request. A failed
 * request does not stop the others; afterwards SchemaSaveError says which were saved and which not.
 *
 * @param {{id: number}} table The table
 * @param {Array<object>} columns The columns as edited, in the api/2 column shape
 * @param {Array<object>} loaded The columns as they were loaded
 * @param {{confirmRemovals?: boolean}} [options] Options
 * @return {Promise<{created: Array, updated: Array, removed: Array}>} The columns as the server answered
 * @throws {ColumnsRemovalError|SchemaConflictError|SchemaSaveError}
 */
export async function saveSchema(table, columns, loaded, options = {}) {
	const loadedById = new Map(loaded.map(column => [column.id, column]))
	const keptIds = new Set(columns.filter(column => column.id !== undefined && column.id !== null).map(column => column.id))
	const removals = loaded.filter(column => !keptIds.has(column.id))
	const updates = columns
		.filter(column => loadedById.has(column.id))
		.map(column => ({ column, changes: changedFields(column, loadedById.get(column.id)) }))
		.filter(({ changes }) => Object.keys(changes).length > 0)
	const creations = columns.filter(column => column.id === undefined || column.id === null)

	if (removals.length > 0 && !options.confirmRemovals) {
		throw new ColumnsRemovalError(removals.map(({ id, title }) => ({ id, title })))
	}

	const touched = [...removals, ...updates.map(({ column }) => loadedById.get(column.id))]
	const current = await Promise.all(touched.map(column => axios.get(columnUrl(column.id)).then(res => res.data.ocs.data)))
	const conflicts = current.filter((column, index) => column.lastEditAt !== touched[index].lastEditAt)
	if (conflicts.length > 0) {
		throw new SchemaConflictError(conflicts)
	}

	const result = { created: [], updated: [], removed: [] }
	const failed = []
	const run = async (action, column, request) => {
		try {
			result[action].push((await request()).data.ocs.data)
		} catch (error) {
			failed.push({ action, column, error })
		}
	}
	// Removals go last: a failed removal leaves the other changes saved
	for (const { column, changes } of updates) {
		await run('updated', column, () => axios.put(columnUrl(`${column.type}/${column.id}`), columnRequestFields(changes)))
	}
	for (const column of creations) {
		const { type, ...fields } = column
		await run('created', column, () => axios.post(columnUrl(type), { ...columnRequestFields(fields), baseNodeId: table.id, baseNodeType: 'table' }))
	}
	for (const column of removals) {
		await run('removed', column, () => axios.delete(columnUrl(column.id)))
	}
	if (failed.length > 0) {
		throw new SchemaSaveError(result, failed)
	}
	return result
}
