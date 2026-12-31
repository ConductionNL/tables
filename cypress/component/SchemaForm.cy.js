/*!
 * SPDX-FileCopyrightText: 2026 Nextcloud GmbH and Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

import { translate } from '@nextcloud/l10n'
import SchemaForm from '../../src/modules/grid/SchemaForm.vue'

window.t = translate

const properties = {
	backgroundImage: { type: 'file', title: 'Background image', default: '', hint: 'An image from your files.', mimeTypes: ['image/png', 'image/jpeg'] },
}

describe('SchemaForm', () => {
	it('offers a file from Files for a file setting, such as the background image of a header', () => {
		cy.mount(SchemaForm, { props: { properties, modelValue: { backgroundImage: '' } } })

		cy.get('[data-cy="fileFieldPick"]').should('contain.text', 'Choose a file')
	})

	it('shows a chosen file as a file to change', () => {
		cy.intercept('GET', '**/core/preview*', { statusCode: 404 })
		cy.mount(SchemaForm, { props: { properties, modelValue: { backgroundImage: '42' } } })

		cy.get('[data-cy="fileFieldPick"]').should('contain.text', 'Change file')
	})
})
