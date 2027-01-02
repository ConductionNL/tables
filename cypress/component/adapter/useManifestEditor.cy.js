/**
 * SPDX-FileCopyrightText: 2026 Nextcloud GmbH and Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
import { ManifestSaveError, useManifestEditor } from '../../../src/shared/adapter/useManifestEditor.js'

const application = () => ({ id: 1, name: 'Crm', description: '', pages: [{ id: 10, title: 'Home', widgets: [] }, { id: 11, title: 'Leads', widgets: [] }] })

describe('useManifestEditor', () => {
	it('returns to the snapshot on Cancel and reports no changes', () => {
		const editor = useManifestEditor(application())
		editor.begin()
		editor.draft.name = 'Sales'
		editor.draft.pages[0].title = 'Start'
		editor.cancel()
		expect(editor.draft).to.deep.equal(application())
		expect(editor.editing).to.equal(false)
		expect(editor.changes()).to.deep.equal({ application: {}, pagesAdded: [], pagesChanged: [], pagesRemoved: [] })
	})

	it('reports only what changed, grouped by the route that saves it', () => {
		const editor = useManifestEditor(application())
		editor.begin()
		editor.draft.name = 'Sales'
		editor.draft.pages[0].title = 'Start'
		editor.draft.pages.splice(1, 1)
		editor.draft.pages.push({ title: 'Reports', widgets: [] })
		const changes = editor.changes()
		expect(changes.application).to.deep.equal({ name: 'Sales' })
		expect(changes.pagesChanged.map(page => page.id)).to.deep.equal([10])
		expect(changes.pagesRemoved).to.deep.equal([11])
		expect(changes.pagesAdded.map(page => page.title)).to.deep.equal(['Reports'])
	})

	it('does not change the application it was given', () => {
		const loaded = application()
		const editor = useManifestEditor(loaded)
		editor.begin()
		editor.draft.pages[0].title = 'Start'
		expect(loaded.pages[0].title).to.equal('Home')
	})
})

// GET /api/2/applications/266 as Tables 3.0.0-dev.20 answered it on Nextcloud 35 (30 December 2026)
const recorded = () => ({
	id: 266,
	name: 'Crm',
	slug: 'application_266',
	iconName: 'apps',
	description: '',
	owner: 'admin',
	ownerType: 0,
	sharing: [],
	nodes: { 282: { id: 282, node_id: 378, node_type: 0, permissions: 1, slug: 'table_378' } },
	pages: {
		537: { content: { 229: { order: 10, node_rel_id: 282 } }, id: 537, page_type: 'startpage', slug: 'dashboard', title: null, icon: null, description: null, node_rel_id: null },
	},
})

const ocs = data => ({ body: { ocs: { meta: { status: 'ok', statuscode: 200 }, data } } })

describe('useManifestEditor on what api/2 returns', () => {
	it('reports the changed name of an application whose pages are keyed by id', () => {
		const editor = useManifestEditor(recorded())
		editor.begin()
		editor.draft.name = 'Sales'
		expect(editor.changes()).to.deep.equal({ application: { name: 'Sales' }, pagesAdded: [], pagesChanged: [], pagesRemoved: [] })
	})

	it('reports a changed and a removed page of pages keyed by id', () => {
		const application = recorded()
		application.pages[538] = { content: {}, id: 538, page_type: 'grid', slug: 'leads', title: 'Leads', icon: null, description: null, node_rel_id: null }
		const editor = useManifestEditor(application)
		editor.begin()
		editor.draft.pages[537].title = 'Home'
		delete editor.draft.pages[538]
		const changes = editor.changes()
		expect(changes.pagesChanged.map(page => page.id)).to.deep.equal([537])
		expect(changes.pagesRemoved).to.deep.equal([538])
	})

	it('saves a changed name in one request that sends only the name', () => {
		cy.intercept('PUT', '**/api/2/applications/266', req => req.reply(ocs({ ...recorded(), ...req.body }))).as('update')
		cy.intercept('PATCH', '**/api/2/applications/266/pages/*', cy.spy().as('page'))
		const editor = useManifestEditor(recorded())
		editor.begin()
		editor.draft.name = 'Sales'
		cy.then(() => editor.save()).then(result => {
			expect(result.application.name).to.equal('Sales')
			expect(editor.editing).to.equal(false)
			expect(editor.changes().application).to.deep.equal({})
		})
		cy.get('@update.all').should('have.length', 1)
		cy.get('@update').its('request.body').should('deep.equal', { name: 'Sales' })
		cy.get('@page').should('not.have.been.called')
	})

	it('sends nothing when nothing changed', () => {
		cy.intercept('PUT', '**/api/2/applications/**', cy.spy().as('put'))
		const editor = useManifestEditor(recorded())
		editor.begin()
		cy.then(() => editor.save()).then(result => expect(result.application).to.equal(null))
		cy.get('@put').should('not.have.been.called')
	})

	it('sends changed nodes in the shape the update route takes', () => {
		cy.intercept('PUT', '**/api/2/applications/266', req => req.reply(ocs(recorded()))).as('update')
		const editor = useManifestEditor(recorded())
		editor.begin()
		editor.draft.nodes[282].permissions = 3
		cy.then(() => editor.save())
		cy.get('@update').its('request.body').should('deep.equal', { nodes: [{ id: 378, type: 0, permissions: 3, slug: 'table_378' }] })
	})

	it('says which changes were saved when a page request fails, and keeps the draft', () => {
		cy.intercept('PUT', '**/api/2/applications/266', ocs(recorded())).as('update')
		cy.intercept('PATCH', '**/api/2/applications/266/pages/537', { statusCode: 500, body: {} }).as('page')
		const editor = useManifestEditor(recorded())
		editor.begin()
		editor.draft.name = 'Sales'
		editor.draft.pages[537].title = 'Home'
		cy.then(() => editor.save().then(() => null, e => e)).then(error => {
			expect(error).to.be.instanceOf(ManifestSaveError)
			expect(error.saved).to.deep.equal(['application'])
			expect(error.unsaved).to.deep.equal(['page:537'])
			expect(editor.editing).to.equal(true)
			expect(editor.draft.name).to.equal('Sales')
		})
		cy.get('@page').its('request.body').should('deep.equal', { title: 'Home' })
	})
})
