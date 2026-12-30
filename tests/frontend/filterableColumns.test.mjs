/*!
 * SPDX-FileCopyrightText: 2026 Nextcloud GmbH and Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

import assert from 'node:assert/strict'
import { describe, it } from 'node:test'
import { filterableColumns } from '../../src/shared/utils/columnUtils.js'

const column = (id, operators) => ({ id, getPossibleOperators: () => operators })

describe('filterableColumns', () => {
	it('leaves out a column without filter operators, such as a json column', () => {
		const text = column(1, [{ id: 'contains' }])
		const json = column(2, [])
		assert.deepEqual(filterableColumns([text, json]), [text])
	})

	it('keeps an entry that is no column object', () => {
		const meta = { id: -1 }
		assert.deepEqual(filterableColumns([meta]), [meta])
	})

	it('answers an empty list without columns', () => {
		assert.deepEqual(filterableColumns(null), [])
	})
})
