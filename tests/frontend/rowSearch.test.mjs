/*!
 * SPDX-FileCopyrightText: 2027 Nextcloud GmbH and Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

import assert from 'node:assert/strict'
import { describe, it } from 'node:test'

// the column classes reach the Nextcloud helpers, which read the page
globalThis.window = { location: { protocol: 'https:', host: 'cloud.example' }, _oc_webroot: '' }
globalThis.document = { documentElement: { dataset: {} }, getElementsByTagName: () => [{ getAttribute: () => null }], querySelector: () => null, addEventListener: () => {} }
const { sortRows } = await import('../../src/shared/components/ncTable/mixins/rowSearch.js')

describe('sortRows', () => {
	const rows = [{ id: 2 }, { id: 1 }]

	it('keeps the rows as they are without sort rules', () => {
		assert.equal(sortRows(rows, [], null), rows)
		assert.equal(sortRows(rows, [], []), rows)
	})
})
