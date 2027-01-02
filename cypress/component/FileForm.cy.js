/**
 * SPDX-FileCopyrightText: 2027 Nextcloud GmbH and Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
import FileForm from '../../src/shared/components/ncTable/partials/rowTypePartials/FileForm.vue'

const column = { id: 4, title: 'Permit', mandatory: false, customSettings: {} }

describe('FileForm', () => {
	it('says No access for a file the editor cannot open, instead of no file', () => {
		cy.mount(FileForm, { props: { column, value: { accessible: false } } })
		cy.get('[data-cy="fileFormNoAccess"]').should('contain.text', 'No access')
		cy.get('.file-row-form').should('not.contain.text', 'No file chosen')
		cy.contains('button', 'Replace file').should('exist')
	})

	it('names the chosen file, and says when there is none', () => {
		cy.mount(FileForm, { props: { column, value: { id: 7, name: 'permit.pdf' } } })
		cy.get('.file-row-form').should('contain.text', 'permit.pdf')
		cy.mount(FileForm, { props: { column, value: null } })
		cy.get('.file-row-form').should('contain.text', 'No file chosen')
	})
})
