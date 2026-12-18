/**
 * SPDX-FileCopyrightText: 2026 Nextcloud GmbH and Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
import FormatSettings from '../../src/modules/settings/FormatSettings.vue'

const FORMATS_URL = '**/ocs/v2.php/apps/tables/api/2/formats'

const ocs = (data) => ({ ocs: { meta: { status: 'ok', statuscode: 200 }, data } })

const format = (overrides) => ({
	id: 1,
	technicalName: 'email',
	label: 'Email address',
	displayLabel: 'Email address',
	example: 'mail@example.com',
	type: 'text',
	rule: { match: [{ var: 'value' }, '^[^@]+@[^@]+$'] },
	enabled: true,
	source: 'core',
	version: '1.0.0',
	createdAt: '2026-10-20T00:00:00+00:00',
	createdBy: null,
	updatedAt: '2026-10-20T00:00:00+00:00',
	updatedBy: null,
	...overrides,
})

const FORMATS = [
	format({}),
	format({ id: 2, technicalName: 'nl.postcode', label: 'Postal code (NL)', displayLabel: 'Postal code (NL)', source: 'pack:nl' }),
	format({ id: 3, technicalName: 'order.number', label: 'Order number', displayLabel: 'Order number', type: 'number', source: 'custom', version: '2.1.0' }),
]

describe('Format settings', () => {
	beforeEach(() => {
		cy.intercept('GET', FORMATS_URL, ocs(FORMATS)).as('fetchFormats')
	})

	it('lists every format with its source, type and version', () => {
		cy.mount(FormatSettings)
		cy.wait('@fetchFormats')

		cy.get('[data-cy="format-email"]').should('contain', 'Email address').and('contain', 'Tables').and('contain', 'Text')
		cy.get('[data-cy="format-nl.postcode"]').should('contain', 'Pack nl')
		cy.get('[data-cy="format-order.number"]').should('contain', 'Custom').and('contain', 'Number').and('contain', '2.1.0')
	})

	it('offers editing and deleting only for formats Tables does not ship', () => {
		cy.mount(FormatSettings)
		cy.wait('@fetchFormats')

		cy.get('[data-cy="format-email"] [aria-label="Edit Email address"]').should('not.exist')
		cy.get('[data-cy="format-email"] [aria-label="Delete Email address"]').should('not.exist')
		cy.get('[data-cy="format-nl.postcode"] [aria-label="Edit Postal code (NL)"]').should('exist')
		cy.get('[data-cy="format-order.number"] [aria-label="Delete Order number"]').should('exist')
	})

	it('disables a format through the switch', () => {
		cy.intercept('PUT', FORMATS_URL + '/2', (req) => {
			expect(req.body).to.deep.equal({ enabled: false })
			req.reply(ocs({ ...FORMATS[1], enabled: false }))
		}).as('updateFormat')
		cy.mount(FormatSettings)
		cy.wait('@fetchFormats')

		cy.get('[data-cy="format-nl.postcode"] input[type="checkbox"]').should('be.checked')
		cy.get('[data-cy="format-nl.postcode"] [aria-label="Enable Postal code (NL)"]').click({ force: true })
		cy.wait('@updateFormat')
		cy.get('[data-cy="format-nl.postcode"] input[type="checkbox"]').should('not.be.checked')
	})

	it('deletes a format that no column uses after one confirmation', () => {
		cy.intercept('DELETE', FORMATS_URL + '/3*', (req) => {
			expect(req.query).to.not.have.property('confirmBrokenColumns')
			req.reply(ocs(FORMATS[2]))
		}).as('deleteFormat')
		cy.mount(FormatSettings)
		cy.wait('@fetchFormats')

		cy.get('[aria-label="Delete Order number"]').click()
		cy.get('[role="dialog"]').should('contain', 'Delete the format Order number?')
		cy.intercept('GET', FORMATS_URL, ocs(FORMATS.slice(0, 2))).as('reloadFormats')
		cy.get('[role="dialog"] button').contains('Delete').click()
		cy.wait('@deleteFormat')
		cy.wait('@reloadFormats')
		cy.get('[role="dialog"]').should('not.exist')
		cy.get('[data-cy="format-order.number"]').should('not.exist')
	})

	it('asks again with the number of columns that break before deleting a format in use', () => {
		let attempts = 0
		cy.intercept('DELETE', FORMATS_URL + '/3*', (req) => {
			attempts++
			if (attempts === 1) {
				expect(req.query).to.not.have.property('confirmBrokenColumns')
				req.reply({ statusCode: 409, body: { ocs: { meta: { status: 'failure', statuscode: 409 }, data: { message: 'In use', brokenColumnsCount: 2 } } } })
				return
			}
			expect(req.query.confirmBrokenColumns).to.equal('2')
			req.reply(ocs(FORMATS[2]))
		}).as('deleteFormat')
		cy.mount(FormatSettings)
		cy.wait('@fetchFormats')

		cy.get('[aria-label="Delete Order number"]').click()
		cy.get('[role="dialog"] button').contains('Delete').click()
		cy.wait('@deleteFormat')
		cy.get('[role="dialog"]').should('contain', '2 columns use this format')

		cy.get('[role="dialog"] button').contains('Delete').click()
		cy.wait('@deleteFormat')
		cy.get('[role="dialog"]').should('not.exist')
		cy.wrap(null).then(() => expect(attempts).to.equal(2))
	})

	it('opens the editor empty to add a format and for the format to edit', () => {
		cy.mount(FormatSettings)
		cy.wait('@fetchFormats')

		cy.get('[data-cy="addFormat"]').click()
		cy.get('[role="dialog"]').should('contain', 'Add format')
		cy.get('input[data-cy="formatTechnicalName"]').should('exist')
		cy.get('[role="dialog"] button').contains('Cancel').click()
		cy.get('[role="dialog"]').should('not.exist')

		cy.get('[aria-label="Edit Postal code (NL)"]').click()
		cy.get('[role="dialog"]').should('contain', 'Edit format')
		cy.get('input[data-cy="formatTechnicalName"]').should('not.exist')
		cy.get('input[data-cy="formatLabel"]').should('have.value', 'Postal code (NL)')
	})
})
