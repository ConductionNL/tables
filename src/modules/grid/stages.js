/*!
 * SPDX-FileCopyrightText: 2026 Nextcloud GmbH and Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

/**
 * @param {Array<object>} selectionOptions the options of the stage column
 * @param {string} order 'reversed' for the last option first, anything else for option order
 * @return {Array<{id: number, label: string}>} the stages, deleted options left out
 */
export function stageOptions(selectionOptions, order) {
	const options = (selectionOptions ?? []).filter(option => !option.deleted)
	if (order === 'reversed') {
		options.reverse()
	}
	return options.map(option => ({ id: option.id, label: option.label }))
}

/**
 * The stage a row without a stored stage holds: the default option of the column.
 *
 * @param {object|null} column the stage column, with selectionDefault
 * @return {number|null} the option id, null when the column has no default option
 */
export function defaultStage(column) {
	const value = String(column?.selectionDefault ?? '')
	return /^\d+$/.test(value) ? Number(value) : null
}

/**
 * @param {object} row a row with data as [{columnId, value}]
 * @param {number} columnId the stage column
 * @param {number|null} fallback the stage of a row that stores none, see defaultStage
 * @return {number|null} the option id of the row's stage, null when it has none
 */
export function rowStage(row, columnId, fallback = null) {
	const value = row?.data?.find(cell => cell.columnId === columnId)?.value
	return value === null || value === undefined || value === '' ? fallback : value
}

/**
 * Groups rows by stage; rows without a known stage go to a last group, shown only when it has rows.
 *
 * @param {Array<{id: number, label: string}>} stages the stages, from stageOptions
 * @param {Array<object>} rows the rows of the source
 * @param {number} columnId the stage column
 * @param {string} unsetLabel the title of the group of rows without a stage
 * @param {number|null} fallback the stage of a row that stores none
 * @return {Array<{id: number|null, label: string, rows: Array<object>}>} the groups
 */
export function groupRowsByStage(stages, rows, columnId, unsetLabel, fallback = null) {
	const groups = stages.map(stage => ({ ...stage, rows: [] }))
	const byOption = new Map(groups.map(group => [group.id, group]))
	const unset = { id: null, label: unsetLabel, rows: [] }
	for (const row of rows ?? []) {
		(byOption.get(rowStage(row, columnId, fallback)) ?? unset).rows.push(row)
	}
	return unset.rows.length > 0 ? [...groups, unset] : groups
}

/**
 * The steps of one row: every stage, the row's own marked as current.
 *
 * @param {Array<{id: number, label: string}>} stages the stages, from stageOptions
 * @param {object} row the row
 * @param {number} columnId the stage column
 * @param {number|null} fallback the stage of a row that stores none
 * @return {Array<{id: number, label: string, current: boolean}>} the steps
 */
export function rowSteps(stages, row, columnId, fallback = null) {
	const current = rowStage(row, columnId, fallback)
	return stages.map(stage => ({ ...stage, current: stage.id === current }))
}

/**
 * The data to send to move a row to a stage, or null when there is nothing to change.
 *
 * @param {object} row the row
 * @param {number} columnId the stage column
 * @param {number} stageId the option id of the stage to move to
 * @param {number|null} fallback the stage of a row that stores none
 * @return {Array<{columnId: number, value: number}>|null} the row data for the update
 */
export function moveToStageData(row, columnId, stageId, fallback = null) {
	if (!row || stageId === null || stageId === undefined || rowStage(row, columnId, fallback) === stageId) {
		return null
	}
	return [{ columnId, value: stageId }]
}
