/*!
 * SPDX-FileCopyrightText: 2027 Nextcloud GmbH and Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

import assert from 'node:assert/strict'
import { describe, it } from 'node:test'
import { gridToWidgets, pageToGrid } from '../../src/modules/grid/gridLayout.js'

const widget = (id, groups) => ({ id, type: 'text', title: 'W' + id, gridX: 0, gridY: id, gridWidth: 6, gridHeight: 2, settings: { text: '' }, source: null, groups })

describe('gridToWidgets with the stored page', () => {
	const page = { widgets: [widget(1, ['hr']), widget(2, null), widget(3, [])] }

	it('sends the groups of a widget only when the builder changed them, in the page save itself', () => {
		const grid = pageToGrid(page)
		grid.widgets[0] = { ...grid.widgets[0], groups: ['board', 'hr'] }
		grid.widgets[1] = { ...grid.widgets[1], groups: [] }

		const saved = gridToWidgets(grid, page)

		assert.deepEqual(saved[0].groups, ['board', 'hr'])
		assert.equal('groups' in saved[1], false)
		assert.equal('groups' in saved[2], false, 'a widget limited to no group stays hidden until the builder picks groups')
	})

	it('sends everyone, not no group, when the builder clears the groups of a widget', () => {
		const grid = pageToGrid(page)
		grid.widgets[0] = { ...grid.widgets[0], groups: [] }

		assert.equal(gridToWidgets(grid, page)[0].groups, null)
		grid.widgets[0] = { ...grid.widgets[0], groups: null }
		assert.equal(gridToWidgets(grid, page)[0].groups, null)
	})

	it('sends the groups of a new widget that has any', () => {
		const grid = pageToGrid(page)
		grid.widgets.push({ key: 'new', id: null, type: 'text', title: 'New', settings: {}, groups: ['hr'] })
		grid.layout.push({ widgetId: 'new', gridX: 0, gridY: 9, gridWidth: 6, gridHeight: 2 })

		const saved = gridToWidgets(grid, page)

		assert.deepEqual(saved[3].groups, ['hr'])
		assert.equal(saved[3].id, undefined)
	})
})
