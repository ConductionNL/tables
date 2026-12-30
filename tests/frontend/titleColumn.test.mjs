/**
 * SPDX-FileCopyrightText: 2026 Nextcloud GmbH and Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

import assert from 'node:assert/strict'
import { describe, it } from 'node:test'
import { defaultColumns, defaultTitleColumn } from '../../src/modules/grid/widgets/titleColumn.js'

const status = { id: 1, type: 'selection', subtype: '' }
const deadline = { id: 2, type: 'datetime', subtype: 'date' }
const note = { id: 3, type: 'text', subtype: 'long' }
const title = { id: 4, type: 'text', subtype: 'line' }
const photo = { id: 5, type: 'file', subtype: '' }
const caseType = { id: 6, type: 'relation', subtype: '' }

describe('defaultTitleColumn', () => {
	it('takes the first one-line text column over a status that comes first', () => {
		assert.equal(defaultTitleColumn([status, deadline, note, title]), title)
	})

	it('takes another text column when there is no one-line text', () => {
		assert.equal(defaultTitleColumn([status, note, deadline]), note)
	})

	it('takes a column that is not a status, file, date or number before falling back', () => {
		assert.equal(defaultTitleColumn([status, photo, caseType]), caseType)
	})

	it('falls back to the first column, and to nothing without columns', () => {
		assert.equal(defaultTitleColumn([status, deadline]), status)
		assert.equal(defaultTitleColumn([]), null)
	})
})

describe('defaultColumns', () => {
	it('puts the title column in front and keeps the others in order', () => {
		assert.deepEqual(defaultColumns([status, deadline, title, note], 3), [title, status, deadline])
	})

	it('shows no columns for a source without columns', () => {
		assert.deepEqual(defaultColumns([], 3), [])
	})
})
