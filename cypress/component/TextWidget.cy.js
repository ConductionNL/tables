/**
 * SPDX-FileCopyrightText: 2026 Nextcloud GmbH and Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
import TextWidget from '../../src/modules/grid/widgets/TextWidget.vue'

describe('TextWidget', () => {
	it('shows markup as text, so scripts, event handlers and javascript links never run', () => {
		const text = '<script>window.textWidgetRan = true</script>\n\n<img src="x" onerror="window.textWidgetRan = true">\n\n<a href="javascript:window.textWidgetRan = true">link</a>'
		cy.mount(TextWidget, { props: { settings: { text } } })

		cy.get('.text-widget script, .text-widget img, .text-widget a').should('not.exist')
		cy.get('.text-widget__paragraph').should('have.length', 3)
		cy.get('.text-widget__paragraph').first().should('have.text', '<script>window.textWidgetRan = true</script>')
		cy.window().should(win => expect(win.textWidgetRan).to.equal(undefined))
	})
})

describe('TextWidget in Markdown', () => {
	it('renders headings, emphasis and lists', () => {
		const text = '# Welcome\n\nRead **this** first.\n\n- one\n- two'
		cy.mount(TextWidget, { props: { settings: { text, format: 'markdown' } } })

		// the rich text component renders every heading level as h4
		cy.get('.text-widget h4').should('have.text', 'Welcome')
		cy.get('.text-widget strong').should('have.text', 'this')
		cy.get('.text-widget li').should('have.length', 2)
		cy.get('.text-widget__paragraph').should('not.exist')
	})

	it('never runs raw HTML, event handlers or javascript links from Markdown', () => {
		const text = '<script>window.markdownWidgetRan = true</script>\n\n<img src="x" onerror="window.markdownWidgetRan = true">\n\n[link](javascript:window.markdownWidgetRan=true)\n\n![image](javascript:window.markdownWidgetRan=true)'
		cy.mount(TextWidget, { props: { settings: { text, format: 'markdown' } } })

		cy.get('.text-widget script, .text-widget img, .text-widget [onerror]').should('not.exist')
		cy.get('.text-widget a[href*="javascript" i], .text-widget [src*="javascript" i]').should('not.exist')
		cy.get('.text-widget__markdown').should('contain.text', '<script>').and('contain.text', 'link')
		cy.window().should(win => expect(win.markdownWidgetRan).to.equal(undefined))
	})

	it('shows an image as a link, so the page loads nothing from the addresses in the text', () => {
		const text = '![logo](https://example.com/logo.png)'
		cy.mount(TextWidget, { props: { settings: { text, format: 'markdown' } } })

		cy.get('.text-widget img').should('not.exist')
		cy.get('.text-widget a').should('have.attr', 'href', 'https://example.com/logo.png').and('have.text', 'logo')
	})

	it('renders a small table', () => {
		const text = '| Day | Owner |\n| --- | --- |\n| Monday | Anna |\n| Friday | <img src=x onerror="window.markdownTableRan = true"> |'
		cy.mount(TextWidget, { props: { settings: { text, format: 'markdown' } } })

		cy.get('.text-widget table th').should('have.length', 2)
		cy.get('.text-widget table tbody tr').should('have.length', 2)
		cy.get('.text-widget table img').should('not.exist')
		cy.window().should(win => expect(win.markdownTableRan).to.equal(undefined))
	})

	it('keeps text stored without a format as plain paragraphs', () => {
		cy.mount(TextWidget, { props: { settings: { text: '# Not a heading' } } })

		cy.get('.text-widget h1, .text-widget h4').should('not.exist')
		cy.get('.text-widget__paragraph').should('have.text', '# Not a heading')
	})
})
