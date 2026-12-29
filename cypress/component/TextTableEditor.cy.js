/**
 * SPDX-FileCopyrightText: 2026 Nextcloud GmbH and Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
import TextTableEditor from '../../src/modules/grid/TextTableEditor.vue'

/**
 * Mounts the editor with v-model: every update becomes its new value and is kept in `@current`.
 *
 * @param {{headers: string[], rows: string[][]}|null} table the table to start with
 * @param {object} props other props of the editor
 */
function mountEditor(table, props = {}) {
	const current = { table }
	let mounted = null
	cy.wrap(current).as('current')
	cy.mount(TextTableEditor, {
		props: {
			modelValue: table,
			label: 'Opening hours',
			...props,
			'onUpdate:modelValue': value => {
				current.table = value
				mounted.setProps({ modelValue: value })
			},
		},
	}).then(({ wrapper }) => {
		mounted = wrapper
	})
}

/**
 * @return {Cypress.Chainable} the current table
 */
function currentTable() {
	return cy.get('@current').its('table')
}

describe('TextTableEditor', () => {
	it('builds a table from nothing: a column, its title and a row of cells', () => {
		mountEditor(null)

		cy.get('[data-cy="textTableEditorAddRow"]').should('be.disabled')
		cy.get('[data-cy="textTableEditorAddColumn"]').click()
		cy.get('[data-cy="textTableEditorHeader"]').type('Day')
		cy.get('[data-cy="textTableEditorAddColumn"]').click()
		cy.get('[data-cy="textTableEditorHeader"]').eq(1).type('Hours')
		cy.get('[data-cy="textTableEditorAddRow"]').click()
		cy.get('[data-cy="textTableEditorCell"]').eq(0).type('Monday')
		cy.get('[data-cy="textTableEditorCell"]').eq(1).type('9 to 17')

		currentTable().should('deep.equal', { headers: ['Day', 'Hours'], rows: [['Monday', '9 to 17']] })
	})

	it('names every field by its column and row', () => {
		mountEditor({ headers: ['Day'], rows: [['Monday']] })

		cy.get('th').should('have.attr', 'scope', 'col')
		cy.contains('label', 'Title of column 1').should('exist')
		cy.contains('label', 'Row 1, column 1').should('exist')
		cy.get('[aria-label="Remove row 1"]').should('exist')
	})

	it('removes a column from every row, and every row with the last column', () => {
		mountEditor({ headers: ['Day', 'Hours'], rows: [['Monday', '9'], ['Tuesday', '10']] })

		cy.get('[data-cy="textTableEditorRemoveColumn"]').eq(0).click()
		currentTable().should('deep.equal', { headers: ['Hours'], rows: [['9'], ['10']] })
		cy.get('[data-cy="textTableEditorRemoveRow"]').eq(1).click()
		currentTable().should('deep.equal', { headers: ['Hours'], rows: [['9']] })
		cy.get('[data-cy="textTableEditorRemoveColumn"]').click()
		currentTable().should('deep.equal', { headers: [], rows: [] })
	})

	it('stops adding at the limits the server keeps', () => {
		mountEditor({ headers: ['A', 'B'], rows: [['a', 'b']] }, { maxColumns: 2, maxRows: 1 })

		cy.get('[data-cy="textTableEditorAddColumn"]').should('be.disabled')
		cy.get('[data-cy="textTableEditorAddRow"]').should('be.disabled')
	})

	it('scrolls the table inside the form on a phone, not the page', () => {
		cy.viewport(360, 640)
		mountEditor({ headers: ['A', 'B', 'C', 'D'], rows: [['a', 'b', 'c', 'd']] })

		cy.get('.text-table-editor__scroll').should('have.css', 'overflow-x', 'auto')
		cy.document().its('documentElement.scrollWidth').should('be.lte', 360)
	})
})
