/*!
 * SPDX-FileCopyrightText: 2027 Nextcloud GmbH and Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

import { NODE_TYPE_VIEW } from '../constants.ts'
import { hasFileColumn } from './columnUtils.js'

/**
 * Remembers, per table or view, whether it has a file column, so that each resource's
 * columns are loaded once however often the resource list changes.
 *
 * @param {function(object): Promise<Array<object>>} loadColumns Loads the columns of `{ tableId, viewId }`; a rejection counts as no columns
 * @return {{ sharesFileColumn: function(Array<object>): Promise<boolean> }}
 */
export function createFileColumnCheck(loadColumns) {
	const answers = new Map()

	/**
	 * @param {object} resource A table or view of the application
	 * @return {Promise<boolean>}
	 */
	function resourceHasFileColumn(resource) {
		const id = parseInt(resource.id)
		const isView = parseInt(resource.nodeType) === NODE_TYPE_VIEW
		const key = (isView ? 'view-' : 'table-') + id
		if (!answers.has(key)) {
			answers.set(key, Promise.resolve()
				.then(() => loadColumns(isView ? { tableId: null, viewId: id } : { tableId: id, viewId: null }))
				.then(hasFileColumn, () => false))
		}
		return answers.get(key)
	}

	return {
		/**
		 * @param {Array<object>} resources The tables and views of the application
		 * @return {Promise<boolean>} Whether any of them has a file column
		 */
		async sharesFileColumn(resources) {
			const answered = await Promise.all((resources ?? []).map(resourceHasFileColumn))
			return answered.some(Boolean)
		},
	}
}
