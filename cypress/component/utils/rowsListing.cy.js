/**
 * SPDX-FileCopyrightText: 2026 Nextcloud GmbH and Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
import { filterParameter, rowsListingParams } from '../../../src/shared/api/rowsListing.js'

const columns = [
	{ id: 22, type: 'selection', selectionOptions: [{ id: 5, label: 'Alpha' }, { id: 6, label: 'Beta' }] },
	{ id: 23, type: 'text', subtype: 'line' },
	{ id: 24, type: 'selection', subtype: 'check' },
]
const rule = (columnId, id, value) => ({ columnId, operator: { id }, value })

describe('filterParameter', () => {
	it('sends the id of the option whose label was typed on a selection column', () => {
		expect(filterParameter([rule(22, 'is-equal', 'Alpha')], columns)).to.deep.equal({ 22: { 'is-equal': '5' } })
	})

	it('sends the id of a marked option', () => {
		expect(filterParameter([rule(22, 'is-equal', '@selection-id-6')], columns)).to.deep.equal({ 22: { 'is-equal': '6' } })
	})

	it('leaves a text filter and a yes/no filter as typed', () => {
		expect(filterParameter([rule(23, 'contains', 'Alpha'), rule(24, 'is-equal', 'true')], columns))
			.to.deep.equal({ 23: { contains: 'Alpha' }, 24: { 'is-equal': 'true' } })
	})

	it('leaves out a label that no option has and any other magic value', () => {
		expect(filterParameter([rule(22, 'is-equal', 'Gamma'), rule(23, 'is-equal', '@my-name')], columns)).to.equal(null)
	})

	it('keeps working without columns', () => {
		expect(filterParameter([rule(23, 'contains', 'x')])).to.deep.equal({ 23: { contains: 'x' } })
	})
})

describe('rowsListingParams', () => {
	it('carries the option id of a selection filter in the filter parameter', () => {
		const params = rowsListingParams({ page: 2, filters: [rule(22, 'is-equal', 'Beta')], columns })
		expect(params.filter).to.deep.equal({ 22: { 'is-equal': '6' } })
		expect(params.page).to.equal(2)
	})
})
