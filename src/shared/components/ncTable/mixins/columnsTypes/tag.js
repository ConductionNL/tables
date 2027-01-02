/*!
 * SPDX-FileCopyrightText: 2026 Nextcloud GmbH and Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

import { AbstractColumn } from '../columnClass.js'
import { ColumnTypes } from '../columnHandler.js'
import { FilterIds } from '../filter.js'

const TAG_ID_PREFIX = '@tag-id-'

/**
 * Cells of tag columns are lists of Nextcloud system tags, {id, name}.
 */
export default class TagColumn extends AbstractColumn {

	constructor(data) {
		super(data)
		this.type = ColumnTypes.Tag
	}

	default() {
		return []
	}

	getValueString(valueObject) {
		return (valueObject?.value ?? []).map(tag => tag.name).join(', ')
	}

	/**
	 * The id of the tag a filter names, as filters store it
	 *
	 * @param {string|number} value a filter value
	 * @return {number}
	 */
	static tagIdOf(value) {
		return parseInt(String(value).replace(TAG_ID_PREFIX, ''))
	}

	static filterValueOf(tagId) {
		return TAG_ID_PREFIX + tagId
	}

	sort(mode, nextSorts) {
		const factor = mode === 'DESC' ? -1 : 1
		return (rowA, rowB) => {
			const valueA = this.getValueString(rowA.data.find(item => item.columnId === this.id)).toLowerCase()
			const valueB = this.getValueString(rowB.data.find(item => item.columnId === this.id)).toLowerCase()
			return ((valueA < valueB) ? -1 : (valueA > valueB) ? 1 : 0) * factor || super.getNextSortsResult(nextSorts, rowA, rowB)
		}
	}

	isSearchStringFound(cell, searchString) {
		return super.isSearchStringFound(this.getValueString(cell), cell, searchString)
	}

	isFilterFound(cell, filter) {
		const tagIds = (cell.value ?? []).map(tag => tag.id)
		const hasTag = () => tagIds.includes(TagColumn.tagIdOf(filter.value))
		const filterMethod = {
			[FilterIds.ContainsItem]() { return (filter.value ?? []).some(tag => tagIds.includes(tag.id)) },
			[FilterIds.Contains]: hasTag,
			[FilterIds.DoesNotContain]() { return !hasTag() },
			[FilterIds.IsEmpty]() { return tagIds.length === 0 },
			[FilterIds.IsNotEmpty]() { return tagIds.length > 0 },
		}[filter.operator.id]
		return super.isFilterFound(filterMethod, cell)
	}

}
