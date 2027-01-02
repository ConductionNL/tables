/**
 * SPDX-FileCopyrightText: 2026 Nextcloud GmbH and Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
import { translate } from '@nextcloud/l10n'
import { createPinia, setActivePinia } from 'pinia'
import { rowItemKey, useDataStore } from '../../../src/store/data.js'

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

describe('references of the data store', () => {
	const TARGET_TABLE_ID = 12
	const relation = { id: 7, title: 'Client', type: 'relation', subtype: '', tableId: TABLE_ID, mandatory: false, customSettings: { relationType: 'table', targetId: TARGET_TABLE_ID, labelColumn: 1 } }
	const text = column(1, 'Name')
	const row = (id, clientId) => ({ id, tableId: TABLE_ID, data: [{ columnId: 1, value: 'Row ' + id }, { columnId: 7, value: clientId }] })
	const target = id => ({ id, tableId: TARGET_TABLE_ID, data: [{ columnId: 20, value: 'Client ' + id }] })
	let store

	before(() => {
		window.t = translate
	})

	beforeEach(() => {
		setActivePinia(createPinia())
		store = useDataStore()
	})

	it('reads each referenced row once and leaves other columns alone', () => {
		cy.intercept('GET', `**/apps/tables/api/2/tables/${TARGET_TABLE_ID}/rows/31`, ocs(target(31))).as('client31')
		cy.intercept('GET', `**/apps/tables/api/2/tables/${TARGET_TABLE_ID}/rows/32`, ocs(target(32))).as('client32')

		cy.wrap(null).then(() => store.resolveReferences({ rows: [row(1, 31), row(2, 31), row(3, 32), row(4, null)], columns: [text, relation] }))
			.then(resolved => {
				expect(Object.keys(resolved)).to.deep.equal(['7'])
				expect(resolved[7][31].data[0].value).to.equal('Client 31')
				expect(resolved[7][32].id).to.equal(32)
			})
		cy.get('@client31.all').should('have.length', 1)
		cy.get('@client32.all').should('have.length', 1)
	})

	it('answers a row the cache holds without a request', () => {
		cy.intercept('GET', `**/apps/tables/api/2/tables/${TARGET_TABLE_ID}/rows/31`, ocs(target(31))).as('client31')

		cy.wrap(null).then(() => {
			store.rowItems[rowItemKey(false, TARGET_TABLE_ID, 31)] = target(31)
			return store.resolveReferences({ rows: [row(1, 31)], columns: [relation] })
		}).then(resolved => expect(resolved[7][31].id).to.equal(31))
		cy.wait(100)
		cy.get('@client31.all').should('have.length', 0)
	})

	it('reads a reference to a view through the view', () => {
		const viewRelation = { ...relation, customSettings: { relationType: 'view', targetId: VIEW_ID, labelColumn: 1 } }
		cy.intercept('GET', `**/apps/tables/api/2/views/${VIEW_ID}/rows/31`, ocs(target(31))).as('viaView')

		cy.wrap(null).then(() => store.resolveReferences({ rows: [row(1, 31)], columns: [viewRelation] }))
			.then(resolved => expect(resolved[7][31].id).to.equal(31))
		cy.get('@viaView.all').should('have.length', 1)
	})
})
