/*!
 * SPDX-FileCopyrightText: 2026 Nextcloud GmbH and Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

import { AbstractColumn } from '../columnClass.js'
import { ColumnTypes } from '../columnHandler.js'

/**
 * Cells of file columns point at one node in Files. The API answers with
 * { id, name, mimetype } for a reader who may read the file, and null
 * otherwise. The column has no sort method; a search matches the file name.
 */
export default class FileColumn extends AbstractColumn {

	constructor(data) {
		super(data)
		this.type = ColumnTypes.File
	}

	default() {
		return null
	}

	getValueString(valueObject) {
		return valueObject?.value?.name ?? ''
	}

	isSearchStringFound(cell, searchString) {
		return super.isSearchStringFound(this.getValueString(cell), cell, searchString)
	}

}
