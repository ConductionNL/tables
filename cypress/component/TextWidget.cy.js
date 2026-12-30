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
