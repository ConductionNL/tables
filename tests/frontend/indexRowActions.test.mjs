/*!
 * SPDX-FileCopyrightText: 2026 Nextcloud GmbH and Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

import assert from 'node:assert/strict'
import { describe, it } from 'node:test'
import { opensRowMenu, rowActions } from '../../src/modules/index/indexRowActions.js'

describe('rowActions', () => {
	it('opens the row on the detail route of the page', () => {
		const actions = rowActions({ id: 4 }, { id: 9 }, { '@self': { id: 31 } })
		assert.equal(actions.length, 1)
		assert.deepEqual(actions[0].to, { name: 'contextPageRow', params: { contextId: 4, pageId: 9, rowId: 31 } })
	})

	it('has no actions for a row without an id', () => {
		assert.deepEqual(rowActions({ id: 4 }, { id: 9 }, {}), [])
		assert.deepEqual(rowActions({ id: 4 }, { id: 9 }, null), [])
	})
})

describe('opensRowMenu', () => {
	it('answers the context menu key and Shift+F10 only', () => {
		assert.equal(opensRowMenu({ key: 'ContextMenu', shiftKey: false }), true)
		assert.equal(opensRowMenu({ key: 'F10', shiftKey: true }), true)
		assert.equal(opensRowMenu({ key: 'F10', shiftKey: false }), false)
		assert.equal(opensRowMenu({ key: 'Enter', shiftKey: false }), false)
	})
})
