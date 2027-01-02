/**
 * SPDX-FileCopyrightText: 2027 Nextcloud GmbH and Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
import { translate as t, translatePlural as n } from '@nextcloud/l10n'
import { createPinia, setActivePinia } from 'pinia'
import { createMemoryHistory, createRouter } from 'vue-router'
import MenuWidget from '../../src/modules/grid/widgets/MenuWidget.vue'
import { useTablesStore } from '../../src/store/store.js'

const menu = [
	{ id: 1, parentId: null, displayTitle: 'Overview', target: { pageId: 3 } },
	{ id: 2, parentId: null, displayTitle: 'Registers', target: null },
	{ id: 5, parentId: 2, displayTitle: 'Clients', target: { nodeRelId: 7 } },
	{ id: 6, parentId: 2, displayTitle: 'Handbook', target: { url: 'https://example.com/handbook' } },
	{ id: 8, parentId: null, displayTitle: 'Script', target: { url: 'javascript:alert(1)' } },
]

/**
 * Mounts the menu widget of application 4, whose menu listing answers the given items.
 *
 * @param {string} layout list or buttons
 */
function mountMenu(layout) {
	cy.intercept('GET', '**/apps/tables/api/2/applications/4/menu*', { ocs: { data: menu } }).as('menu')
	const empty = { render: () => null }
	const router = createRouter({
		history: createMemoryHistory(),
		routes: [
			{ path: '/application/:contextId', name: 'context', component: empty },
			{ path: '/application/:contextId/page/:pageId', name: 'contextPage', component: empty },
		],
	})
	const pinia = createPinia()
	setActivePinia(pinia)
	useTablesStore().activeContextId = 4
	cy.mount(MenuWidget, {
		props: { settings: { layout } },
		global: { plugins: [router, pinia], mixins: [{ methods: { t, n } }] },
	})
	cy.wait('@menu')
}

describe('MenuWidget', () => {
	it('shows a group under its title with the items of the group', () => {
		mountMenu('list')
		cy.get('[data-cy="menuWidgetGroup"]').should('contain.text', 'Registers')
		cy.get('.menu-widget').should('contain.text', 'Clients').and('contain.text', 'Handbook')
	})

	it('opens a table or view inside the application, as the application menu does', () => {
		mountMenu('list')
		cy.contains('.menu-widget a', 'Clients').should('have.attr', 'href', '/application/4?node=7')
		cy.contains('.menu-widget a', 'Overview').should('have.attr', 'href', '/application/4/page/3')
	})

	it('leaves out an item whose stored address is not a web address', () => {
		mountMenu('list')
		cy.get('.menu-widget').should('contain.text', 'Overview').and('not.contain.text', 'Script')
	})

	it('shows a group as a menu of its items in the button layout', () => {
		mountMenu('buttons')
		cy.get('[data-cy="menuWidgetGroup"]').should('exist')
		cy.contains('.menu-widget a, .menu-widget button', 'Overview').should('exist')
	})
})
