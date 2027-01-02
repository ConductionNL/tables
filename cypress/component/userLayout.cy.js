/*!
 * SPDX-FileCopyrightText: 2026 Nextcloud GmbH and Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

import { applyUserLayout, pageLayoutOf, preferencesFrom, userLayoutFrom, withPageLayout } from '../../src/modules/grid/userLayout.js'

const builder = [
	{ widgetId: 'w1', gridX: 0, gridY: 0, gridWidth: 6, gridHeight: 2 },
	{ widgetId: 'w2', gridX: 6, gridY: 0, gridWidth: 6, gridHeight: 2 },
	{ widgetId: 'w3', gridX: 0, gridY: 2, gridWidth: 12, gridHeight: 4 },
]

describe('applyUserLayout', () => {
	it('shows the builder layout when the user has none', () => {
		expect(applyUserLayout(builder, null)).to.deep.equal({ layout: builder, hidden: [] })
	})

	it('applies the user positions and hides the hidden widgets', () => {
		const user = { positions: { w1: { gridX: 6, gridY: 0, gridWidth: 6, gridHeight: 2 } }, hidden: ['w2'] }
		const { layout, hidden } = applyUserLayout(builder, user)
		expect(hidden).to.deep.equal(['w2'])
		expect(layout.map(item => item.widgetId)).to.deep.equal(['w1', 'w3'])
		expect(layout[0].gridX).to.equal(6)
		expect(layout[1]).to.deep.equal(builder[2])
	})

	it('skips widgets the page no longer has and ignores broken positions', () => {
		const user = { positions: { w9: { gridX: 1, gridY: 1, gridWidth: 1, gridHeight: 1 }, w3: { gridX: -1 } }, hidden: ['w9'] }
		expect(applyUserLayout(builder, user)).to.deep.equal({ layout: builder, hidden: [] })
	})

	it('places a widget the user layout does not name at the builder position', () => {
		const withNew = [...builder, { widgetId: 'w4', gridX: 0, gridY: 6, gridWidth: 4, gridHeight: 2 }]
		const user = { positions: { w1: { gridX: 6, gridY: 0, gridWidth: 6, gridHeight: 2 } }, hidden: [] }
		expect(applyUserLayout(withNew, user).layout[3]).to.deep.equal(withNew[3])
	})
})

describe('userLayoutFrom', () => {
	it('stores nothing when the user view equals the builder layout', () => {
		expect(userLayoutFrom(builder, builder, [])).to.equal(null)
	})

	it('stores only the moved widgets and the hidden ones', () => {
		const moved = [{ ...builder[0], gridY: 4 }, builder[2]]
		expect(userLayoutFrom(builder, moved, ['w2', 'w9'])).to.deep.equal({
			positions: { w1: { gridX: 0, gridY: 4, gridWidth: 6, gridHeight: 2 } },
			hidden: ['w2'],
		})
	})

	it('round-trips through applyUserLayout', () => {
		const moved = [{ ...builder[0], gridWidth: 12 }, builder[2]]
		const stored = userLayoutFrom(builder, moved, ['w2'])
		expect(applyUserLayout(builder, stored).layout).to.deep.equal(moved)
	})
})

describe('withPageLayout', () => {
	it('keeps other preferences and other pages', () => {
		const preferences = { theme: 'dark', pageLayouts: { 5: { positions: {}, hidden: ['w1'] } } }
		const next = withPageLayout(preferences, 7, { positions: {}, hidden: ['w2'] })
		expect(next.theme).to.equal('dark')
		expect(Object.keys(next.pageLayouts)).to.deep.equal(['5', '7'])
		expect(pageLayoutOf(next, 7).hidden).to.deep.equal(['w2'])
	})

	it('removes the page layout on reset, and the key when it was the last', () => {
		const preferences = { pageLayouts: { 7: { positions: {}, hidden: ['w2'] } } }
		expect(withPageLayout(preferences, 7, null)).to.deep.equal({})
		expect(pageLayoutOf({}, 7)).to.equal(null)
	})

	it('treats the empty preferences PHP sends as an array as empty', () => {
		expect(withPageLayout([], 3, null)).to.deep.equal({})
	})
})

describe('preferencesFrom', () => {
	it('takes the preferences out of the answer of the API', () => {
		expect(preferencesFrom({ contextId: 4, preferences: { pageLayouts: { 5: { positions: {}, hidden: ['w1'] } } } })).to.deep.equal({ pageLayouts: { 5: { positions: {}, hidden: ['w1'] } } })
	})

	it('reads an empty list, a missing answer and a bare object', () => {
		expect(preferencesFrom({ contextId: 4, preferences: [] })).to.deep.equal({})
		expect(preferencesFrom(null)).to.deep.equal({})
		expect(preferencesFrom([])).to.deep.equal({})
		expect(preferencesFrom({ theme: 'dark' })).to.deep.equal({ theme: 'dark' })
	})
})
