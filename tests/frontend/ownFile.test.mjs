/*!
 * SPDX-FileCopyrightText: 2027 Nextcloud GmbH and Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

import assert from 'node:assert/strict'
import { describe, it } from 'node:test'

// the Nextcloud helpers read the signed-in user and the web root from the page
globalThis.window = { location: { protocol: 'https:', host: 'cloud.example', origin: 'https://cloud.example' }, _oc_webroot: '' }
const { fileNameOf, findOwnFile, searchBody } = await import('../../src/modules/grid/widgets/ownFile.js')

describe('searchBody', () => {
	it('looks the file id up under the root of the viewer', () => {
		const body = searchBody('alice', '512')
		assert.match(body, /<d:href>\/files\/alice<\/d:href>/)
		assert.match(body, /<d:literal>512<\/d:literal>/)
	})

	it('takes a file id of digits only', () => {
		assert.match(searchBody('alice', 512), /<d:literal>512<\/d:literal>/)
		for (const fileId of ['512</d:literal></d:eq><d:eq><d:literal>1', '12a', '', ' 12', null]) {
			assert.throws(() => searchBody('alice', fileId), /file id/)
		}
	})
})

describe('findOwnFile', () => {
	it('looks nothing up for a file id that is not a number', async () => {
		assert.equal(await findOwnFile('1</d:literal>'), null)
	})
})

describe('fileNameOf', () => {
	it('gives the decoded last segment of an href', () => {
		assert.equal(fileNameOf('/remote.php/dav/files/alice/Cases/van%20photo.png'), 'van photo.png')
		assert.equal(fileNameOf('/remote.php/dav/files/alice/Cases/'), 'Cases')
		assert.equal(fileNameOf('/remote.php/dav/files/alice/100%'), '100%')
	})
})
