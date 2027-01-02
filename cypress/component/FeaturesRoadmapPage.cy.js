/**
 * SPDX-FileCopyrightText: 2026 Nextcloud GmbH and Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
import FeaturesRoadmapPage from '../../src/modules/application/FeaturesRoadmapPage.vue'
import { groupByStatus, roadmapContent } from '../../src/modules/application/featuresRoadmap.js'

describe('featuresRoadmap logic', () => {
	it('drops entries without a title and falls back to planned', () => {
		const content = roadmapContent({
			settings: {
				features: [{ title: ' Export ' }, { title: '' }, null],
				roadmap: [{ title: 'Maps', status: 'bogus' }, { title: 'Reports', status: 'done' }],
			},
		})
		expect(content.features.map(f => f.title)).to.deep.equal(['Export'])
		expect(content.roadmap.map(r => r.status)).to.deep.equal(['planned', 'done'])
	})

	it('treats an empty settings array as no settings', () => {
		const content = roadmapContent({ settings: [] })
		expect(content.features).to.have.length(0)
		expect(content.roadmap).to.have.length(0)
	})

	it('groups by status in display order and skips empty groups', () => {
		const groups = groupByStatus([
			{ id: 1, title: 'a', status: 'done' },
			{ id: 2, title: 'b', status: 'inProgress' },
		])
		expect(groups.map(g => g.status)).to.deep.equal(['inProgress', 'done'])
	})
})

describe('FeaturesRoadmapPage', () => {
	const page = {
		id: 7,
		page_type: 'roadmap',
		settings: {
			features: [{ title: 'Export to CSV', description: 'Download rows.' }],
			roadmap: [
				{ title: 'Map page', status: 'planned', description: 'Rows on a map.' },
				{ title: 'Reports', status: 'inProgress' },
			],
		},
	}

	it('lists features and roadmap groups and opens an entry in the sidebar', () => {
		cy.mount(FeaturesRoadmapPage, { props: { page } })
		cy.get('[data-cy="features-list"]').should('contain.text', 'Export to CSV')
		cy.get('[data-cy="roadmap-inProgress"]').should('contain.text', 'Reports')
		cy.get('[data-cy="roadmap-planned"]').should('contain.text', 'Map page')
		cy.get('[data-cy="features-roadmap-sidebar"]').should('not.exist')
		cy.contains('button', 'Map page').click()
		cy.get('[data-cy="features-roadmap-sidebar"]').should('contain.text', 'Rows on a map.')
	})

	it('shows an empty state when the page has no entries', () => {
		cy.mount(FeaturesRoadmapPage, { props: { page: { id: 8, page_type: 'roadmap' } } })
		cy.get('[data-cy="features-roadmap-empty"]').should('exist')
	})

	it('gives a manager the page actions and keeps the props of other pages off the page', () => {
		const onEditDetails = cy.stub().as('editDetails')
		const onDelete = cy.stub().as('delete')
		cy.mount(FeaturesRoadmapPage, { props: { page, canEdit: true, context: { id: 4 }, detailRow: null, onEditDetails, onDelete } })
		cy.get('[data-cy="features-roadmap"]').should('not.have.attr', 'context')
		cy.get('[data-cy="roadmapPageActions"] button').first().click()
		cy.get('[data-cy="roadmapPageEditDetails"]').click()
		cy.get('@editDetails').should('have.been.calledOnceWith', page)
		cy.get('[data-cy="roadmapPageActions"] button').first().click()
		cy.get('[data-cy="roadmapPageDelete"]').click()
		cy.get('@delete').should('have.been.calledOnceWith', page)
	})

	it('gives a reader no page actions', () => {
		cy.mount(FeaturesRoadmapPage, { props: { page, canEdit: false } })
		cy.get('[data-cy="features-list"]').should('exist')
		cy.get('[data-cy="roadmapPageActions"]').should('not.exist')
	})
})

