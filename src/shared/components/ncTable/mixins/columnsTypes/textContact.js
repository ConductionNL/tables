/*!
 * SPDX-FileCopyrightText: 2026 Nextcloud GmbH and Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

import { AbstractTextColumn } from '../columnClass.js'
import { ColumnTypes } from '../columnHandler.js'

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
			return String(valueA).localeCompare(String(valueB)) * factor || super.getNextSortsResult(nextSorts, rowA, rowB)
		}
	}

}
