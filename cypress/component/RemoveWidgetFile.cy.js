/**
 * SPDX-FileCopyrightText: 2026 Nextcloud GmbH and Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
import RemoveWidgetFile from '../../src/modules/modals/RemoveWidgetFile.vue'

/**
 * @param {string} fileName the file the dialog asks about
 */
function mountDialog(fileName) {
	cy.mount(RemoveWidgetFile, { props: { fileName } }).then(({ wrapper }) => cy.wrap(wrapper).as('wrapper'))
}

describe('RemoveWidgetFile', () => {
	it('names the file as it is written and says the file stays in Files', () => {
		mountDialog('Notes <draft> & plans.md')

		cy.get('[role="dialog"]').should('contain.text', 'Remove file')
		cy.get('[role="dialog"]').should('contain.text', 'Remove Notes <draft> & plans.md from this widget? The file itself stays in Files.')
	})

	it('confirms only from the remove button', () => {
		mountDialog('plan.md')

		cy.get('[data-cy="removeWidgetFileConfirm"]').click()
		cy.get('@wrapper').then(wrapper => {
			expect(wrapper.emitted('confirm')).to.have.length(1)
			expect(wrapper.emitted('close')).to.equal(undefined)
		})
	})

	it('cancels with the cancel button and with Escape, without confirming', () => {
		mountDialog('plan.md')

		cy.get('[data-cy="removeWidgetFileCancel"]').click()
		cy.get('@wrapper').then(wrapper => {
			expect(wrapper.emitted('close')).to.have.length(1)
		})
		mountDialog('plan.md')
		cy.get('[data-cy="removeWidgetFileCancel"]').should('be.visible')
		cy.get('body').type('{esc}')
		cy.get('@wrapper').then(wrapper => {
			expect(wrapper.emitted('close')).to.have.length(1)
			expect(wrapper.emitted('confirm')).to.equal(undefined)
		})
	})
})
