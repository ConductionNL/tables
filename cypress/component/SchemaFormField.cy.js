/**
 * SPDX-FileCopyrightText: 2026 Nextcloud GmbH and Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
import SchemaForm from '../../src/modules/grid/SchemaForm.vue'

const properties = {
	titleField: { type: 'field', title: 'Name rows by', default: '' },
}

const columns = [
	{ id: 11, title: 'Name', type: 'text' },
	{ id: 12, title: 'Amount', type: 'number' },
]

/**
 * @param {object|null} source the table or view of the widget
 * @param {object} modelValue the settings
 */
function mountForm(source, modelValue = { titleField: '' }) {
	cy.mount(SchemaForm, { props: { properties, modelValue, source } }).then(({ wrapper }) => {
		cy.wrap(wrapper).as('wrapper')
	})
}

describe('SchemaForm field setting', () => {
	it('lists the columns of the source, read without reading a row', () => {
		cy.intercept('GET', '**/apps/tables/api/2/columns/view/5', { ocs: { data: columns } }).as('columns')
		cy.intercept('GET', '**/apps/tables/api/2/**/rows*', cy.spy().as('rows'))
		mountForm({ type: 'view', id: 5 }, { titleField: '12' })
		cy.wait('@columns')
		cy.get('[data-cy="widgetFieldTitleField"]').should('contain.text', 'Amount')
		cy.get('@rows').should('not.have.been.called')
	})

	it('stores the column id as text when a column is picked', () => {
		cy.intercept('GET', '**/apps/tables/api/2/columns/table/3', { ocs: { data: columns } }).as('columns')
		mountForm({ type: 'table', id: 3 })
		cy.wait('@columns')
		cy.get('[data-cy="widgetFieldTitleField"] input').click()
		cy.contains('li', 'Name').click()
		cy.get('@wrapper').then(wrapper => {
			expect(wrapper.emitted('update:modelValue').at(-1)[0]).to.deep.equal({ titleField: '11' })
		})
	})

	it('is disabled and reads nothing without a source', () => {
		cy.intercept('GET', '**/apps/tables/api/2/columns/**', cy.spy().as('columns'))
		mountForm(null)
		cy.get('[data-cy="widgetFieldTitleField"] input').should('be.disabled')
		cy.get('@columns').should('not.have.been.called')
	})
})
