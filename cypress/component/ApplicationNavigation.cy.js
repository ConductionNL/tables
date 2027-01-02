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
	}).then(({ wrapper }) => cy.wrap(wrapper).as('wrapper'))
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

	it('shows the row count of a table or view the user may read', () => {
		cy.intercept('GET', '**/api/2/tables/12/rows*', { ocs: { data: { results: [], total: 42, limit: 1, page: 1, pages: 42 } } }).as('tableRows')
		cy.intercept('GET', '**/api/2/views/30/rows*', { statusCode: 403, body: { ocs: { data: { message: 'No permissions' } } } }).as('viewRows')
		const withNodes = [
			...items,
			{ id: 11, parentId: null, displayTitle: 'Clients table', target: { nodeRelId: 7 } },
			{ id: 12, parentId: 2, displayTitle: 'Archive', target: { nodeRelId: 8 } },
		]
		mountNavigation({
			items: withNodes,
			nodes: { 7: { id: 7, node_type: 0, node_id: 12 }, 8: { id: 8, node_type: 1, node_id: 30 } },
		})
		cy.wait('@tableRows').its('request.url').should('contain', 'limit=1')
		cy.wait('@viewRows')
		cy.get('[data-cy="application-menu-count-11"]').should('contain.text', '42')
		cy.get('[data-cy="application-menu-count-12"]').should('not.exist')
		cy.get('[data-cy="application-menu-count-7"]').should('not.exist')
	})

	it('keeps the count of the latest nodes when an older count answers last, and counts again only when the nodes change', () => {
		cy.intercept('GET', '**/api/2/tables/12/rows*', { delay: 1500, body: { ocs: { data: { results: [], total: 1, limit: 1, page: 1, pages: 1 } } } }).as('oldRows')
		cy.intercept('GET', '**/api/2/tables/13/rows*', { ocs: { data: { results: [], total: 2, limit: 1, page: 1, pages: 2 } } }).as('newRows')
		const withNode = [...items, { id: 11, parentId: null, displayTitle: 'Clients table', target: { nodeRelId: 7 } }]
		mountNavigation({ items: withNode, nodes: { 7: { id: 7, node_type: 0, node_id: 12 } } })
		cy.get('@wrapper').then(wrapper => wrapper.setProps({ nodes: { 7: { id: 7, node_type: 0, node_id: 13 } } }))
		cy.wait('@newRows')
		cy.wait('@oldRows')
		cy.get('[data-cy="application-menu-count-11"]').should('contain.text', '2')
		cy.wait(300)
		cy.get('[data-cy="application-menu-count-11"]').should('contain.text', '2')

		cy.get('@wrapper').then(wrapper => wrapper.setProps({ nodes: { 7: { id: 7, node_type: 0, node_id: 13 } } }))
		cy.wait(300)
		cy.get('@newRows.all').should('have.length', 1)
	})

	it('counts again after a count that failed, but not after one the user may not read', () => {
		let answers = 0
		cy.intercept('GET', '**/api/2/tables/12/rows*', req => {
			answers += 1
			req.reply(answers === 1
				? { statusCode: 500, body: { ocs: { data: { message: 'Internal error' } } } }
				: { body: { ocs: { data: { results: [], total: 5, limit: 1, page: 1, pages: 5 } } } })
		}).as('tableRows')
		cy.intercept('GET', '**/api/2/views/30/rows*', { statusCode: 403, body: { ocs: { data: { message: 'No permissions' } } } }).as('viewRows')
		const withNodes = [
			...items,
			{ id: 11, parentId: null, displayTitle: 'Clients table', target: { nodeRelId: 7 } },
			{ id: 12, parentId: 2, displayTitle: 'Archive', target: { nodeRelId: 8 } },
		]
		const nodes = () => ({ 7: { id: 7, node_type: 0, node_id: 12 }, 8: { id: 8, node_type: 1, node_id: 30 } })
		mountNavigation({ items: withNodes, nodes: nodes() })
		cy.wait('@tableRows')
		cy.wait('@viewRows')
		cy.get('[data-cy="application-menu-count-11"]').should('not.exist')

		cy.get('@wrapper').then(wrapper => wrapper.setProps({ nodes: nodes() }))
		cy.wait('@tableRows')
		cy.get('[data-cy="application-menu-count-11"]').should('contain.text', '5')

		cy.get('@wrapper').then(wrapper => wrapper.setProps({ nodes: nodes() }))
		cy.wait(300)
		cy.get('@tableRows.all').should('have.length', 2)
		cy.get('@viewRows.all').should('have.length', 2)
	})
})
