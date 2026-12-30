/*!
 * SPDX-FileCopyrightText: 2026 Nextcloud GmbH and Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

import { pagesOnServer, scrollToTop, ROWS_PAGING_THRESHOLD_DEFAULT } from '../../../src/shared/utils/rowsPaging.js'
import { filterParameter, rowsListingParams } from '../../../src/shared/api/rowsListing.js'

const columns = [
	{ id: 22, type: 'selection', selectionOptions: [{ id: 5, label: 'Alpha' }, { id: 6, label: 'Beta' }] },
]
const filters = [{ columnId: 22, operator: { id: 'is-equal' }, value: 'Alpha' }]

describe('filtering on both sides of the paging threshold', () => {
	it('keeps the table on the client at the threshold and pages above it', () => {
		const threshold = ROWS_PAGING_THRESHOLD_DEFAULT
		expect(pagesOnServer({ rowsCount: threshold }, threshold)).to.equal(false)
		expect(pagesOnServer({ rowsCount: threshold + 50 }, threshold)).to.equal(true)
	})

	it('never pages when the threshold is 0', () => {
		expect(pagesOnServer({ rowsCount: 100000 }, 0)).to.equal(false)
	})

	it('asks the server for the option the user typed, so a paged table filters like a small one', () => {
		const typedLabel = filters[0].value
		const optionId = columns[0].selectionOptions.find((option) => option.label === typedLabel).id
		const { filter } = rowsListingParams({ page: 1, filters, columns })
		expect(filter).to.deep.equal({ 22: { 'is-equal': String(optionId) } })
	})

	it('sends no filter when the typed label matches no option instead of a request the server refuses', () => {
		const unknown = [{ columnId: 22, operator: { id: 'is-equal' }, value: 'Nope' }]
		expect(filterParameter(unknown, columns)).to.equal(null)
	})
})

describe('scrollToTop', () => {
	it('puts a scrolled ancestor back at the top', () => {
		const parent = document.createElement('div')
		const child = document.createElement('div')
		parent.appendChild(child)
		document.body.appendChild(parent)
		parent.style.cssText = 'height:50px;overflow:auto'
		child.style.height = '500px'
		parent.scrollTop = 200
		expect(parent.scrollTop).to.be.greaterThan(0)
		scrollToTop(child)
		expect(parent.scrollTop).to.equal(0)
		parent.remove()
	})

	it('copes with no element', () => {
		expect(() => scrollToTop(null)).not.to.throw()
	})
})
