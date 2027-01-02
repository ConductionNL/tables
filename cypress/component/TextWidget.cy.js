/*!
 * SPDX-FileCopyrightText: 2026 Nextcloud GmbH and Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

import TextWidget from '../../src/modules/grid/widgets/TextWidget.vue'

describe('TextWidget', () => {
	it('renders headings, emphasis and lists', () => {
		const text = '# Welcome\n\nRead **this** first.\n\n- one\n- two'
		cy.mount(TextWidget, { props: { settings: { text } } })

		// the rich text component renders every heading level as h4
		cy.get('.text-widget h4').should('have.text', 'Welcome')
		cy.get('.text-widget strong').should('have.text', 'this')
		cy.get('.text-widget li').should('have.length', 2)
	})

	it('never runs raw HTML, event handlers or javascript links from Markdown', () => {
		const text = '<script>window.markdownWidgetRan = true</script>\n\n<img src="x" onerror="window.markdownWidgetRan = true">\n\n[link](javascript:window.markdownWidgetRan=true)\n\n![image](javascript:window.markdownWidgetRan=true)'
		cy.mount(TextWidget, { props: { settings: { text } } })

		cy.get('.text-widget script, .text-widget img, .text-widget [onerror]').should('not.exist')
		cy.get('.text-widget a[href*="javascript" i], .text-widget [src*="javascript" i]').should('not.exist')
		cy.get('.text-widget__text').should('contain.text', '<script>').and('contain.text', 'link')
		cy.window().should(win => expect(win.markdownWidgetRan).to.equal(undefined))
	})

	it('shows an image as a link, so the page loads nothing from the addresses in the text', () => {
		const text = '![logo](https://example.com/logo.png)'
		cy.mount(TextWidget, { props: { settings: { text } } })

		cy.get('.text-widget img').should('not.exist')
		cy.get('.text-widget a').should('have.attr', 'href', 'https://example.com/logo.png').and('have.text', 'logo')
	})

	it('renders a small table', () => {
		const text = '| Day | Owner |\n| --- | --- |\n| Monday | Anna |\n| Friday | <img src=x onerror="window.markdownTableRan = true"> |'
		cy.mount(TextWidget, { props: { settings: { text } } })

		cy.get('.text-widget table th').should('have.length', 2)
		cy.get('.text-widget table tbody tr').should('have.length', 2)
		cy.get('.text-widget table img').should('not.exist')
		cy.window().should(win => expect(win.markdownTableRan).to.equal(undefined))
	})
})
