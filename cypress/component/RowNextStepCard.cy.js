/**
 * SPDX-FileCopyrightText: 2026 Nextcloud GmbH and Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
import RowNextStepCard from '../../src/modules/grid/widgets/RowNextStepCard.vue'

describe('RowNextStepCard', () => {
	it('lists one step per line and shows the button', () => {
		cy.mount(RowNextStepCard, {
			props: {
				checklist: 'Call the applicant\n\n  Send the letter  \n',
				actionLabel: 'Open the letter',
				actionUrl: '/apps/files/',
			},
		})

		cy.get('[data-cy="rowNextStepCardStep"]').should('have.length', 2)
		cy.get('[data-cy="rowNextStepCardStep"]').first().should('contain.text', 'Call the applicant')
		cy.get('[data-cy="rowNextStepCardStep"]').last().should('have.text', 'Send the letter')
		cy.get('[data-cy="rowNextStepCardAction"]')
			.should('contain.text', 'Open the letter')
			.and('have.attr', 'href', '/apps/files/')
	})

	it('shows no button without a label or a link', () => {
		cy.mount(RowNextStepCard, { props: { checklist: 'Call the applicant', actionLabel: 'Open', actionUrl: '' } })
		cy.get('[data-cy="rowNextStepCardStep"]').should('have.length', 1)
		cy.get('[data-cy="rowNextStepCardAction"]').should('not.exist')
	})

	it('renders nothing when the checklist is empty', () => {
		cy.mount(RowNextStepCard, { props: { checklist: ' \n ', actionLabel: 'Open', actionUrl: '/apps/files/' } })
		cy.get('[data-cy="rowNextStepCard"]').should('not.exist')
		cy.get('[data-cy="rowNextStepCardAction"]').should('not.exist')
	})
})
