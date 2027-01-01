/*!
 * SPDX-FileCopyrightText: 2026 Nextcloud GmbH and Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

import assert from 'node:assert/strict'
import { describe, it } from 'node:test'
import { searchTerm, toggleColumn } from '../../src/modules/index/indexSidebarState.js'

const order = ['title', 'status', 'due']

describe('toggleColumn', () => {
	it('switches a column off and keeps the others', () => {
		assert.deepEqual(toggleColumn(order, ['title', 'status', 'due'], 'status'), ['title', 'due'])
	})

	it('switches a column on in the order of the table', () => {
		assert.deepEqual(toggleColumn(order, ['due', 'title'], 'status'), ['title', 'status', 'due'])
	})

	it('keeps the last shown column on', () => {
		assert.deepEqual(toggleColumn(order, ['title'], 'title'), ['title'])
	})
})

describe('searchTerm', () => {
	it('trims the term and sends nothing for an empty one', () => {
		assert.equal(searchTerm('  acme '), 'acme')
		assert.equal(searchTerm('   '), null)
		assert.equal(searchTerm(undefined), null)
	})
})
