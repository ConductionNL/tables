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

describe('columnsPath and the extend parameter', () => {
	it('points a table binding at the table columns and a view binding at the view columns', async () => {
		const { columnsPath } = await import('../../src/modules/index/indexListing.js')
		assert.equal(columnsPath(context, { nodeRelId: 20 }), '/apps/tables/api/2/columns/table/3')
		assert.equal(columnsPath(context, { nodeRelId: 21 }), '/apps/tables/api/2/columns/view/8')
		assert.equal(columnsPath(context, { nodeRelId: 99 }), null)
	})

	it('sends extend only when a relation column is shown', () => {
		assert.equal(listingQuery({}, 1, 'customer').extend, 'customer')
		assert.equal('extend' in listingQuery({}, 1), false)
	})
})

describe('the search parameter', () => {
	it('is sent only when there is a term', () => {
		assert.equal(listingQuery({}, 1, '', 'acme').search, 'acme')
		assert.equal('search' in listingQuery({}, 1, '', null), false)
	})
})
