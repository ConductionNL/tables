/**
 * SPDX-FileCopyrightText: 2026 Nextcloud GmbH and Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
import { translate } from '@nextcloud/l10n'
import { createPinia, setActivePinia } from 'pinia'
import { useDataStore } from '../../../src/store/data.js'

const TABLE_ID = 4
const VIEW_ID = 6

const ocs = data => ({ body: { ocs: { meta: { status: 'ok', statuscode: 200 }, data } } })
const column = (id, title) => ({ id, title, type: 'text', subtype: 'line', tableId: TABLE_ID, mandatory: false })

describe('schema cache of the data store', () => {
	let store

	before(() => {
		window.t = translate
	})

	beforeEach(() => {
		setActivePinia(createPinia())
		store = useDataStore()
	})

	it('reads the columns of a table once and answers the second call from the cache', () => {
		cy.intercept('GET', `**/apps/tables/api/2/columns/table/${TABLE_ID}`, ocs([column(1, 'Name'), column(2, 'City')])).as('columns')

		cy.wrap(null).then(() => store.fetchSchema({ isView: false, elementId: TABLE_ID }))
		cy.wrap(null).then(() => store.fetchSchema({ isView: false, elementId: TABLE_ID }))
			.then(columns => expect(columns.map(c => c.title)).to.deep.equal(['Name', 'City']))
		cy.get('@columns.all').should('have.length', 1)
	})

	it('reads a registered name through the source it was registered with', () => {
		cy.intercept('GET', `**/apps/tables/api/2/columns/view/${VIEW_ID}`, ocs([column(3, 'Status')])).as('viewColumns')

		cy.wrap(null).then(() => {
			store.registerType('case', { isView: true, elementId: VIEW_ID })
			return store.fetchSchema({ type: 'case' })
		}).then(columns => expect(columns.map(c => c.id)).to.deep.equal([3]))
		cy.get('@viewColumns.all').should('have.length', 1)
	})

	it('answers an unknown name with null and makes no request', () => {
		cy.intercept('GET', '**/apps/tables/api/2/columns/**', ocs([])).as('any')

		cy.wrap(null).then(() => store.fetchSchema({ type: 'unknown' })).then(columns => expect(columns).to.equal(null))
		cy.wait(100)
		cy.get('@any.all').should('have.length', 0)
	})

	it('shares one request between two calls in flight and reads again when forced', () => {
		cy.intercept('GET', `**/apps/tables/api/2/columns/table/${TABLE_ID}`, { ...ocs([column(1, 'Name')]), delay: 200 }).as('columns')

		cy.wrap(null).then(() => Promise.all([
			store.fetchSchema({ isView: false, elementId: TABLE_ID }),
			store.fetchSchema({ isView: false, elementId: TABLE_ID }),
		])).then(([first, second]) => expect(first).to.equal(second))
		cy.get('@columns.all').should('have.length', 1)

		cy.wrap(null).then(() => store.fetchSchema({ isView: false, elementId: TABLE_ID, force: true }))
		cy.get('@columns.all').should('have.length', 2)
	})

	it('drops the cached columns when a column is added', () => {
		cy.intercept('GET', `**/apps/tables/api/2/columns/table/${TABLE_ID}`, ocs([column(1, 'Name')])).as('columns')
		cy.intercept('POST', '**/apps/tables/api/1/columns', { body: column(2, 'City') }).as('create')

		cy.wrap(null).then(() => store.fetchSchema({ isView: false, elementId: TABLE_ID }))
		cy.wrap(null).then(() => {
			store.columns[String(TABLE_ID)] = []
			return store.insertNewColumn({ isView: false, elementId: TABLE_ID, data: { title: 'City' } })
		})
		cy.wrap(null).then(() => store.fetchSchema({ isView: false, elementId: TABLE_ID }))
		cy.get('@columns.all').should('have.length', 2)
	})

	it('keeps a registered name when the state is cleared', () => {
		cy.wrap(null).then(() => {
			store.registerType('case', { isView: false, elementId: TABLE_ID })
			store.clearState()
			expect(store.types.case).to.deep.equal({ isView: false, elementId: TABLE_ID })
		})
	})
})
