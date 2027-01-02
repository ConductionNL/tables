/*!
 * SPDX-FileCopyrightText: 2027 Nextcloud GmbH and Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

import assert from 'node:assert/strict'
import { readFileSync } from 'node:fs'
import { describe, it } from 'node:test'
import { parse } from 'vue/compiler-sfc'
import { showsDetailRow } from '../../src/modules/grid/widgets/detailRow.js'

const script = parse(readFileSync(new URL('../../src/modules/grid/widgets/DataWidget.vue', import.meta.url), 'utf8')).descriptor.script.content
// the body of a method or computed property of the component, up to the next member at the same indent
const member = (name) => script.match(new RegExp(`\\n\\t\\t(?:async )?${name}\\([^)]*\\) \\{\\n([\\s\\S]*?)\\n\\t\\t\\},?\\n`))?.[1] ?? ''

describe('showsDetailRow', () => {
	it('is true on the detail page of the table the widget shows', () => {
		assert.equal(showsDetailRow({ type: 'table', id: 4 }, { tableId: 4, rowId: 9 }), true)
	})

	it('is false for another table, a view, or a page without a detail row', () => {
		assert.equal(showsDetailRow({ type: 'table', id: 5 }, { tableId: 4, rowId: 9 }), false)
		assert.equal(showsDetailRow({ type: 'view', id: 4 }, { tableId: 4, rowId: 9 }), false)
		assert.equal(showsDetailRow({ type: 'table', id: 4 }, null), false)
		assert.equal(showsDetailRow(null, { tableId: 4, rowId: 9 }), false)
	})
})

describe('DataWidget on a detail page', () => {
	it('reads no page of rows while it shows the detail row', () => {
		assert.match(member('loadPage'), /if \(!this\.target \|\| this\.showsDetailRow\) \{\n\t+return/)
	})

	it('has no filter of the rows by the detail row', () => {
		assert.doesNotMatch(member('rows'), /detailRow/)
	})
})
