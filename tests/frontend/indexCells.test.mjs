/*!
 * SPDX-FileCopyrightText: 2026 Nextcloud GmbH and Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

import assert from 'node:assert/strict'
import { describe, it } from 'node:test'
import { cellKind, cellText, columnKey, extendParameter, NOT_ACCESSIBLE, relationTitle } from '../../src/modules/index/indexCells.js'

const status = { id: 4, type: 'selection', subtype: '', selectionOptions: [{ id: 1, label: 'Open' }, { id: 2, label: 'Done' }] }
const customer = { id: 7, technicalName: 'customer', type: 'relation', subtype: '' }

describe('columnKey', () => {
	it('uses the technical name, else column_{id}', () => {
		assert.equal(columnKey({ id: 3, technicalName: 'title' }), 'title')
		assert.equal(columnKey({ id: 3, technicalName: null }), 'column_3')
	})
})

describe('cellKind', () => {
	it('tells the column types apart', () => {
		assert.equal(cellKind({ type: 'text', subtype: 'line' }), 'text')
		assert.equal(cellKind({ type: 'number', subtype: 'stars' }), 'number')
		assert.equal(cellKind({ type: 'datetime', subtype: 'date' }), 'date')
		assert.equal(cellKind({ type: 'datetime', subtype: 'time' }), 'time')
		assert.equal(cellKind({ type: 'datetime', subtype: '' }), 'datetime')
		assert.equal(cellKind({ type: 'selection', subtype: 'multi' }), 'multi-selection')
		assert.equal(cellKind({ type: 'selection', subtype: 'check' }), 'check')
		assert.equal(cellKind(customer), 'relation')
	})
})

describe('extendParameter', () => {
	it('names only the relation columns', () => {
		assert.equal(extendParameter([status, customer, { id: 9, type: 'relation' }]), 'customer,column_9')
		assert.equal(extendParameter([status]), '')
	})
})

describe('cellText', () => {
	it('shows a selection by its label and falls back to the id for an unknown option', () => {
		assert.equal(cellText(status, 2), 'Done')
		assert.equal(cellText(status, 9), '9')
	})

	it('shows a number with its decimals, prefix and suffix', () => {
		const price = { type: 'number', numberDecimals: 2, numberPrefix: '€ ', numberSuffix: '' }
		assert.equal(cellText(price, 3.5), '€ 3.50')
	})

	it('shows dates in UTC by their subtype', () => {
		assert.equal(cellText({ type: 'datetime', subtype: 'date' }, '2026-12-01T09:30:00+00:00'), '2026-12-01')
		assert.equal(cellText({ type: 'datetime', subtype: '' }, '2026-12-01T09:30:00+00:00'), '2026-12-01 09:30')
	})

	it('shows the title of an extended relation target', () => {
		assert.equal(cellText(customer, { '@self': { id: 'u' }, name: 'Acme', size: 3 }), 'Acme')
		assert.equal(cellText(customer, [{ name: 'Acme' }, { name: 'Bram' }]), 'Acme, Bram')
	})

	it('shows no title for a relation the listing left as a row id', () => {
		assert.equal(cellText(customer, '5b0c8f3e-7a1d'), NOT_ACCESSIBLE)
		assert.equal(cellText(customer, [{ name: 'Acme' }, 'hidden-id']), NOT_ACCESSIBLE)
	})

	it('shows nothing for an empty cell', () => {
		assert.equal(cellText(customer, null), '')
		assert.equal(cellText(status, ''), '')
	})
})

describe('relationTitle', () => {
	it('skips the metadata and non-text values', () => {
		assert.equal(relationTitle({ '@self': { id: 1 }, count: 4, name: '', label: 'Second' }), 'Second')
		assert.equal(relationTitle({ count: 4 }), '')
	})
})
