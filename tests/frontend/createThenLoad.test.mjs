/*!
 * SPDX-FileCopyrightText: 2027 Nextcloud GmbH and Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

import assert from 'node:assert/strict'
import { describe, it } from 'node:test'
import { createThenLoad } from '../../src/shared/utils/createThenLoad.js'

describe('createThenLoad', () => {
	it('answers the created id after loading it', async () => {
		const loaded = []
		assert.equal(await createThenLoad(async () => 7, async id => loaded.push(id)), 7)
		assert.deepEqual(loaded, [7])
	})

	it('answers the created id when the load fails', async () => {
		assert.equal(await createThenLoad(async () => 7, async () => { throw new Error('reload failed') }), 7)
	})

	it('rejects when the create fails and loads nothing', async () => {
		let loaded = false
		await assert.rejects(createThenLoad(async () => { throw new Error('refused') }, async () => { loaded = true }), /refused/)
		assert.equal(loaded, false)
	})
})
