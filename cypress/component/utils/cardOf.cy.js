/*!
 * SPDX-FileCopyrightText: 2026 Nextcloud GmbH and Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

import { cardOf } from '../../../src/modules/grid/widgets/listWidget.js'

const columns = [
	{ id: 1, type: 'text', subtype: 'line', title: 'Name', technicalName: 'name' },
	{ id: 2, type: 'file', title: 'Photo', technicalName: 'photo' },
	{ id: 3, type: 'text', subtype: 'link', title: 'Link', technicalName: 'link' },
]
const settings = { titleField: 'name', subtitleField: '', imageField: 'photo' }
const rowWith = (photo) => ({ id: 9, data: [{ columnId: 1, value: 'Chair' }, { columnId: 2, value: photo }] })

describe('cardOf with a file column as the image', () => {
	it('shows the preview of the stored file', () => {
		const card = cardOf(rowWith(42), columns, settings)
		expect(card.title).to.equal('Chair')
		expect(card.image).to.match(/\/core\/preview\?fileId=42&x=\d+&y=\d+&a=1$/)
	})

	it('shows the preview of a file the rows listing describes as an object', () => {
		const card = cardOf(rowWith({ id: 206, name: 'chair.png', mimetype: 'image/png' }), columns, settings)
		expect(card.image).to.match(/\/core\/preview\?fileId=206&x=\d+&y=\d+&a=1$/)
	})

	it('shows no image when the row has no file', () => {
		expect(cardOf(rowWith(null), columns, settings).image).to.equal('')
		expect(cardOf({ id: 9, data: [] }, columns, settings).image).to.equal('')
	})

	it('shows no image for a file the reader cannot open', () => {
		expect(cardOf(rowWith({ accessible: false }), columns, settings).image).to.equal('')
		expect(cardOf(rowWith({ id: 4, accessible: false }), columns, settings).image).to.equal('')
	})

	it('keeps reading the address of a link column', () => {
		const row = { id: 9, data: [{ columnId: 1, value: 'Chair' }, { columnId: 3, value: '/index.php/core/preview?fileId=7' }] }
		expect(cardOf(row, columns, { ...settings, imageField: 'link' }).image).to.equal('/index.php/core/preview?fileId=7')
	})
})
