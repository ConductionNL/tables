/**
 * SPDX-FileCopyrightText: 2026 Nextcloud GmbH and Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
import { countTarget, menuItemLocation, menuTree, missingApps, pageTypeOf, shellPhase } from '../../src/modules/application/applicationShell.js'

describe('shellPhase', () => {
	const application = { id: 4, name: 'Projects' }

	it('shows the loading phase before anything else', () => {
		expect(shellPhase({ loading: true, application: null })).to.equal('loading')
	})

	it('shows not found when the user cannot read the application', () => {
		expect(shellPhase({ loading: false, application: null })).to.equal('notFound')
	})

	it('shows the missing app phase when a required app is not enabled', () => {
		const needsDeck = { ...application, requiredApps: ['calendar', 'deck'] }
		expect(shellPhase({ loading: false, application: needsDeck, enabledApps: ['calendar'] })).to.equal('missingApps')
		expect(missingApps(needsDeck, ['calendar'])).to.deep.equal(['deck'])
	})

	it('shows setup only when steps are declared and not done', () => {
		const withSetup = { ...application, setupSteps: [{ id: 'import' }] }
		expect(shellPhase({ loading: false, application: withSetup })).to.equal('setup')
		expect(shellPhase({ loading: false, application: withSetup, setupDone: true })).to.equal('shell')
		expect(shellPhase({ loading: false, application })).to.equal('shell')
	})

	it('checks the apps before the setup', () => {
		const both = { ...application, requiredApps: ['deck'], setupSteps: [{ id: 'import' }] }
		expect(shellPhase({ loading: false, application: both, enabledApps: [] })).to.equal('missingApps')
	})
})

describe('menuTree', () => {
	const items = [
		{ id: 7, parentId: null, displayTitle: 'Clients', target: { pageId: 3 } },
		{ id: 2, parentId: null, displayTitle: 'Reports', target: null },
		{ id: 9, parentId: 2, displayTitle: 'Yearly', target: { pageId: 5 } },
		{ id: 4, parentId: 2, displayTitle: 'Monthly', target: { pageId: 6 } },
		{ id: 5, parentId: 99, displayTitle: 'Lost', target: { url: 'https://example.com' } },
	]

	it('keeps the listing order at both levels', () => {
		const tree = menuTree(items)
		expect(tree.map(item => item.id)).to.deep.equal([7, 2, 5])
		expect(tree[1].children.map(item => item.id)).to.deep.equal([9, 4])
		expect(tree[0].children).to.deep.equal([])
	})

	it('shows an item whose parent is missing at the top level', () => {
		expect(menuTree(items).find(item => item.id === 5).children).to.deep.equal([])
	})

	it('gives an empty menu for no items', () => {
		expect(menuTree([])).to.deep.equal([])
	})
})

describe('menuItemLocation', () => {
	it('opens a page through the router', () => {
		expect(menuItemLocation({ target: { pageId: 3 } }, 4)).to.deep.equal({ to: { name: 'contextPage', params: { contextId: '4', pageId: '3' } } })
	})

	it('opens a link as a link', () => {
		expect(menuItemLocation({ target: { url: 'https://example.com' } }, 4)).to.deep.equal({ href: 'https://example.com' })
	})

	it('gives a group no location', () => {
		expect(menuItemLocation({ target: null }, 4)).to.equal(null)
	})

	it('opens a table or view inside the application', () => {
		expect(menuItemLocation({ target: { nodeRelId: 7 } }, 4)).to.deep.equal({ to: { name: 'context', params: { contextId: '4' }, query: { node: '7' } } })
	})

	it('gives a stored address that is not a web address no location', () => {
		for (const url of ['javascript:alert(1)', 'data:text/html,x', 'not a url']) {
			expect(menuItemLocation({ target: { url } }, 4)).to.equal(null)
		}
	})
})

describe('pageTypeOf', () => {
	it('reads either spelling of the page type', () => {
		expect(pageTypeOf({ page_type: 'grid' })).to.equal('grid')
		expect(pageTypeOf({ pageType: 'startpage' })).to.equal('startpage')
		expect(pageTypeOf({})).to.equal('')
	})
})

describe('countTarget', () => {
	const nodes = {
		7: { id: 7, node_type: 0, node_id: 12 },
		8: { id: 8, node_type: 1, node_id: 30 },
	}

	it('counts the rows of the table a menu item leads to', () => {
		expect(countTarget({ target: { nodeRelId: 7 } }, nodes)).to.deep.equal({ collection: 'tables', id: 12 })
	})

	it('counts the rows of the view a menu item leads to', () => {
		expect(countTarget({ target: { nodeRelId: 8 } }, nodes)).to.deep.equal({ collection: 'views', id: 30 })
	})

	it('finds the node by its id when the nodes are not keyed by it', () => {
		expect(countTarget({ target: { nodeRelId: 8 } }, Object.values(nodes))).to.deep.equal({ collection: 'views', id: 30 })
	})

	it('counts nothing for a page, a link, a group or an unknown node', () => {
		expect(countTarget({ target: { pageId: 3 } }, nodes)).to.equal(null)
		expect(countTarget({ target: { url: 'https://example.org' } }, nodes)).to.equal(null)
		expect(countTarget({ target: null }, nodes)).to.equal(null)
		expect(countTarget({ target: { nodeRelId: 99 } }, nodes)).to.equal(null)
	})
})
