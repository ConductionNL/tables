/*!
 * SPDX-FileCopyrightText: 2027 Nextcloud GmbH and Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

import { translate as t, translatePlural as n } from '@nextcloud/l10n'
import MenuItemGroups from '../../src/modules/modals/MenuItemGroups.vue'

const item = { id: 9, displayTitle: 'Clients', groups: ['intake'] }

/**
 * Mounts the groups dialog of menu item 9 of application 4, with spies on its events.
 */
function mountDialog() {
	cy.intercept('GET', '**/apps/files_sharing/api/v1/sharees*', { ocs: { data: { exact: { groups: [] }, groups: [] } } })
	const onSaved = cy.spy().as('saved')
	const onClose = cy.spy().as('close')
	cy.mount(MenuItemGroups, {
		props: { contextId: 4, item, onSaved, onClose },
		global: { mixins: [{ methods: { t, n } }] },
	})
}

describe('MenuItemGroups', () => {
	it('emits the saved item and closes when the save succeeds', () => {
		cy.intercept('PUT', '**/apps/tables/api/2/applications/4/menu/9/groups*', { ocs: { data: { ...item, groups: ['intake'] } } }).as('save')
		mountDialog()
		cy.get('[data-cy="menuItemGroupsSave"]').click()
		cy.wait('@save')
		cy.get('@saved').should('have.been.calledOnce')
		cy.get('@close').should('have.been.called')
	})

	it('stays open and emits nothing when the save is refused', () => {
		cy.intercept('PUT', '**/apps/tables/api/2/applications/4/menu/9/groups*', { statusCode: 400, body: { ocs: { meta: { message: 'Unknown group' }, data: { message: 'Unknown group' } } } }).as('save')
		mountDialog()
		cy.get('[data-cy="menuItemGroupsSave"]').click()
		cy.wait('@save')
		cy.get('[data-cy="menuItemGroups"]').should('be.visible')
		cy.get('[data-cy="menuItemGroupsSave"]').should('not.be.disabled')
		cy.get('@saved').should('not.have.been.called')
		cy.get('@close').should('not.have.been.called')
	})
})
