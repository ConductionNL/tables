/*!
 * SPDX-FileCopyrightText: 2026 Nextcloud GmbH and Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

import assert from 'node:assert/strict'
import { describe, it } from 'node:test'
import { boardStages, canMoveCards, moveRequest, NO_STAGE } from '../../src/modules/index/indexBoard.js'

const status = {
	id: 4,
	technicalName: 'status',
	selectionOptions: [{ id: 1, label: 'Open' }, { id: 2, label: 'Doing' }, { id: 3, label: 'Done' }],
}

describe('boardStages', () => {
	it('shows a stage for every option, also an empty one, and a last stage for no value', () => {
		const stages = boardStages(status, [
			{ title: 'a', status: 1 },
			{ title: 'b', status: 3 },
			{ title: 'c', status: null },
			{ title: 'd', status: 1 },
		])
		assert.deepEqual(stages.map(stage => stage.label), ['Open', 'Doing', 'Done', null])
		assert.deepEqual(stages.map(stage => stage.rows.length), [2, 0, 1, 1])
		assert.equal(stages[3].id, NO_STAGE)
	})

	it('puts a row with an unknown option in the stage without a value', () => {
		const stages = boardStages(status, [{ status: 99 }])
		assert.equal(stages[3].rows.length, 1)
	})
})

describe('canMoveCards', () => {
	it('needs the update right', () => {
		assert.equal(canMoveCards({ permissions: 1 }), false)
		assert.equal(canMoveCards({ permissions: 5 }), true)
		assert.equal(canMoveCards(null), false)
	})
})

describe('moveRequest', () => {
	it('sets the stage and names the updatedAt of the row', () => {
		const request = moveRequest(status, { '@self': { updatedAt: '2026-12-01T09:30:00+00:00' } }, 2)
		assert.deepEqual(request, { shape: 'object', data: { status: 2, '@self': { updatedAt: '2026-12-01T09:30:00+00:00' } } })
	})

	it('clears the stage for a move to no stage', () => {
		assert.equal(moveRequest(status, {}, NO_STAGE).data.status, null)
	})
})
