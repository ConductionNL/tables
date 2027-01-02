/*!
 * SPDX-FileCopyrightText: 2027 Nextcloud GmbH and Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

import assert from 'node:assert/strict'
import { mkdirSync, readFileSync, writeFileSync } from 'node:fs'
import { dirname, resolve } from 'node:path'
import { fileURLToPath, pathToFileURL } from 'node:url'
import { beforeEach, describe, it } from 'node:test'

const root = resolve(dirname(fileURLToPath(import.meta.url)), '../../')
const calls = []
let answer = null

globalThis.__rowsListingStore = {
	fetchRowPage: async params => {
		calls.push(params)
		return answer
	},
}

/**
 * Loads src/shared/api/rowsListing.js with the data store and the constants module replaced.
 *
 * @return {Promise<object>} the module
 */
async function loadRowsListing() {
	const source = readFileSync(resolve(root, 'src/shared/api/rowsListing.js'), 'utf8')
		.replace(/import \{ useDataStore \} from '[^']+'/, 'const useDataStore = () => globalThis.__rowsListingStore')
		.replace(/import \{[^}]*\} from '..\/constants.ts'/, 'const TYPE_META_ID = -1, TYPE_META_CREATED_BY = -2, TYPE_META_UPDATED_BY = -3, TYPE_META_CREATED_AT = -4, TYPE_META_UPDATED_AT = -5')
	const dir = resolve(root, 'node_modules/.cache/rows-listing-tests')
	mkdirSync(dir, { recursive: true })
	const file = resolve(dir, `rowsListing-${Math.random().toString(36).slice(2)}.mjs`)
	writeFileSync(file, source)
	return import(pathToFileURL(file).href)
}

describe('fetchRowsPage', () => {
	beforeEach(() => {
		calls.length = 0
		answer = { results: [{ id: 1 }], total: 7, page: 2, pages: 3, limit: 10 }
	})

	it('reads the page through the data store, so the widgets share its cache', async () => {
		const { fetchRowsPage } = await loadRowsListing()

		const page = await fetchRowsPage({ type: 'view', id: 12 }, { page: 2, limit: 10, search: ' ada ' })

		assert.deepEqual(calls, [{ isView: true, elementId: 12, query: { page: 2, limit: 10, search: 'ada' }, force: false }])
		assert.deepEqual(page, { rows: [{ id: 1 }], total: 7, page: 2, pages: 3, limit: 10 })
	})

	it('reads a table as a table', async () => {
		const { fetchRowsPage } = await loadRowsListing()

		await fetchRowsPage({ type: 'table', id: 3 }, { page: 1, limit: 5 })

		assert.equal(calls[0].isView, false)
		assert.equal(calls[0].elementId, 3)
	})

	it('refuses when the store could not read the page', async () => {
		const { fetchRowsPage } = await loadRowsListing()
		answer = null

		await assert.rejects(() => fetchRowsPage({ type: 'table', id: 3 }, { page: 1, limit: 5 }), /could not be read/)
	})
})

describe('fetchAllRows', () => {
	beforeEach(() => {
		calls.length = 0
	})

	it('reads every page from the server, not from the store cache', async () => {
		const { fetchAllRows } = await loadRowsListing()
		let served = 0
		globalThis.__rowsListingStore.fetchRowPage = async params => {
			calls.push(params)
			served++
			return { results: [{ id: served }], total: 2, page: served, pages: 2, limit: 500 }
		}

		const rows = await fetchAllRows({ type: 'table', id: 4 }, {})

		assert.deepEqual(rows, [{ id: 1 }, { id: 2 }])
		assert.deepEqual(calls.map(call => [call.query.page, call.query.limit, call.force]), [[1, 500, true], [2, 500, true]])
	})
})
