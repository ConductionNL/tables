/*!
 * SPDX-FileCopyrightText: 2027 Nextcloud GmbH and Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

import assert from 'node:assert/strict'
import { describe, it } from 'node:test'

// the column classes reach the Nextcloud helpers, which read the page
globalThis.window = { location: { protocol: 'https:', host: 'cloud.example' }, _oc_webroot: '' }
globalThis.document = { documentElement: { dataset: {} }, getElementsByTagName: () => [{ getAttribute: () => null }], querySelector: () => null, addEventListener: () => {} }
const { searchAndFilterRows, sortRows } = await import('../../src/shared/components/ncTable/mixins/rowSearch.js')
const { default: TextLineColumn } = await import('../../src/shared/components/ncTable/mixins/columnsTypes/textLine.js')
const { default: NumberColumn } = await import('../../src/shared/components/ncTable/mixins/columnsTypes/number.js')

const name = new TextLineColumn({ id: 1, title: 'Name', type: 'text', subtype: 'line' })
const size = new NumberColumn({ id: 2, title: 'Size', type: 'number' })
const columns = [name, size]
const row = (id, text, number) => ({ id, data: [{ columnId: 1, value: text }, { columnId: 2, value: number }] })

describe('sortRows', () => {
	const rows = [{ id: 2 }, { id: 1 }]

	it('keeps the rows as they are without sort rules', () => {
		assert.equal(sortRows(rows, [], null), rows)
		assert.equal(sortRows(rows, [], []), rows)
	})
})

describe('sortRows with rules', () => {
	it('sorts by the first rule, then by the next', () => {
		const rows = [row(1, 'b', 2), row(2, 'a', 9), row(3, 'b', 1)]
		assert.deepEqual(sortRows(rows, columns, [{ columnId: 1, mode: 'ASC' }, { columnId: 2, mode: 'ASC' }]).map(r => r.id), [2, 3, 1])
		assert.deepEqual(sortRows(rows, columns, [{ columnId: 2, mode: 'DESC' }]).map(r => r.id), [2, 1, 3])
		assert.deepEqual(rows.map(r => r.id), [1, 2, 3], 'the rows given are left in their order')
	})
})

describe('searchAndFilterRows', () => {
	it('keeps every row without a search or filter, and clears the markers of an earlier search', () => {
		const rows = [row(1, 'apple', 1), row(2, 'pear', 2)]
		rows[0].data[0].searchStringFound = true
		assert.equal(searchAndFilterRows(rows, columns, { searchString: '', filter: [] }), rows)
		assert.equal('searchStringFound' in rows[0].data[0], false)
		assert.deepEqual(searchAndFilterRows(null, columns, null), [])
	})

	it('keeps the rows with a cell that holds the search string and marks that cell', () => {
		const rows = [row(1, 'apple', 1), row(2, 'pear', 2), row(3, 'pineapple', 3)]
		const found = searchAndFilterRows(rows, columns, { searchString: 'apple' })
		assert.deepEqual(found.map(r => r.id), [1, 3])
		assert.equal(found[0].data[0].searchStringFound, true)
		assert.deepEqual(searchAndFilterRows(rows, columns, { searchString: '2' }).map(r => r.id), [2])
	})
})
