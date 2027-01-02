/*!
 * SPDX-FileCopyrightText: 2026 Nextcloud GmbH and Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

import { AbstractColumn } from '../columnClass.js'
import { ColumnTypes } from '../columnHandler.js'
import { translate as t } from '@nextcloud/l10n'

/**
 * Cells of file columns point at one node in Files. The API answers with
 * { id, name, mimetype } for a reader who may read the file, and with
 * { accessible: false } for a file the reader may not open. The column has no sort
 * method; a search matches the file name.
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
		if (valueObject?.value?.accessible === false) {
			return t('tables', 'No access')
		}
		return valueObject?.value?.name ?? ''
	}

	isSearchStringFound(cell, searchString) {
		return cell?.value?.accessible === false ? false : super.isSearchStringFound(this.getValueString(cell), cell, searchString)
	}

}
