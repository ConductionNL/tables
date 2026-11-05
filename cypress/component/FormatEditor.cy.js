/**
 * SPDX-FileCopyrightText: 2026 Nextcloud GmbH and Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
import FormatEditor from '../../src/modules/settings/FormatEditor.vue'

const FORMATS_URL = '**/ocs/v2.php/apps/tables/api/2/formats'

const ocs = (data) => ({ ocs: { meta: { status: 'ok', statuscode: 200 }, data } })

const POSTCODE = {
	id: 7,
	technicalName: 'nl.postcode',
	label: 'Postal code (NL)',
	displayLabel: 'Postal code (NL)',
	example: '1234 AB',
	type: 'text',
	rule: { match: [{ var: 'value' }, '^[1-9][0-9]{3} ?[A-Z]{2}$'] },
	enabled: true,
	source: 'pack:nl',
	version: '1.0.0',
}

const saveButton = () => cy.get('[role="dialog"] button').contains(/^\s*Save/).parents('button').first()

/**
 * NcTextField and NcTextArea pass data-cy on to their input element.
 *
 * @param {string} name the data-cy of the field
 * @return {Cypress.Chainable}
 */
const field = (name) => cy.get(`input[data-cy="${name}"], textarea[data-cy="${name}"]`)

/**
 * @param {string} name the data-cy of the field
 * @param {string} text typed after clearing the field
 */
function fillIn(name, text) {
	field(name).clear().type(text, { parseSpecialCharSequences: false })
}

describe('Format editor', () => {
	describe('adding a format', () => {
		it('saves a regular expression as a match rule', () => {
			cy.intercept('POST', FORMATS_URL, (req) => {
				expect(req.body).to.deep.equal({
					technicalName: 'order.code',
					type: 'text',
					label: 'Order code',
					rule: { match: [{ var: 'value' }, '^ORD-[0-9]{4}$'] },
					example: 'ORD-0042',
					version: '1.0.0',
				})
				req.reply(ocs({ ...POSTCODE, id: 8 }))
			}).as('createFormat')
			const onSaved = cy.spy().as('saved')
			cy.mount(FormatEditor, { props: { format: null, onSaved } })

			fillIn('formatTechnicalName', 'order.code')
			fillIn('formatLabel', 'Order code')
			fillIn('formatPattern', '^ORD-[0-9]{4}$')
			fillIn('formatExample', 'ORD-0042')
			saveButton().should('not.be.disabled').click()

			cy.wait('@createFormat')
			cy.get('@saved').should('have.been.calledOnce')
		})

		it('refuses a regular expression the browser cannot compile', () => {
			cy.mount(FormatEditor, { props: { format: null } })

			fillIn('formatTechnicalName', 'broken')
			fillIn('formatLabel', 'Broken')
			fillIn('formatPattern', '^(unclosed')

			cy.get('[role="dialog"]').should('contain', 'Browsers cannot use this regular expression')
			saveButton().should('be.disabled')
		})

		it('refuses an example that does not satisfy the rule', () => {
			cy.mount(FormatEditor, { props: { format: null } })

			fillIn('formatTechnicalName', 'order.code')
			fillIn('formatLabel', 'Order code')
			fillIn('formatPattern', '^ORD-[0-9]{4}$')
			fillIn('formatExample', 'ORD-42')

			cy.get('[role="dialog"]').should('contain', 'The example does not satisfy the rule.')
			saveButton().should('be.disabled')
		})

		it('checks a number example as a number', () => {
			cy.mount(FormatEditor, { props: { format: null } })

			fillIn('formatTechnicalName', 'percentage')
			fillIn('formatLabel', 'Percentage')
			cy.get('[role="dialog"]').contains('Number').click()
			cy.get('[role="dialog"]').contains('JSON Logic').click()
			fillIn('formatLogic', '{"<=": [0, {"var": "value"}, 100]}')
			fillIn('formatExample', '42')

			cy.get('[role="dialog"]').should('not.contain', 'The example does not satisfy the rule.')
			saveButton().should('not.be.disabled')
		})

		it('refuses JSON Logic that is not valid JSON or not one operation', () => {
			cy.mount(FormatEditor, { props: { format: null } })

			cy.get('[role="dialog"]').contains('JSON Logic').click()
			fillIn('formatLogic', '{"match": ')
			cy.get('[role="dialog"]').should('contain', 'This is not valid JSON')

			fillIn('formatLogic', '[1, 2]')
			cy.get('[role="dialog"]').should('contain', 'A rule is a JSON object with one operation.')
			saveButton().should('be.disabled')
		})
	})

	describe('editing a format', () => {
		it('opens a pattern rule as a regular expression and a richer rule as JSON Logic', () => {
			cy.mount(FormatEditor, { props: { format: POSTCODE } })
			field('formatPattern').should('have.value', '^[1-9][0-9]{3} ?[A-Z]{2}$')
			field('formatTechnicalName').should('not.exist')
		})

		it('opens a rule that is not a single match as JSON Logic', () => {
			const rule = { and: [{ match: [{ var: 'value' }, '^[0-9]+$'] }, { '<=': [{ chars: [{ var: 'value' }] }, 6] }] }
			cy.mount(FormatEditor, { props: { format: { ...POSTCODE, rule, example: '123' } } })

			field('formatPattern').should('not.exist')
			field('formatLogic').invoke('val').then(value => {
				expect(JSON.parse(value)).to.deep.equal(rule)
			})
		})

		it('saves at once when no column uses the format', () => {
			cy.intercept('POST', FORMATS_URL + '/7/preview', ocs({ columnsCount: 0, failingValuesCount: 0 })).as('preview')
			cy.intercept('PUT', FORMATS_URL + '/7', (req) => {
				expect(req.body.label).to.equal('Postcode')
				req.reply(ocs({ ...POSTCODE, label: 'Postcode' }))
			}).as('updateFormat')
			const onSaved = cy.spy().as('saved')
			cy.mount(FormatEditor, { props: { format: POSTCODE, onSaved } })

			fillIn('formatLabel', 'Postcode')
			saveButton().click()

			cy.wait('@preview')
			cy.wait('@updateFormat')
			cy.get('@saved').should('have.been.calledOnce')
		})

		it('shows what a change does to the columns using the format before saving it', () => {
			let updates = 0
			cy.intercept('POST', FORMATS_URL + '/7/preview', ocs({ columnsCount: 3, failingValuesCount: 5 })).as('preview')
			cy.intercept('PUT', FORMATS_URL + '/7', (req) => {
				updates++
				req.reply(ocs(POSTCODE))
			}).as('updateFormat')
			const onSaved = cy.spy().as('saved')
			cy.mount(FormatEditor, { props: { format: POSTCODE, onSaved } })

			fillIn('formatPattern', '^[1-9][0-9]{3}[A-Z]{2}$')
			fillIn('formatExample', '1234AB')
			saveButton().click()

			cy.wait('@preview')
			cy.get('[data-cy="formatImpact"]').should('contain', '3 columns use this format.').and('contain', '5 stored values do not satisfy the changed rule')
			cy.get('[role="dialog"] button').should('contain', 'Save anyway')
			cy.wrap(null).then(() => expect(updates).to.equal(0))

			saveButton().click()
			cy.wait('@updateFormat')
			cy.get('@saved').should('have.been.calledOnce')
		})

		it('drops a shown impact when the definition changes again', () => {
			cy.intercept('POST', FORMATS_URL + '/7/preview', ocs({ columnsCount: 1, failingValuesCount: 0 })).as('preview')
			cy.mount(FormatEditor, { props: { format: POSTCODE } })

			fillIn('formatLabel', 'Postcode')
			saveButton().click()
			cy.wait('@preview')
			cy.get('[data-cy="formatImpact"]').should('exist')

			fillIn('formatLabel', 'Dutch postcode')
			cy.get('[data-cy="formatImpact"]').should('not.exist')
			cy.get('[role="dialog"] button').should('not.contain', 'Save anyway')
		})
	})
})
