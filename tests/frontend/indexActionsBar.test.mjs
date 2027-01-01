/*!
 * SPDX-FileCopyrightText: 2026 Nextcloud GmbH and Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

import assert from 'node:assert/strict'
import { describe, it } from 'node:test'
import { rowCount } from '../../src/modules/index/indexActionsBar.js'

describe('rowCount', () => {
	it('is partial when the page holds fewer rows than the listing found', () => {
		assert.deepEqual(rowCount(120, 25), { total: 120, shown: 25, partial: true })
	})

	it('is not partial when everything is on the page', () => {
		assert.deepEqual(rowCount(7, 7), { total: 7, shown: 7, partial: false })
	})

	it('falls back to the shown rows when the listing gave no total', () => {
		assert.deepEqual(rowCount(undefined, 4), { total: 4, shown: 4, partial: false })
	})
})
