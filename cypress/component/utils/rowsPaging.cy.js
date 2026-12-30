/**
 * SPDX-FileCopyrightText: 2026 Nextcloud GmbH and Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
import { pagesOnServer, scrollToTop } from '../../../src/shared/utils/rowsPaging.js'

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

describe('scrollToTop', () => {
	it('puts every scrolled ancestor back at the top', () => {
		const outer = document.createElement('div')
		const inner = document.createElement('div')
		const child = document.createElement('div')
		outer.style.cssText = 'height:50px;overflow:auto'
		inner.style.cssText = 'height:100px;overflow:auto'
		child.style.height = '1000px'
		inner.appendChild(child)
		outer.appendChild(inner)
		document.body.appendChild(outer)
		outer.scrollTop = 40
		inner.scrollTop = 40
		scrollToTop(child)
		expect(outer.scrollTop).to.equal(0)
		expect(inner.scrollTop).to.equal(0)
		outer.remove()
	})

	it('does nothing without an element', () => {
		expect(() => scrollToTop(null)).not.to.throw()
	})
})
