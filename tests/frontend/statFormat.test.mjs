/**
 * SPDX-FileCopyrightText: 2026 Nextcloud GmbH and Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

import assert from 'node:assert/strict'
import { describe, it } from 'node:test'
import { formatStatValue } from '../../src/modules/grid/widgets/statFormat.js'

describe('formatStatValue', () => {
	it('shows a sum over a euro column with its prefix and two decimals', () => {
		assert.equal(formatStatValue(16999.5, { prefix: '€ ', suffix: '', decimals: 2 }, 'en-US'), '€ 16,999.50')
	})

	it('rounds to the column decimals and adds its suffix', () => {
		assert.equal(formatStatValue(12.345, { prefix: '', suffix: ' kg', decimals: 1 }, 'en-US'), '12.3 kg')
		assert.equal(formatStatValue(3, { prefix: '', suffix: '', decimals: 0 }, 'en-US'), '3')
	})

	it('keeps at most two decimals without a format, as for a count', () => {
		assert.equal(formatStatValue(42, null, 'en-US'), '42')
		assert.equal(formatStatValue(2.3456, null, 'en-US'), '2.35')
		assert.equal(formatStatValue(2.3456, { prefix: '', suffix: '', decimals: null }, 'en-US'), '2.35')
	})

	it('shows a dash when there is no value', () => {
		assert.equal(formatStatValue(null, { prefix: '€', suffix: '', decimals: 2 }), '–')
		assert.equal(formatStatValue(undefined), '–')
	})
})
