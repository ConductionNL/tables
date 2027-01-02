/**
 * SPDX-FileCopyrightText: 2026 Nextcloud GmbH and Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
import { translate } from '@nextcloud/l10n'
import { createPinia, setActivePinia } from 'pinia'
import { rowItemKey, rowPageKey, useDataStore } from '../../../src/store/data.js'
import { useTablesStore } from '../../../src/store/store.js'

const TABLE_ID = 4
const VIEW_ID = 6
const OTHER_TABLE_ID = 9

const ocs = data => ({ body: { ocs: { meta: { status: 'ok', statuscode: 200 }, data } } })
const page = (...ids) => ocs({ results: ids.map(id => ({ id, tableId: TABLE_ID, data: [] })), total: ids.length, page: 1, pages: 1, limit: 25 })

describe('row cache of the data store', () => {
	let store

	before(() => {
		window.t = translate
	})

	beforeEach(() => {
		setActivePinia(createPinia())
		useTablesStore().setViews([{ id: VIEW_ID, tableId: TABLE_ID }])
		store = useDataStore()
	})

	it('keys a page by source and query, whatever the order of the query', () => {
		expect(rowPageKey(false, TABLE_ID, { page: 1, sort: 'name' })).to.equal(rowPageKey(false, TABLE_ID, { sort: 'name', page: 1 }))
		expect(rowPageKey(false, TABLE_ID, { filter: { a: '1', b: '2' } })).to.equal(rowPageKey(false, TABLE_ID, { filter: { b: '2', a: '1' } }))
		expect(rowPageKey(false, TABLE_ID, { page: 1 })).not.to.equal(rowPageKey(true, TABLE_ID, { page: 1 }))
		expect(rowPageKey(false, TABLE_ID, { page: 1 })).not.to.equal(rowPageKey(false, TABLE_ID, { page: 2 }))
		expect(rowPageKey(false, TABLE_ID, { search: '' })).to.equal(rowPageKey(false, TABLE_ID, {}))
	})

	it('answers a cached page without a second call', () => {
		cy.intercept('GET', `**/apps/tables/api/2/tables/${TABLE_ID}/rows*`, page(1, 2)).as('rows')

		cy.wrap(null).then(() => store.fetchRowPage({ isView: false, elementId: TABLE_ID, query: { page: 1 } }))
		cy.wrap(null).then(() => store.fetchRowPage({ isView: false, elementId: TABLE_ID, query: { page: 1 } }))
			.its('results').should('have.length', 2)
		cy.get('@rows.all').should('have.length', 1)
		cy.wrap(null).then(() => expect(store.rowItems[rowItemKey(false, TABLE_ID, 2)].id).to.equal(2))
	})

	it('shares one request between two identical calls in flight', () => {
		cy.intercept('GET', `**/apps/tables/api/2/tables/${TABLE_ID}/rows*`, { ...page(1), delay: 200 }).as('rows')

		cy.wrap(null).then(() => Promise.all([
			store.fetchRowPage({ isView: false, elementId: TABLE_ID, query: { page: 1, limit: 25 } }),
			store.fetchRowPage({ isView: false, elementId: TABLE_ID, query: { limit: 25, page: 1 } }),
		])).then(([first, second]) => expect(first).to.equal(second))
		cy.get('@rows.all').should('have.length', 1)
	})

	it('drops the pages of the table and its views when a row changes, and keeps other tables', () => {
		cy.intercept('GET', `**/apps/tables/api/2/tables/${TABLE_ID}/rows*`, page(1)).as('tableRows')
		cy.intercept('GET', `**/apps/tables/api/2/views/${VIEW_ID}/rows*`, page(1)).as('viewRows')
		cy.intercept('GET', `**/apps/tables/api/2/tables/${OTHER_TABLE_ID}/rows*`, ocs({ results: [{ id: 50, tableId: OTHER_TABLE_ID }], total: 1, page: 1, pages: 1 })).as('otherRows')
		cy.intercept('PUT', `**/apps/tables/api/2/views/${VIEW_ID}/rows/1`, ocs({ id: 1, tableId: TABLE_ID, data: [{ columnId: 3, value: 'new' }] }))

		cy.wrap(null).then(() => Promise.all([
			store.fetchRowPage({ isView: false, elementId: TABLE_ID }),
			store.fetchRowPage({ isView: true, elementId: VIEW_ID }),
			store.fetchRowPage({ isView: false, elementId: OTHER_TABLE_ID }),
		]))
		cy.wrap(null).then(() => store.updateRow({ id: 1, isView: true, elementId: VIEW_ID, data: {} }))
		cy.wrap(null).then(() => {
			expect(Object.keys(store.rowPages)).to.deep.equal([rowPageKey(false, OTHER_TABLE_ID, {})])
			expect(store.rowItems[rowItemKey(true, VIEW_ID, 1)].data[0].value).to.equal('new')
		})
		cy.wrap(null).then(() => store.fetchRowPage({ isView: true, elementId: VIEW_ID }))
		cy.get('@viewRows.all').should('have.length', 2)
		cy.get('@otherRows.all').should('have.length', 1)
	})

	it('drops the cached row and its links after a delete', () => {
		cy.intercept('GET', `**/apps/tables/api/2/tables/${TABLE_ID}/rows*`, page(1, 2))
		cy.intercept('DELETE', `**/apps/tables/api/2/tables/${TABLE_ID}/rows/2`, ocs({ id: 2 }))

		cy.wrap(null).then(() => store.fetchRowPage({ isView: false, elementId: TABLE_ID }))
		cy.wrap(null).then(() => {
			store.rowLinks[2] = []
			return store.removeRow({ rowId: 2, isView: false, elementId: TABLE_ID })
		})
		cy.wrap(null).then(() => {
			expect(store.rowItems[rowItemKey(false, TABLE_ID, 2)]).to.equal(undefined)
			expect(store.rowLinks[2]).to.equal(undefined)
			expect(store.rowPages).to.deep.equal({})
		})
	})

	it('does not store a page whose request was invalidated while it ran', () => {
		cy.intercept('GET', `**/apps/tables/api/2/tables/${TABLE_ID}/rows*`, { ...page(1), delay: 300 })

		cy.wrap(null).then(() => {
			const request = store.fetchRowPage({ isView: false, elementId: TABLE_ID })
			store.invalidateRowPages(TABLE_ID)
			return request
		}).then(() => expect(store.rowPages).to.deep.equal({}))
	})
})
