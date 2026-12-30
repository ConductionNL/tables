/**
 * SPDX-FileCopyrightText: 2026 Nextcloud GmbH and Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
import HeaderWidget from '../../src/modules/grid/widgets/HeaderWidget.vue'

describe('HeaderWidget', () => {
	it('shows no button when the call to action has no label or no address', () => {
		cy.mount(HeaderWidget, { props: { settings: { heading: 'Projects', linkLabel: 'Open', linkUrl: '' } } })
		cy.get('.header-widget__action').should('not.exist')
	})

	it('shows the call to action as a button to a web address', () => {
		cy.mount(HeaderWidget, { props: { settings: { heading: 'Projects', linkLabel: 'Read more', linkUrl: 'https://example.com/guide' } } })
		cy.get('.header-widget__action a').should('have.attr', 'href', 'https://example.com/guide').and('contain.text', 'Read more')
	})

	it('points a path at this Nextcloud', () => {
		cy.mount(HeaderWidget, { props: { settings: { heading: 'Projects', linkLabel: 'Open', linkUrl: '/apps/tables/#/application/3' } } })
		cy.get('.header-widget__action a').invoke('attr', 'href').should('match', /\/apps\/tables\/#\/application\/3$/)
	})

	it('never links to an address that would run script or leave through a bare host', () => {
		for (const linkUrl of ['javascript:alert(1)', '//evil.example', 'data:text/html,x']) {
			cy.mount(HeaderWidget, { props: { settings: { heading: 'Projects', linkLabel: 'Open', linkUrl } } })
			cy.get('.header-widget__action').should('not.exist')
		}
	})
})
