/**
 * SPDX-FileCopyrightText: 2026 Nextcloud GmbH and Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
import { translate } from '@nextcloud/l10n'
import SchemaForm from '../../src/modules/grid/SchemaForm.vue'

window.t = translate

const properties = {
	backgroundImage: { type: 'file', title: 'Background image', default: '', hint: 'An image from your files.' },
}

describe('SchemaForm', () => {
	it('shows the chosen image path and removes it', () => {
		const onUpdate = cy.spy().as('update')
		cy.mount(SchemaForm, { props: { properties, modelValue: { backgroundImage: '/Photos/a.jpg' }, 'onUpdate:modelValue': onUpdate } })

		cy.get('[data-cy="widgetFieldBackgroundImage"] input').should('have.value', '/Photos/a.jpg').and('have.attr', 'readonly')
		cy.get('[data-cy="widgetFieldBackgroundImagePick"]').should('contain.text', 'Choose from Files')
		cy.get('[data-cy="widgetFieldBackgroundImageClear"]').click()
		cy.get('@update').should('have.been.calledWith', { backgroundImage: '' })
	})

	it('offers no remove button without an image', () => {
		cy.mount(SchemaForm, { props: { properties, modelValue: { backgroundImage: '' } } })

		cy.get('[data-cy="widgetFieldBackgroundImagePick"]').should('exist')
		cy.get('[data-cy="widgetFieldBackgroundImageClear"]').should('not.exist')
	})
})
