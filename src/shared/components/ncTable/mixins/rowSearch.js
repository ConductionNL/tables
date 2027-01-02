/*!
 * SPDX-FileCopyrightText: 2026 Nextcloud GmbH and Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

import {
	TYPE_META_CREATED_AT,
	TYPE_META_CREATED_BY,
	TYPE_META_ID,
	TYPE_META_UPDATED_AT,
	TYPE_META_UPDATED_BY,
} from '../../../constants.ts'
import { MetaColumns } from './metaColumns.js'
import { MagicFields } from './magicFields.js'
import { FilterIds, getFiltersForColumn } from './filter.js'

/**
 * Notes on a filter the value its magic fields stand for, such as the user for @me.
 *
 * @param {object} filter A filter of the view setting
 */
function addMagicFieldsValues(filter) {
	if (FilterIds.ContainsItem === filter.operator.id) {
		return
	}

	Object.values(MagicFields).forEach(field => {
		const newFilterValue = filter.value.replace('@' + field.id, field.replace)
		if (filter.value !== newFilterValue) {
			filter.magicValuesEnriched = newFilterValue
		}
	})
}

/**
 * The rows that match the search string and the filters of a view setting. Marks the cells
 * that matched, for highlighting.
 *
 * @param {Array} rows The rows
 * @param {Array} columns The parsed columns of the table
 * @param {object} viewSetting The view setting with searchString and filter
 * @return {Array} The matching rows
 */
export function searchAndFilterRows(rows, columns, viewSetting) {
	// if we don't have to search and/or filter
	if (!viewSetting?.filter?.length > 0 && !viewSetting?.searchString) {
		// cleanup markers
		if (rows && columns) {
			rows.forEach(row => {
				if (row && row.data) {
					columns.forEach(column => {
						const cell = row.data.find(item => item && item.columnId === column.id)
						if (cell === undefined) {
							return
						}
						delete cell.searchStringFound
						delete cell.filterFound
					})
				}
			})
		}
		return rows || []
	}

	const data = [] // array of rows
	const searchString = viewSetting?.searchString
	// each row
	if (!rows || !columns) {
		return []
	}

	for (const row of rows) {
		if (!row || !row.data) {
			continue
		}
		let filterStatusRow = null
		let searchStatusRow = false

		// each column in a row => cell
		columns.forEach(column => {
			let filterStatus = null
			let searchStatus = true
			const filters = getFiltersForColumn(column, viewSetting)
			let cell
			if (column.id < 0) {
				cell = { columnId: column.id }
				switch (column.id) {
				case TYPE_META_ID:
					cell.value = row.id
					break
				case TYPE_META_CREATED_BY:
					cell.value = row.createdBy
					break
				case TYPE_META_UPDATED_BY:
					cell.value = row.editedBy
					break
				case TYPE_META_CREATED_AT:
					cell.value = row.createdAt
					break
				case TYPE_META_UPDATED_AT:
					cell.value = row.editedAt
					break
				}
			} else {
				cell = row.data.find(item => item && item.columnId === column.id)
			}

			if (cell === undefined) {
				const defaultValue = typeof column.default === 'function' ? column.default() : null
				cell = { columnId: column.id, value: column.parseValue(defaultValue) }
			}
			// cleanup possible old markers
			delete cell.searchStringFound
			delete cell.filterFound

			// apply filters (if any)
			filters.forEach(fil => {
				addMagicFieldsValues(fil)
				if (filterStatus === null || filterStatus === true) {
					filterStatus = column.isFilterFound(cell, fil)
				}
			})
			// if we should search
			if (searchString) {
				searchStatus = column.isSearchStringFound(cell, searchString.toLowerCase())
			}

			// if filterStatus is null, this result should be ignored
			if (filterStatus !== null && (filterStatusRow || filterStatusRow === null)) {
				filterStatusRow = filterStatus
			}

			// filterStatusRow = filterStatus
			searchStatusRow = searchStatusRow || searchStatus
		})

		if ((filterStatusRow || filterStatusRow === null) && searchStatusRow) {
			data.push({ ...row })
		}
	}
	return data
}

/**
 * The rows sorted by sort rules, the first rule first.
 *
 * @param {Array} rows The rows
 * @param {Array} columns The parsed columns of the table
 * @param {Array|null} sortCols Sort rules as {columnId, mode}
 * @return {Array} A sorted copy, or the rows themselves without rules
 */
export function sortRows(rows, columns, sortCols) {
	if (!sortCols?.length) {
		return rows
	}
	const allColumns = columns.concat(MetaColumns)
	const sortColumn = allColumns.find(item => item.id === sortCols[0].columnId)
	const nextSorts = []
	for (let i = 1; i < sortCols.length; i++) {
		const sortColumn = allColumns.find(item => item.id === sortCols[i].columnId)
		nextSorts.push(sortColumn?.sort?.(sortCols[i].mode))
	}
	return [...rows].sort(sortColumn?.sort?.(sortCols[0].mode, nextSorts))
}
