/*!
 * SPDX-FileCopyrightText: 2026 Nextcloud GmbH and Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

import assert from 'node:assert/strict'
import { describe, it } from 'node:test'
import { cellKind, cellText, columnsByProperty, relatedTitle } from '../../src/modules/index/indexCells.js'

describe('cellKind', () => {
	it('gives every column type its own cell kind', () => {
		assert.equal(cellKind({ type: 'text' }), 'text')
		assert.equal(cellKind({ type: 'number' }), 'number')
		assert.equal(cellKind({ type: 'datetime' }), 'date')
		assert.equal(cellKind({ type: 'selection' }), 'selection')
		assert.equal(cellKind({ type: 'relation' }), 'relation')
	})

	it('renders an unknown type as text', () => {
		assert.equal(cellKind({ type: 'usergroup' }), 'text')
		assert.equal(cellKind(undefined), 'text')
	})
})

describe('columnsByProperty', () => {
	it('keys the columns by the property name the listing gives their cells', () => {
		const byProperty = columnsByProperty([{ id: 4, type: 'text' }, { type: 'text' }])
		assert.deepEqual(Object.keys(byProperty), ['column_4'])
	})
})

describe('cellText', () => {
	it('shows a number with the decimals of its column', () => {
		assert.equal(cellText(3.5, { type: 'number', numberDecimals: 2 }), '3.50')
		assert.equal(cellText('abc', { type: 'number' }), 'abc')
	})

	it('shows the day of a date', () => {
		assert.equal(cellText('2026-12-30 10:00:00', { type: 'datetime' }), 'Dec 30, 2026')
		assert.equal(cellText('not a date', { type: 'datetime' }), 'not a date')
	})

	it('shows the labels of the chosen options of a selection', () => {
		const column = { type: 'selection', selectionOptions: JSON.stringify([{ id: 1, label: 'Open' }, { id: 2, label: 'Done' }]) }
		assert.equal(cellText(2, column), 'Done')
		assert.equal(cellText([1, 2], column), 'Open, Done')
		assert.equal(cellText(9, column), '9')
	})

	it('shows the title of the related row the listing returned in a relation cell', () => {
		const acme = { '@self': { id: 7 }, name: 'Acme', size: 12 }
		assert.equal(cellText(acme, { type: 'relation' }), 'Acme')
		assert.equal(cellText([acme, { '@self': { id: 8 }, name: 'Globex' }], { type: 'relation' }), 'Acme, Globex')
	})

	it('keeps the id of a relation the listing did not extend', () => {
		assert.equal(cellText(8, { type: 'relation' }), '8')
		assert.equal(cellText({ id: 8 }, { type: 'relation' }), '8')
		assert.equal(cellText({ '@self': { id: 9 }, size: 3 }, { type: 'relation' }), '9')
	})

	it('shows nothing for an empty cell and text as it is', () => {
		assert.equal(cellText(null, { type: 'text' }), '')
		assert.equal(cellText('hello', { type: 'text' }), 'hello')
	})
})

describe('relatedTitle', () => {
	it('takes the first non-empty text property of the related row', () => {
		assert.equal(relatedTitle({ '@self': { id: 1 }, size: 3, name: '  ', city: 'Utrecht', note: 'x' }), 'Utrecht')
	})

	it('gives null for a row without a text property', () => {
		assert.equal(relatedTitle({ '@self': { id: 1 }, size: 3 }), null)
	})
})
