/**
 * SPDX-FileCopyrightText: 2026 Nextcloud GmbH and Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
import { translate } from '@nextcloud/l10n'
import GridPage from '../../src/modules/grid/GridPage.vue'

// GridPage calls the global t() that the app sets up in its entry point
window.t = translate

const context = { id: 1, name: 'Team board', nodes: {}, pages: {} }

/**
 * @param {object} page the page to show
 */
function mountPage(page) {
	cy.mount(GridPage, { props: { context, page, canEdit: true } }).then(({ wrapper }) => cy.wrap(wrapper).as('wrapper'))
}

describe('GridPage', () => {
	it('gives the focus back to the page actions once the page details close', () => {
		mountPage({ id: 5, page_type: 'grid', title: 'Board', slug: 'board', widgets: [] })

		cy.get('[data-cy="gridPageActions"] button[aria-label="Page actions"]').click()
		cy.get('[data-cy="gridPageEditDetails"]').click()
		cy.get('@wrapper').should(wrapper => expect(wrapper.emitted('edit-details')).to.have.length(1))
		cy.get('@wrapper').then(wrapper => wrapper.vm.focusPageActions())
		cy.focused().should('have.attr', 'aria-label', 'Page actions')
	})

	it('shows the own layout of a user and resets it to the layout of the builder', () => {
		const widget = (id, gridY) => ({ id, type: 'header', title: 'Header ' + id, settings: {}, gridX: 0, gridY, gridWidth: 12, gridHeight: 1 })
		cy.intercept('GET', '**/api/2/contexts/1/preferences*', { ocs: { meta: {}, data: { pageLayouts: { 5: { positions: {}, hidden: ['w2'] } } } } }).as('preferences')
		cy.intercept('PUT', '**/api/2/contexts/1/preferences*', req => req.reply({ ocs: { meta: {}, data: req.body.preferences } })).as('save')
		mountPage({ id: 5, page_type: 'grid', title: 'Board', slug: 'board', widgets: [widget(1, 0), widget(2, 1)] })

		cy.wait('@preferences')
		cy.get('@wrapper').should(wrapper => expect(wrapper.vm.shownLayout().map(item => item.widgetId)).to.deep.equal(['w1']))
		cy.get('[data-cy="gridPageResetLayout"]').click()
		cy.wait('@save').its('request.body.preferences').should('deep.equal', {})
		cy.get('[data-cy="gridPageResetLayout"]').should('not.exist')
		cy.get('@wrapper').should(wrapper => expect(wrapper.vm.shownLayout().map(item => item.widgetId)).to.deep.equal(['w1', 'w2']))
	})
	it('hides a widget for the user only and keeps their other changes', () => {
		const widget = (id, gridY) => ({ id, type: 'header', title: 'Header ' + id, settings: {}, gridX: 0, gridY, gridWidth: 12, gridHeight: 1 })
		const moved = { gridX: 0, gridY: 5, gridWidth: 6, gridHeight: 1 }
		cy.intercept('GET', '**/api/2/contexts/1/preferences*', { ocs: { meta: {}, data: { theme: 'dark', pageLayouts: { 5: { positions: { w2: moved }, hidden: [] } } } } }).as('preferences')
		cy.intercept('PUT', '**/api/2/contexts/1/preferences*', req => req.reply({ ocs: { meta: {}, data: req.body.preferences } })).as('save')
		mountPage({ id: 5, page_type: 'grid', title: 'Board', slug: 'board', widgets: [widget(1, 0), widget(2, 1)] })

		cy.wait('@preferences')
		cy.get('@wrapper').then(wrapper => wrapper.vm.hideForUser({ key: 'w1' }))
		cy.wait('@save').its('request.body.preferences').should('deep.equal', { theme: 'dark', pageLayouts: { 5: { positions: { w2: moved }, hidden: ['w1'] } } })
		cy.get('@wrapper').should(wrapper => expect(wrapper.vm.shownLayout().map(item => item.widgetId)).to.deep.equal(['w2']))
		cy.get('@wrapper').should(wrapper => expect(wrapper.vm.storedGrid.layout.map(item => item.widgetId)).to.deep.equal(['w1', 'w2']))
	})
	it('moves a widget in the view of the user only', () => {
		const widget = (id, gridY) => ({ id, type: 'header', title: 'Header ' + id, settings: {}, gridX: 0, gridY, gridWidth: 6, gridHeight: 1 })
		cy.intercept('GET', '**/api/2/contexts/1/preferences*', { ocs: { meta: {}, data: {} } }).as('preferences')
		cy.intercept('PUT', '**/api/2/contexts/1/preferences*', req => req.reply({ ocs: { meta: {}, data: req.body.preferences } })).as('save')
		mountPage({ id: 5, page_type: 'grid', title: 'Board', slug: 'board', widgets: [widget(1, 0), widget(2, 1)] })

		cy.wait('@preferences')
		cy.get('@wrapper').then(wrapper => wrapper.vm.moveForUser({ key: 'w2' }, { gridX: 1 }))
		cy.wait('@save').its('request.body.preferences').should('deep.equal', { pageLayouts: { 5: { positions: { w2: { gridX: 1, gridY: 1, gridWidth: 6, gridHeight: 1 } }, hidden: [] } } })
		cy.get('@wrapper').should(wrapper => expect(wrapper.vm.shownLayout()[1].gridX).to.equal(1))
		cy.get('@wrapper').should(wrapper => expect(wrapper.vm.storedGrid.layout[1].gridX).to.equal(0))
	})
})
