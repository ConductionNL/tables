/*!
 * SPDX-FileCopyrightText: 2026 Nextcloud GmbH and Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

import assert from 'node:assert/strict'
import { describe, it } from 'node:test'
import { defaultStage, groupRowsByStage, moveToStageData, rowStage, rowSteps, stageOptions } from '../../src/modules/grid/stages.js'

const options = [
	{ id: 1, label: 'New' },
	{ id: 2, label: 'Doing', deleted: true },
	{ id: 3, label: 'Done' },
]
const row = (id, stage) => ({ id, data: stage === undefined ? [] : [{ columnId: 7, value: stage }, { columnId: 8, value: 'x' }] })

describe('stageOptions', () => {
	it('leaves out deleted options and keeps their order', () => {
		assert.deepEqual(stageOptions(options, 'options').map(stage => stage.id), [1, 3])
	})
	it('reverses on request', () => {
		assert.deepEqual(stageOptions(options, 'reversed').map(stage => stage.id), [3, 1])
	})
	it('copes with no options', () => {
		assert.deepEqual(stageOptions(undefined, 'options'), [])
	})
})

describe('groupRowsByStage', () => {
	const stages = stageOptions(options, 'options')
	it('puts each row under its stage', () => {
		const groups = groupRowsByStage(stages, [row(10, 3), row(11, 1), row(12, 3)], 7, 'No stage')
		assert.deepEqual(groups.map(group => [group.id, group.rows.map(r => r.id)]), [[1, [11]], [3, [10, 12]]])
	})
	it('adds a last group for rows without a known stage', () => {
		const groups = groupRowsByStage(stages, [row(10), row(11, 2)], 7, 'No stage')
		assert.equal(groups.at(-1).label, 'No stage')
		assert.deepEqual(groups.at(-1).rows.map(r => r.id), [10, 11])
	})
})

describe('rowSteps', () => {
	const stages = stageOptions(options, 'options')
	it('marks only the row\'s own stage as current', () => {
		assert.deepEqual(rowSteps(stages, row(10, 3), 7).map(step => step.current), [false, true])
	})
	it('marks none for a row without a stage', () => {
		assert.deepEqual(rowSteps(stages, row(10), 7).map(step => step.current), [false, false])
		assert.equal(rowStage(row(10), 7), null)
	})
})

describe('moveToStageData', () => {
	it('sets the stage column to the chosen option', () => {
		assert.deepEqual(moveToStageData(row(10, 1), 7, 3), [{ columnId: 7, value: 3 }])
	})
	it('changes nothing for the current stage or no stage', () => {
		assert.equal(moveToStageData(row(10, 3), 7, 3), null)
		assert.equal(moveToStageData(row(10, 3), 7, null), null)
		assert.equal(moveToStageData(null, 7, 3), null)
	})
})

describe('a row that stores no stage', () => {
	const stages = stageOptions(options, 'options')
	const fallback = defaultStage({ selectionDefault: '3' })

	it('holds the default option of the column, as the table and the row widget show it', () => {
		assert.equal(rowStage(row(1), 7, fallback), 3)
		assert.equal(rowStage(row(2, null), 7, fallback), 3)
		assert.equal(rowStage(row(3, 1), 7, fallback), 1)
		assert.deepEqual(rowSteps(stages, row(1), 7, fallback).filter(step => step.current).map(step => step.id), [3])
		const groups = groupRowsByStage(stages, [row(1)], 7, 'No stage', fallback)
		assert.deepEqual(groups.map(group => group.rows.length), [0, 1])
		assert.equal(moveToStageData(row(1), 7, 3, fallback), null)
	})

	it('has no stage when the column has no default option', () => {
		assert.equal(defaultStage({ selectionDefault: null }), null)
		assert.equal(defaultStage({ selectionDefault: '' }), null)
		assert.equal(defaultStage(null), null)
		assert.equal(rowStage(row(1), 7, defaultStage({})), null)
	})
})
