/*!
 * SPDX-FileCopyrightText: 2026 Nextcloud GmbH and Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

import assert from 'node:assert/strict'
import { describe, it } from 'node:test'
import { listColumns, listingQuery, rowsPath } from '../../src/modules/index/indexListing.js'

const context = {
	nodes: {
		20: { node_id: 3, node_type: 0 },
		21: { node_id: 8, node_type: 1 },
	},
}

describe('rowsPath', () => {
	it('points a table binding at the tables rows listing', () => {
		assert.equal(rowsPath(context, { nodeRelId: 20 }), '/apps/tables/api/2/tables/3/rows')
	})

	it('points a view binding at the views rows listing', () => {
		assert.equal(rowsPath(context, { nodeRelId: 21 }), '/apps/tables/api/2/views/8/rows')
	})

	it('has no path while the binding is cleared or gone', () => {
		assert.equal(rowsPath(context, { nodeRelId: null }), null)
		assert.equal(rowsPath(context, { nodeRelId: 99 }), null)
	})

	it('reads the binding of a page as the application payload spells it', () => {
		assert.equal(rowsPath(context, { node_rel_id: 20 }), '/apps/tables/api/2/tables/3/rows')
	})
})

describe('listingQuery', () => {
	it('asks for one page with the default size and never for the whole table', () => {
		assert.deepEqual(listingQuery({ settings: null }, 1), { page: 1, limit: 25, shape: 'object' })
	})

	it('takes the size and the order from the settings of the page', () => {
		assert.deepEqual(listingQuery({ settings: { limit: 50, order: '-title' } }, 3), { page: 3, limit: 50, shape: 'object', sort: '-title' })
	})

	it('ignores a size that is not a positive whole number and a page below 1', () => {
		assert.deepEqual(listingQuery({ settings: { limit: 0 } }, 0), { page: 1, limit: 25, shape: 'object' })
	})
})

describe('listColumns', () => {
	it('uses the columns of the settings', () => {
		assert.deepEqual(listColumns({ settings: { columns: ['name', 'status'] } }, [{ name: 'a' }]), ['name', 'status'])
	})

	it('falls back to the properties of the first row without the metadata', () => {
		assert.deepEqual(listColumns({ settings: null }, [{ name: 'a', status: 'b', '@self': { id: 1 } }]), ['name', 'status'])
	})

	it('has no columns without rows', () => {
		assert.deepEqual(listColumns({ settings: null }, []), [])
	})
})
