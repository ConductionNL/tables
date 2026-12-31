/**
 * SPDX-FileCopyrightText: 2026 Nextcloud GmbH and Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
import axios from '@nextcloud/axios'
import { generateOcsUrl } from '@nextcloud/router'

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
