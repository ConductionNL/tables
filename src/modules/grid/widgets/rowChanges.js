/*!
 * SPDX-FileCopyrightText: 2026 Nextcloud GmbH and Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

import { useDataStore } from '../../../store/data.js'
import { useTablesStore } from '../../../store/store.js'

/**
 * How often rows of a widget's source changed through the store. A widget reads its rows or
 * values again when this grows, so a row created or edited in one widget shows in all of them.
 *
 * @param {{type: string, id: number}|null} target the table or view of the widget
 * @return {number} the count
 */
export function rowChangesOf(target) {
	if (!target) {
		return 0
	}
	const tableId = target.type === 'view' ? (useTablesStore().getView(target.id)?.tableId ?? null) : target.id
	return useDataStore().rowChangesOf(tableId)
}
