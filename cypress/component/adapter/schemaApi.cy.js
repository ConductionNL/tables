/**
 * SPDX-FileCopyrightText: 2026 Nextcloud GmbH and Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
import { deleteSchema, TableHasRowsError } from '../../../src/shared/adapter/schemaApi.js'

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
