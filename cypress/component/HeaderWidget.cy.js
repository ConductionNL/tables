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

	it('shows a background image from Files through its preview', () => {
		cy.intercept('GET', '**/core/preview.png*', { fixture: 'photo-test-1.jpeg' }).as('preview')
		cy.mount(HeaderWidget, { props: { settings: { heading: 'Projects', backgroundImage: '/Photos/Team day.jpg' } } })

		cy.wait('@preview').its('request.url').should('contain', 'file=%2FPhotos%2FTeam%20day.jpg')
		cy.get('.header-widget--image .header-widget__background').should('have.attr', 'alt', '')
		cy.get('.header-widget__title').should('have.text', 'Projects').and('be.visible')
	})

	it('shows the header without its image when the viewer cannot open the file', () => {
		cy.intercept('GET', '**/core/preview.png*', { statusCode: 404 }).as('preview')
		cy.mount(HeaderWidget, { props: { settings: { heading: 'Projects', backgroundImage: '/Photos/Private.jpg' } } })

		cy.wait('@preview')
		cy.get('.header-widget__background').should('not.exist')
		cy.get('.header-widget--image').should('not.exist')
	})

	it('asks no preview for a path that is not a path in Files', () => {
		for (const backgroundImage of ['https://evil.example/a.jpg', '/Photos/../../secret.jpg', 'Photos/a.jpg']) {
			cy.mount(HeaderWidget, { props: { settings: { heading: 'Projects', backgroundImage } } })
			cy.get('.header-widget__background').should('not.exist')
		}
	})
})
