/**
 * SPDX-FileCopyrightText: 2026 Nextcloud GmbH and Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
import { pagesOnServer } from '../../../src/shared/utils/rowsPaging.js'

describe('pagesOnServer', () => {
	it('pages a table with more rows than the threshold', () => {
		expect(pagesOnServer({ rowsCount: 2001 }, 2000)).to.equal(true)
	})

	it('loads every row at or below the threshold', () => {
		expect(pagesOnServer({ rowsCount: 2000 }, 2000)).to.equal(false)
		expect(pagesOnServer({ rowsCount: 3 }, 2000)).to.equal(false)
	})

	it('never pages when the threshold is 0', () => {
		expect(pagesOnServer({ rowsCount: 100000 }, 0)).to.equal(false)
	})

	it('loads every row of an element without a count, or without an element', () => {
		expect(pagesOnServer({}, 10)).to.equal(false)
		expect(pagesOnServer(null, 10)).to.equal(false)
	})
})
