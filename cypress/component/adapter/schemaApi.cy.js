/**
 * SPDX-FileCopyrightText: 2026 Nextcloud GmbH and Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
import { ColumnsRemovalError, deleteSchema, saveSchema, SchemaConflictError, SchemaSaveError, TableHasRowsError } from '../../../src/shared/adapter/schemaApi.js'

describe('deleteSchema', () => {
	it('refuses a table with rows until deleteRows is given, without a request', async () => {
		cy.intercept('DELETE', '**/api/2/tables/*', cy.spy().as('delete'))
		let refusal = null
		try {
			await deleteSchema({ id: 3, rowsCount: 12 })
		} catch (e) {
			refusal = e
		}
		expect(refusal).to.be.instanceOf(TableHasRowsError)
		expect(refusal.rowCount).to.equal(12)
		cy.get('@delete').should('not.have.been.called')
	})

	it('deletes an empty table, and a table with rows once deleteRows is given', () => {
		cy.intercept('DELETE', '**/api/2/tables/*', { body: { ocs: { data: { id: 3 } } } }).as('delete')
		cy.then(() => deleteSchema({ id: 3, rowsCount: 0 })).its('id').should('equal', 3)
		cy.then(() => deleteSchema({ id: 3, rowsCount: 12 }, { deleteRows: true })).its('id').should('equal', 3)
		cy.get('@delete.all').should('have.length', 2)
	})
})

describe('saveSchema', () => {
	const ocs = data => ({ body: { ocs: { meta: { status: 'ok', statuscode: 200 }, data } } })
	const name = { id: 1, type: 'text', subtype: 'line', title: 'Name', mandatory: false, tableId: 3, lastEditAt: '2026-12-29 10:00:00' }
	const city = { id: 2, type: 'text', subtype: 'line', title: 'City', mandatory: false, tableId: 3, lastEditAt: '2026-12-29 10:00:00' }
	const table = { id: 3 }

	it('sends only what changed, creates new columns on the table and leaves unchanged ones alone', () => {
		cy.intercept('GET', '**/api/2/columns/1', ocs(name)).as('read1')
		cy.intercept('GET', '**/api/2/columns/2', ocs(city)).as('read2')
		cy.intercept('PUT', '**/api/2/columns/text/1', req => req.reply(ocs({ ...name, ...req.body }))).as('update')
		cy.intercept('POST', '**/api/2/columns/number', req => req.reply(ocs({ id: 9, ...req.body }))).as('create')

		cy.then(() => saveSchema(table, [{ ...name, title: 'Full name' }, city, { type: 'number', title: 'Age', mandatory: false }], [name, city]))
			.then(result => {
				expect(result.updated.map(c => c.title)).to.deep.equal(['Full name'])
				expect(result.created.map(c => c.id)).to.deep.equal([9])
				expect(result.removed).to.have.length(0)
			})
		cy.wait('@update').its('request.body').should('deep.equal', { title: 'Full name' })
		cy.wait('@create').its('request.body').should('deep.equal', { title: 'Age', mandatory: false, baseNodeId: 3, baseNodeType: 'table' })
		cy.get('@read2.all').should('have.length', 0)
	})

	it('refuses to remove a column until confirmRemovals is given, without a request', async () => {
		cy.intercept('DELETE', '**/api/2/columns/*', cy.spy().as('delete'))
		cy.intercept('GET', '**/api/2/columns/*', cy.spy().as('read'))
		let refusal = null
		try {
			await saveSchema(table, [name], [name, city])
		} catch (e) {
			refusal = e
		}
		expect(refusal).to.be.instanceOf(ColumnsRemovalError)
		expect(refusal.columns).to.deep.equal([{ id: 2, title: 'City' }])
		cy.get('@delete').should('not.have.been.called')
		cy.get('@read').should('not.have.been.called')
	})

	it('removes a column once confirmRemovals is given', () => {
		cy.intercept('GET', '**/api/2/columns/2', ocs(city))
		cy.intercept('DELETE', '**/api/2/columns/2', ocs(city)).as('delete')
		cy.then(() => saveSchema(table, [name], [name, city], { confirmRemovals: true }))
			.its('removed').should('have.length', 1)
		cy.get('@delete.all').should('have.length', 1)
	})

	it('writes nothing when a column changed on the server since it was loaded', () => {
		cy.intercept('GET', '**/api/2/columns/1', ocs({ ...name, title: 'Client', lastEditAt: '2026-12-29 11:00:00' }))
		cy.intercept('PUT', '**/api/2/columns/**', cy.spy().as('update'))
		cy.intercept('POST', '**/api/2/columns/**', cy.spy().as('create'))

		cy.then(() => saveSchema(table, [{ ...name, title: 'Full name' }, { type: 'text', title: 'New' }], [name]).then(() => null, e => e))
			.then(error => {
				expect(error).to.be.instanceOf(SchemaConflictError)
				expect(error.columns[0].title).to.equal('Client')
			})
		cy.get('@update').should('not.have.been.called')
		cy.get('@create').should('not.have.been.called')
	})

	it('sends a removal, a change and a creation in one save, and says which failed', () => {
		const order = []
		cy.intercept('GET', '**/api/2/columns/1', ocs(name))
		cy.intercept('GET', '**/api/2/columns/2', ocs(city))
		cy.intercept('PUT', '**/api/2/columns/text/1', req => {
			order.push('update')
			req.reply(ocs({ ...name, ...req.body }))
		})
		cy.intercept('POST', '**/api/2/columns/number', req => {
			order.push('create')
			req.reply(ocs({ id: 9, ...req.body }))
		})
		cy.intercept('DELETE', '**/api/2/columns/2', req => {
			order.push('delete')
			req.reply({ statusCode: 500, body: { ocs: { meta: { status: 'failure', statuscode: 500 }, data: { message: 'An unexpected error occurred.' } } } })
		})

		cy.then(() => saveSchema(table, [{ ...name, title: 'Full name' }, { type: 'number', title: 'Age', mandatory: false }], [name, city], { confirmRemovals: true }).then(() => null, e => e))
			.then(error => {
				expect(order).to.deep.equal(['update', 'create', 'delete'])
				expect(error).to.be.instanceOf(SchemaSaveError)
				expect(error.saved.updated.map(c => c.title)).to.deep.equal(['Full name'])
				expect(error.saved.created.map(c => c.id)).to.deep.equal([9])
				expect(error.saved.removed).to.have.length(0)
				expect(error.failed.map(({ action, column }) => [action, column.id])).to.deep.equal([['removed', 2]])
			})
	})
})
