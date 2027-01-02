/**
 * SPDX-FileCopyrightText: 2026 Nextcloud GmbH and Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
import { createPinia, setActivePinia } from 'pinia'
import { fetchAllRows, filterParameter, listingSorting, pageOnlyFilters, rowsListingParams } from '../../../src/shared/api/rowsListing.js'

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

describe('listingSorting', () => {
	const byName = [{ columnId: 1, mode: 'ASC' }]
	const byDate = [{ columnId: -5, mode: 'DESC' }]

	it('sends the sort of a list page or the saved sort of the table first, as the table shows it', () => {
		expect(listingSorting({ presetSorting: byName, sorting: byDate })).to.equal(byName)
	})

	it('sends the sort the viewer picked without one', () => {
		expect(listingSorting({ sorting: byDate })).to.equal(byDate)
		expect(listingSorting({ presetSorting: [], sorting: byDate })).to.equal(byDate)
	})

	it('sends nothing without any sort', () => {
		expect(listingSorting({})).to.equal(null)
		expect(listingSorting(null)).to.equal(null)
	})
})

describe('pageOnlyFilters', () => {
	it('names the filters the listing cannot express', () => {
		const list = { columnId: 23, operator: { id: 'contains' }, value: ['a', 'b'] }
		const magic = rule(23, 'is-equal', '@my-name')
		const second = rule(23, 'contains', 'y')
		const sent = rule(23, 'contains', 'x')
		expect(pageOnlyFilters([sent, list, magic, second], columns)).to.deep.equal([list, magic, second])
		expect(pageOnlyFilters([sent], columns)).to.deep.equal([])
	})
})

describe('fetchAllRows', () => {
	beforeEach(() => {
		// the rows are read through the data store
		setActivePinia(createPinia())
	})

	it('reads every page at the largest page size', () => {
		cy.intercept('GET', '**/apps/tables/api/2/views/8/rows*', req => {
			const page = Number(new URL(req.url).searchParams.get('page'))
			req.reply({ ocs: { data: { results: [{ id: page }], total: 3, page, pages: 3, limit: 500 } } })
		}).as('page')
		cy.then(() => fetchAllRows({ type: 'view', id: 8 }, { search: 'x' })).then(rows => {
			expect(rows.map(row => row.id)).to.deep.equal([1, 2, 3])
		})
		cy.get('@page.all').should('have.length', 3).then(calls => {
			const params = new URL(calls[0].request.url).searchParams
			expect(params.get('limit')).to.equal('500')
			expect(params.get('search')).to.equal('x')
		})
	})
})
