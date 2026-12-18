/**
 * SPDX-FileCopyrightText: 2026 Nextcloud GmbH and Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
import FormatPackSettings from '../../src/modules/settings/FormatPackSettings.vue'

const PACKS_URL = '**/ocs/v2.php/apps/tables/api/2/formats/packs'

const ocs = (data) => ({ ocs: { meta: { status: 'ok', statuscode: 200 }, data } })

const PACKS = [
	{ name: 'de', label: 'Germany', version: '1.0.0', formatsCount: 12, installedCount: 0, updateAvailable: false },
	{ name: 'nl', label: 'Netherlands', version: '1.1.0', formatsCount: 8, installedCount: 8, updateAvailable: true },
]

const item = (overrides) => ({
	technicalName: 'de.postcode',
	label: 'Postal code (DE)',
	status: 'new',
	version: '1.0.0',
	installedVersion: null,
	installedSource: null,
	columnsCount: 0,
	failingValuesCount: 0,
	...overrides,
})

const IMPORT_RESULT = { created: ['de.postcode', 'de.phone'], replaced: [], kept: [], unchanged: [], skipped: [] }

describe('Format pack settings', () => {
	beforeEach(() => {
		cy.intercept('GET', PACKS_URL, ocs(PACKS)).as('fetchPacks')
	})

	it('lists the packs with what is installed and whether an update is available', () => {
		cy.mount(FormatPackSettings)
		cy.wait('@fetchPacks')

		cy.get('[data-cy="pack-de"]').should('contain', 'Germany').and('contain', '0 of 12 formats installed')
		cy.get('[data-cy="pack-de"] button').should('have.length', 1).and('contain', 'Import')
		cy.get('[data-cy="pack-de"] [data-cy="packUpdateAvailable"]').should('not.exist')

		cy.get('[data-cy="pack-nl"]').should('contain', '8 of 8 formats installed')
		cy.get('[data-cy="pack-nl"] [data-cy="packUpdateAvailable"]').should('exist')
		cy.get('[data-cy="pack-nl"] button').should('contain', 'Update').and('contain', 'Remove')
	})

	it('imports a pack without conflicts with one click', () => {
		cy.intercept('GET', PACKS_URL + '/de/preview', ocs([item({}), item({ technicalName: 'de.phone', label: 'Phone number (DE)' })])).as('preview')
		cy.intercept('POST', PACKS_URL + '/de/import*', (req) => {
			expect(req.url).to.not.contain('resolution')
			req.reply(ocs(IMPORT_RESULT))
		}).as('import')
		const onChanged = cy.spy().as('changed')
		cy.mount(FormatPackSettings, { props: { onChanged } })
		cy.wait('@fetchPacks')

		cy.get('[data-cy="pack-de"] button').contains('Import').click()
		cy.wait('@preview')
		cy.wait('@import')
		cy.get('[role="dialog"]').should('not.exist')
		cy.get('@changed').should('have.been.calledOnce')
	})

	it('asks per conflicting format whether to keep or replace it, replacing updates by default', () => {
		cy.intercept('GET', PACKS_URL + '/nl/preview', ocs([
			item({ technicalName: 'nl.postcode', label: 'Postal code (NL)', status: 'update', version: '1.1.0', installedVersion: '1.0.0', installedSource: 'pack:nl', columnsCount: 2, failingValuesCount: 4 }),
			item({ technicalName: 'nl.iban', label: 'IBAN (NL)', status: 'conflict', version: '1.0.0', installedVersion: '1.0.0', installedSource: 'custom' }),
			item({ technicalName: 'email', label: 'Email address', status: 'core' }),
			item({ technicalName: 'nl.phone', label: 'Phone number (NL)', status: 'unchanged' }),
		])).as('preview')
		cy.intercept('POST', PACKS_URL + '/nl/import*', (req) => {
			expect(req.query['resolution[nl.postcode]']).to.equal('replace')
			expect(req.query['resolution[nl.iban]']).to.equal('replace')
			req.reply(ocs({ ...IMPORT_RESULT, created: [], replaced: ['nl.postcode', 'nl.iban'] }))
		}).as('import')
		const onChanged = cy.spy().as('changed')
		cy.mount(FormatPackSettings, { props: { onChanged } })
		cy.wait('@fetchPacks')

		cy.get('[data-cy="pack-nl"] button').contains('Update').click()
		cy.wait('@preview')

		cy.get('[role="dialog"]').should('contain', 'Import Netherlands')
		cy.get('[data-cy="conflict-nl.phone"]').should('not.exist')
		cy.get('[data-cy="conflict-email"]').should('not.exist')
		cy.get('[role="dialog"]').should('contain', '1 format of the pack has the name of a format Tables ships')

		cy.get('[data-cy="conflict-nl.postcode"]').should('contain', 'Update from version 1.0.0 to 1.1.0')
			.and('contain', 'Replacing it affects 2 columns; 4 stored values would not satisfy the new rule.')
		cy.get('[data-cy="conflict-nl.postcode"] input[value="replace"]').should('be.checked')
		cy.get('[data-cy="conflict-nl.iban"]').should('contain', 'Installed version 1.0.0 differs from the pack version 1.0.0.')
		cy.get('[data-cy="conflict-nl.iban"] input[value="keep"]').should('be.checked')

		cy.get('[data-cy="conflict-nl.iban"]').contains('Replace it with the pack format').click()
		cy.get('[role="dialog"] button').contains('Import').click()
		cy.wait('@import')
		cy.get('[role="dialog"]').should('not.exist')
		cy.get('@changed').should('have.been.calledOnce')
	})

	it('imports nothing when the conflict dialog is cancelled', () => {
		cy.intercept('GET', PACKS_URL + '/nl/preview', ocs([item({ technicalName: 'nl.iban', status: 'conflict', installedVersion: '1.0.0' })])).as('preview')
		cy.intercept('POST', PACKS_URL + '/nl/import*', cy.spy().as('import'))
		cy.mount(FormatPackSettings)
		cy.wait('@fetchPacks')

		cy.get('[data-cy="pack-nl"] button').contains('Update').click()
		cy.wait('@preview')
		cy.get('[role="dialog"] button').contains('Cancel').click()
		cy.get('[role="dialog"]').should('not.exist')
		cy.get('@import').should('not.have.been.called')
	})

	it('asks again with the number of columns that break before removing a pack in use', () => {
		let attempts = 0
		cy.intercept('DELETE', PACKS_URL + '/nl*', (req) => {
			attempts++
			if (attempts === 1) {
				expect(req.query).to.not.have.property('confirmBrokenColumns')
				req.reply({ statusCode: 409, body: { ocs: { meta: { status: 'failure', statuscode: 409 }, data: { message: 'In use', brokenColumnsCount: 1 } } } })
				return
			}
			expect(req.query.confirmBrokenColumns).to.equal('1')
			req.reply(ocs({ removed: ['nl.postcode'] }))
		}).as('remove')
		const onChanged = cy.spy().as('changed')
		cy.mount(FormatPackSettings, { props: { onChanged } })
		cy.wait('@fetchPacks')

		cy.get('[data-cy="pack-nl"] button').contains('Remove').click()
		cy.get('[role="dialog"]').should('contain', 'Remove the formats of Netherlands?')
		cy.get('[role="dialog"] button').contains('Remove').click()
		cy.wait('@remove')
		cy.get('[role="dialog"]').should('contain', '1 column uses formats of this pack')
		cy.get('@changed').should('not.have.been.called')

		cy.get('[role="dialog"] button').contains('Remove').click()
		cy.wait('@remove')
		cy.get('[role="dialog"]').should('not.exist')
		cy.get('@changed').should('have.been.calledOnce')
	})
})
