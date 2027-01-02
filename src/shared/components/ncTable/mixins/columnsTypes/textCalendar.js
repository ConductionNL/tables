/*!
 * SPDX-FileCopyrightText: 2026 Nextcloud GmbH and Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

import { AbstractTextColumn } from '../columnClass.js'
import { ColumnTypes } from '../columnHandler.js'
import { compareCalendarItems } from '../../../../utils/uidCell.js'

export default class TextCalendarColumn extends AbstractTextColumn {

	constructor(data) {
		super(data)
		this.type = ColumnTypes.TextCalendar
	}

	sort(mode, nextSorts) {
		const factor = mode === 'DESC' ? -1 : 1
		return (rowA, rowB) => {
			const valueA = rowA.data.find(item => item.columnId === this.id)?.value || ''
			const valueB = rowB.data.find(item => item.columnId === this.id)?.value || ''
			return compareCalendarItems(valueA, valueB) * factor || super.getNextSortsResult(nextSorts, rowA, rowB)
		}
	}

	/**
	 * A cell holds the uid of the item, or the item itself with its uid and title.
	 *
	 * @param {object} valueObject the cell
	 * @return {string} the title and uid of the item
	 */
	getValueString(valueObject) {
		const value = valueObject?.value
		if (value && typeof value === 'object') {
			return [value.title, value.uid].filter(Boolean).join('\n')
		}
		return value ? String(value) : ''
	}

	isSearchStringFound(cell, searchString) {
		return super.isSearchStringFound(this.getValueString(cell), cell, searchString)
	}

}
