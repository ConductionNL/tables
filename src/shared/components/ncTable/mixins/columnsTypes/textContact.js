/*!
 * SPDX-FileCopyrightText: 2026 Nextcloud GmbH and Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

import { AbstractTextColumn } from '../columnClass.js'
import { ColumnTypes } from '../columnHandler.js'
import { compareContacts } from '../../../../utils/uidCell.js'

export default class TextContactColumn extends AbstractTextColumn {

	constructor(data) {
		super(data)
		this.type = ColumnTypes.TextContact
	}

	sort(mode, nextSorts) {
		const factor = mode === 'DESC' ? -1 : 1
		return (rowA, rowB) => {
			const valueA = rowA.data.find(item => item.columnId === this.id)?.value || ''
			const valueB = rowB.data.find(item => item.columnId === this.id)?.value || ''
			return compareContacts(valueA, valueB) * factor || super.getNextSortsResult(nextSorts, rowA, rowB)
		}
	}

	/**
	 * A cell holds the uid of the item, or the item itself with its uid and displayName.
	 *
	 * @param {object} valueObject the cell
	 * @return {string} the displayName and uid of the item
	 */
	getValueString(valueObject) {
		const value = valueObject?.value
		if (value && typeof value === 'object') {
			return [value.displayName, value.uid].filter(Boolean).join('\n')
		}
		return value ? String(value) : ''
	}

	/**
	 * @param {object} valueObject the cell
	 * @return {string} the displayName of the item, or its uid when it has none
	 */
	getDisplayString(valueObject) {
		const value = valueObject?.value
		if (value && typeof value === 'object') {
			return String(value.displayName || value.uid || '')
		}
		return value ? String(value) : ''
	}

	isSearchStringFound(cell, searchString) {
		return super.isSearchStringFound(this.getValueString(cell), cell, searchString)
	}

}
