/**
 * SPDX-FileCopyrightText: 2027 Nextcloud GmbH and Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
import { translate as t } from '@nextcloud/l10n'
import ApplicationShell from '../../src/modules/application/ApplicationShell.vue'

/**
 * Mounts the shell with a slot that stands for the pages of the application.
 *
 * @param {object} props the props of the shell
 */
function mountShell(props) {
	cy.mount(ApplicationShell, {
		props,
		slots: { default: () => 'The pages of the application' },
		global: { mixins: [{ methods: { t } }] },
	})
}

describe('ApplicationShell', () => {
	it('says the application was not found and offers a way back to Tables', () => {
		mountShell({ loading: false, application: null })

		cy.get('[data-cy="application-not-found"]').should('contain.text', 'This application could not be found')
		cy.get('[data-cy="application-not-found"]').should('contain.text', 'It does not exist, or you may not open it.')
		cy.get('[data-cy="application-not-found"] a').should('contain.text', 'Back to Tables')
			.and('have.attr', 'href').and('match', /\/apps\/tables\/$/)
		cy.contains('The pages of the application').should('not.exist')
	})

	it('shows the application once it is loaded', () => {
		mountShell({ loading: false, application: { id: 4, name: 'Projects', requiredApps: ['deck'], setupSteps: [{ id: 'import' }] } })

		cy.contains('The pages of the application').should('be.visible')
		cy.get('[data-cy="application-not-found"]').should('not.exist')
	})

	it('shows the loading state while the application is fetched', () => {
		mountShell({ loading: true, application: null })

		cy.get('.application-shell').should('have.attr', 'data-phase', 'loading')
		cy.contains('The pages of the application').should('not.exist')
	})
})
