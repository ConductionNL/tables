/**
 * SPDX-FileCopyrightText: 2026 Nextcloud GmbH and Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
import PaginationBlock from '../../src/shared/components/ncTable/sections/PaginationBlock.vue'

const PAGE_INPUT = 'input[type="number"]'

describe('Server paging', () => {
	it('counts the pages from the server total and shows no size picker', () => {
		cy.mount(PaginationBlock, { props: { rows: [], serverTotal: 21, serverPage: 1, serverPageSize: 10 } })

		cy.get('.page-of').should('contain.text', '/ 3')
		cy.get(PAGE_INPUT).should('have.value', '1')
		cy.get('.v-select').should('not.exist')
		cy.get('[aria-label="Go to previous page"]').should('be.disabled')
	})

	it('asks its owner for the next page instead of turning it itself', () => {
		const onPage = cy.spy().as('page')
		cy.mount(PaginationBlock, { props: { rows: [], serverTotal: 21, serverPage: 1, serverPageSize: 10, 'onUpdate:page': onPage } })

		cy.get('[aria-label="Go to next page"]').click()
		cy.get('@page').should('have.been.calledOnceWith', 2)
	})

	it('follows the page the server returned', () => {
		cy.mount(PaginationBlock, { props: { rows: [], serverTotal: 21, serverPage: 3, serverPageSize: 10 } })

		cy.get(PAGE_INPUT).should('have.value', '3')
		cy.get('[aria-label="Go to next page"]').should('be.disabled')
	})
})
