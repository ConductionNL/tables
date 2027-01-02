/*!
 * SPDX-FileCopyrightText: 2027 Nextcloud GmbH and Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

import CustomTable from '../../src/shared/components/ncTable/sections/CustomTable.vue'
import { ColumnTypes } from '../../src/shared/components/ncTable/mixins/columnHandler.js'
import TextLineColumn from '../../src/shared/components/ncTable/mixins/columnsTypes/textLine.js'

const ROW = '[data-cy="customTableRow"]'

describe('Row activation in the table layout', () => {
	const columns = [new TextLineColumn({ id: 1, title: 'Name', type: ColumnTypes.TextLine })]
	const rows = [{ id: 7, data: [{ columnId: 1, value: 'a row' }] }]
	const detailRoute = { name: 'contextPageRow', params: { contextId: 3, pageId: 5, rowId: 7 } }

	it('opens the detail page of the row, as a card does, when the row opens on click', () => {
		const router = { push: cy.stub().resolves() }
		mountTable(columns, rows, { tablesRowOpensOnClick: true, tablesRowLink: () => detailRoute }, router).then(({ wrapper }) => {
			cy.get(`${ROW} td`).first().click({ force: true })
			.then(() => {
				expect(router.push).to.have.been.calledOnceWith(detailRoute)
				expect(wrapper.emitted('edit-row')).to.equal(undefined)
			})
		})
	})

	it('opens the edit dialog when the table has no detail page', () => {
		const router = { push: cy.stub().resolves() }
		mountTable(columns, rows, { tablesRowOpensOnClick: true, tablesRowLink: () => null }, router).then(({ wrapper }) => {
			cy.get(`${ROW} td`).first().click({ force: true })
			.then(() => {
				expect(router.push).not.to.have.been.called
				expect(wrapper.emitted('edit-row')).to.deep.equal([[7]])
			})
		})
	})

	it('leaves a row click alone outside a data widget', () => {
		const router = { push: cy.stub().resolves() }
		mountTable(columns, rows, { tablesRowLink: () => detailRoute }, router).then(({ wrapper }) => {
			cy.get(`${ROW} td`).first().click({ force: true })
			.then(() => {
				expect(router.push).not.to.have.been.called
				expect(wrapper.emitted('edit-row')).to.equal(undefined)
			})
		})
	})
})

/**
 * Mounts CustomTable in the table layout.
 *
 * @param {Array} columns the parsed columns
 * @param {Array} rows the rows to render
 * @param {object} provide what the page around the table provides
 * @param {object} router the router the table navigates with
 * @return {Cypress.Chainable} the mount result
 */
function mountTable(columns, rows, provide, router) {
	return cy.mount(CustomTable, {
		props: {
			columns,
			rows,
			elementId: 1,
			isView: false,
			layout: 'table',
			viewSettings: {},
			viewSetting: {},
			config: { canReadRows: true, canEditRows: true },
		},
		global: { provide, mocks: { $router: router } },
	})
}
