/**
 * SPDX-FileCopyrightText: 2027 Nextcloud GmbH and Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
import { activityValueText } from '../../../src/modules/detail/rowValues.js'

const column = { id: 4, type: 'file' }
const rowWith = value => ({ data: [{ columnId: 4, value }] })

describe('activityValueText of a file', () => {
	it('names a file by the name the entry or the row knows', () => {
		expect(activityValueText({ id: 717, name: 'permit.pdf' }, column)).to.equal('permit.pdf')
		expect(activityValueText(717, column, rowWith({ id: 717, name: 'permit.pdf' }))).to.equal('permit.pdf')
	})

	it('says No access for a file the reader cannot open, and never shows its id', () => {
		expect(activityValueText({ accessible: false }, column, rowWith({ accessible: false }))).to.equal('No access')
		expect(activityValueText(717, column, rowWith({ accessible: false }))).to.equal('No access')
	})

	it('names a file it knows no name of without its id', () => {
		const text = activityValueText(717, column, rowWith({ id: 802, name: 'other.pdf' }))
		expect(text).to.equal('File')
		expect(text).not.to.contain('717')
	})
})
