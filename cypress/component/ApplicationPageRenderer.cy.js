/**
 * SPDX-FileCopyrightText: 2026 Nextcloud GmbH and Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
import ApplicationPageRenderer from '../../src/modules/application/ApplicationPageRenderer.vue'

describe('ApplicationPageRenderer', () => {
	it('names a page type it cannot show instead of showing a blank page', () => {
		cy.mount(ApplicationPageRenderer, { props: { page: { id: 3, page_type: 'kanban' } } })
		cy.get('[data-cy="application-unknown-page-type"]')
			.should('contain.text', 'This page type cannot be shown')
			.and('contain.text', 'kanban')
	})
})
