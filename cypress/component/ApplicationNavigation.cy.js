/**
 * SPDX-FileCopyrightText: 2026 Nextcloud GmbH and Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
import { subscribe, unsubscribe } from '@nextcloud/event-bus'
import { translate as t, translatePlural as n } from '@nextcloud/l10n'
import { createMemoryHistory, createRouter } from 'vue-router'
import ApplicationNavigation from '../../src/modules/application/ApplicationNavigation.vue'

const items = [
	{ id: 1, parentId: null, displayTitle: 'Projects CRM', target: { pageId: 1 } },
	{ id: 7, parentId: null, displayTitle: 'Clients', target: { pageId: 3 } },
	{ id: 2, parentId: null, displayTitle: 'Reports', target: null },
	{ id: 9, parentId: 2, displayTitle: 'Yearly', target: { pageId: 5 } },
	{ id: 4, parentId: 2, displayTitle: 'Monthly', target: { pageId: 6 } },
]

/**
 * Mounts the application menu inside a router with the application routes.
 *
 * @param {object} props props besides the application id and its items
 */
function mountNavigation(props = {}) {
	const empty = { render: () => null }
	const router = createRouter({
		history: createMemoryHistory(),
		routes: [
			{ path: '/application/:contextId', name: 'context', component: empty },
			{ path: '/application/:contextId/page/:pageId', name: 'contextPage', component: empty },
		],
	})
	cy.mount(ApplicationNavigation, {
		props: { contextId: 4, items, startPageId: 1, ...props },
		global: { plugins: [router], mixins: [{ methods: { t, n } }] },
	})
}

describe('ApplicationNavigation', () => {
	it('names the start page Home and shows the menu in its order', () => {
		mountNavigation()
		cy.get('[data-cy="application-menu-item-1"]').should('contain.text', 'Home').and('not.contain.text', 'Projects CRM')
		cy.get('[data-cy^="application-menu-item-"]').then(entries => {
			const ids = [...entries].map(entry => entry.getAttribute('data-cy').replace('application-menu-item-', ''))
			expect(ids).to.deep.equal(['1', '7', '2', '9', '4'])
		})
	})

	it('links a page item to its page', () => {
		mountNavigation()
		cy.get('[data-cy="application-menu-item-7"] a').should('have.attr', 'href', '/application/4/page/3')
	})

	it('shows the edit entry to managers only', () => {
		mountNavigation()
		cy.get('[data-cy="application-edit"]').should('not.exist')
		mountNavigation({ canManage: true })
		cy.get('[data-cy="application-edit"]').should('contain.text', 'Edit application')
	})
	it('opens the application editor from the edit entry and stays on the page', () => {
		const opened = []
		const onEdit = contextId => opened.push(contextId)
		subscribe('tables:context:edit', onEdit)
		mountNavigation({ canManage: true })
		cy.get('[data-cy="application-edit"] a').click({ force: true })
		cy.wrap(opened).should('deep.equal', [4])
		cy.location('hash').should('equal', '')
		cy.then(() => unsubscribe('tables:context:edit', onEdit))
	})
})
