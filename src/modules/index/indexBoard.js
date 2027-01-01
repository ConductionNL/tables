/*!
 * SPDX-FileCopyrightText: 2026 Nextcloud GmbH and Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

import { PERMISSION_UPDATE } from '../../shared/constants.ts'
import { columnKey } from './indexCells.js'

/** The id of the stage that holds the rows without a value in the stage column. */
export const NO_STAGE = 'none'

/**
 * The stages of a board: one per option of the selection column, so an empty stage still
 * shows, in the order of the options, and a last stage for the rows without a value.
 *
 * @param {object} column the selection column the board is built on
 * @param {Array<object>} rows the rows of the loaded page in the object shape
 * @return {Array<{id: string|number, label: string|null, rows: Array<object>}>} the stages; a null label is the stage without a value
 */
export function boardStages(column, rows) {
	const key = columnKey(column)
	const stages = (column.selectionOptions ?? []).map(option => ({ id: option.id, label: String(option.label), rows: [] }))
	const without = { id: NO_STAGE, label: null, rows: [] }
	for (const row of rows) {
		const value = row[key]
		const stage = stages.find(candidate => String(candidate.id) === String(value))
		;(stage ?? without).rows.push(row)
	}
	return [...stages, without]
}

/**
 * Whether the reader may move a card: the node's permissions include update.
 *
 * @param {object|null} node the table or view node of the application
 * @return {boolean} true when moving is allowed
 */
export function canMoveCards(node) {
	return ((node?.permissions ?? 0) & PERMISSION_UPDATE) === PERMISSION_UPDATE
}

/**
 * The body of the row update route that moves a card to a stage. It names the row's
 * updatedAt, so a row changed in the meantime is refused with 409 and not overwritten.
 *
 * @param {object} column the stage column
 * @param {object} row the card's row in the object shape
 * @param {string|number} stageId the stage to move to, NO_STAGE for none
 * @return {{shape: string, data: object}} the parameters of the PUT
 */
export function moveRequest(column, row, stageId) {
	const data = { [columnKey(column)]: stageId === NO_STAGE ? null : stageId }
	if (row?.['@self']?.updatedAt) {
		data['@self'] = { updatedAt: row['@self'].updatedAt }
	}
	return { shape: 'object', data }
}
