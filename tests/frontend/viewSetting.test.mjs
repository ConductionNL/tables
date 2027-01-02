/*!
 * SPDX-FileCopyrightText: 2027 Nextcloud GmbH and Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

import assert from 'node:assert/strict'
import { describe, it } from 'node:test'
import { hasLocalViewAdjustments, sortOnLoadedColumns, unlistedColumns, withQuickFilters } from '../../src/shared/utils/viewSetting.js'

const contains = { id: 'contains' }

describe('withQuickFilters', () => {
	it('keeps the filters of the column menu and replaces earlier quick filters', () => {
		const setting = { sorting: 'x', filter: [{ columnId: 1, operator: 'is', value: 'a' }, { columnId: 2, operator: contains, value: 'old', quick: true }] }
		assert.deepEqual(withQuickFilters(setting, { 2: '  new ', 3: 'x' }, contains), {
			sorting: 'x',
			filter: [
				{ columnId: 1, operator: 'is', value: 'a' },
				{ columnId: 2, operator: contains, value: 'new', quick: true },
				{ columnId: 3, operator: contains, value: 'x', quick: true },
			],
		})
	})

	it('filters nothing for an empty or blank value, and starts from no setting', () => {
		assert.deepEqual(withQuickFilters(null, { 2: '', 3: '   ', 4: null }, contains), { filter: [] })
	})
})

describe('the columns a list page shows', () => {
	it('hides the loaded columns the page does not list', () => {
		assert.deepEqual(unlistedColumns([1, 2, 3], [2]), [1, 3])
	})

	it('shows every column when the page lists none, or none of those it lists is loaded', () => {
		assert.deepEqual(unlistedColumns([1, 2, 3], []), [])
		assert.deepEqual(unlistedColumns([1, 2, 3], [9]), [])
		assert.deepEqual(unlistedColumns([], [1]), [])
	})

	it('sorts only by columns that are loaded', () => {
		assert.deepEqual(sortOnLoadedColumns([{ columnId: 9, mode: 'ASC' }, { columnId: 2, mode: 'DESC' }], [1, 2]), [{ columnId: 2, mode: 'DESC' }])
	})
})

describe('local adjustments on a list page', () => {
	it('do not count the columns and quick filters of the page itself', () => {
		assert.equal(hasLocalViewAdjustments({ hiddenColumns: [1, 3], pageHiddenColumns: [1, 3], filter: [{ columnId: 2, value: 'x', quick: true }] }), false)
	})

	it('count what the viewer changed on top of them', () => {
		assert.equal(hasLocalViewAdjustments({ hiddenColumns: [1, 3, 4], pageHiddenColumns: [1, 3] }), true)
		assert.equal(hasLocalViewAdjustments({ filter: [{ columnId: 2, value: 'x' }] }), true)
	})
})
