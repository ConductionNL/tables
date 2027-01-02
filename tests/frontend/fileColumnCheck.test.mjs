/*!
 * SPDX-FileCopyrightText: 2027 Nextcloud GmbH and Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

import assert from 'node:assert/strict'
import { describe, it } from 'node:test'
import { createFileColumnCheck } from '../../src/shared/utils/fileColumnCheck.js'

const table = { id: '3', nodeType: 0 }
const view = { id: '7', nodeType: 1 }

describe('the file note check of an application', () => {
	it('loads the columns of each resource once, however often the resources change', async () => {
		const requests = []
		const check = createFileColumnCheck(async (ids) => {
			requests.push(ids)
			return ids.viewId === 7 ? [{ type: 'file' }] : [{ type: 'text' }]
		})
		const resources = [{ ...table, read: true }, { ...view, read: true }]

		assert.equal(await check.sharesFileColumn(resources), true)
		resources[0].update = true
		assert.equal(await check.sharesFileColumn(resources), true)
		assert.equal(await check.sharesFileColumn([...resources]), true)

		assert.deepEqual(requests, [{ tableId: 3, viewId: null }, { tableId: null, viewId: 7 }])
	})

	it('loads only a resource that was added', async () => {
		const requests = []
		const check = createFileColumnCheck(async (ids) => {
			requests.push(ids)
			return []
		})

		assert.equal(await check.sharesFileColumn([table]), false)
		assert.equal(await check.sharesFileColumn([table, view]), false)

		assert.deepEqual(requests, [{ tableId: 3, viewId: null }, { tableId: null, viewId: 7 }])
	})

	it('treats a failed load as no file column and does not ask again', async () => {
		let calls = 0
		const check = createFileColumnCheck(async () => {
			calls++
			throw new Error('network')
		})

		assert.equal(await check.sharesFileColumn([view]), false)
		assert.equal(await check.sharesFileColumn([view]), false)
		assert.equal(calls, 1)
	})
})
