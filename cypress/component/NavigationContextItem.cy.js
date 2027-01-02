/**
 * SPDX-FileCopyrightText: 2026 Nextcloud GmbH and Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
import { emit } from '@nextcloud/event-bus'
import { translate as t, translatePlural as n } from '@nextcloud/l10n'
import { createPinia } from 'pinia'
import { createMemoryHistory, createRouter } from 'vue-router'
import NavigationContextItem from '../../src/modules/navigation/partials/NavigationContextItem.vue'

const context = { id: 3, name: 'Team board', iconName: null, owner: 'admin', ownerType: 0, sharing: {} }

/**
 * Mounts the navigation entry of the application inside a router, as the navigation does.
 *
 * @param {object} shown the application
 */
function mountItem(shown = context) {
	// The actions menu opens its popover in the navigation
	cy.document().then(doc => {
		if (!doc.getElementById('app-navigation-vue')) {
			const container = doc.createElement('div')
			container.id = 'app-navigation-vue'
			doc.body.appendChild(container)
		}
	})
	const router = createRouter({ history: createMemoryHistory(), routes: [{ path: '/:path(.*)*', component: { render: () => null } }] })
	cy.mount(NavigationContextItem, { props: { context: shown }, global: { plugins: [createPinia(), router], mixins: [{ methods: { t, n } }] } })
}

describe('NavigationContextItem', () => {
	it('gives the focus back to its actions once the edit dialog of the application closes', () => {
		mountItem()
		cy.get('[data-cy="navigationContextItem"] .action-item__menutoggle').should('exist')

		cy.then(() => emit('tables:context:edit:closed', 4))
		cy.focused().should('not.exist')

		cy.then(() => emit('tables:context:edit:closed', 3))
		cy.focused().should('have.class', 'action-item__menutoggle')
	})

	it('offers Edit application to whoever the server lets manage it, not only its owner', () => {
		mountItem({ ...context, owner: 'alice', canManage: true })
		cy.get('[data-cy="navigationContextItem"] .action-item__menutoggle').click({ force: true })
		cy.get('[data-cy="navigationContextEditBtn"]').should('exist')
	})

	it('offers a manager who is not the owner the application file, and says so when the download fails', () => {
		cy.intercept('GET', '**/apps/tables/api/2/applications/3/archive*', { statusCode: 500, body: '' }).as('archive')
		mountItem({ ...context, owner: 'alice', canManage: true })
		cy.get('[data-cy="navigationContextItem"] .action-item__menutoggle').click({ force: true })
		cy.get('[data-cy="navigationContextDownloadFileBtn"]').click()
		cy.wait('@archive')
		cy.contains('Could not download the application file.').should('exist')
	})

	it('hides Edit application from a member who may not manage it', () => {
		mountItem({ ...context, canManage: false })
		cy.get('[data-cy="navigationContextItem"] .action-item__menutoggle').click({ force: true })
		cy.get('[role="menu"]').should('exist')
		cy.get('[data-cy="navigationContextEditBtn"]').should('not.exist')
	})
})
