/*!
 * SPDX-FileCopyrightText: 2027 Nextcloud GmbH and Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

import assert from 'node:assert/strict'
import { describe, it } from 'node:test'
import { loadLatest } from '../../src/modules/grid/widgets/latestLoad.js'

describe('loadLatest', () => {
	it('settles the newest load with the results of its requests', async () => {
		const outcomes = []
		await loadLatest(() => true, () => [Promise.resolve(1), Promise.resolve(2)], outcome => outcomes.push(outcome))
		assert.deepEqual(outcomes, [{ results: [1, 2] }])
	})

	it('settles a failed load with the error', async () => {
		const error = new Error('Request failed with status code 500')
		const outcomes = []
		await loadLatest(() => true, () => [Promise.resolve(1), Promise.reject(error)], outcome => outcomes.push(outcome))
		assert.deepEqual(outcomes, [{ failed: true, error }])
	})

	it('settles the load that started as an error when starting the requests throws', async () => {
		const outcomes = []
		await loadLatest(() => true, () => { throw new Error('no target') }, outcome => outcomes.push(outcome))
		assert.equal(outcomes[0].failed, true)
	})

	it('leaves the widget alone when a newer load started meanwhile, whether the old one succeeded or failed', async () => {
		let latest = 1
		const outcomes = []
		const first = loadLatest(() => latest === 1, () => [new Promise(resolve => setTimeout(() => resolve('old'), 10))], outcome => outcomes.push(outcome))
		const failing = loadLatest(() => latest === 1, () => [new Promise((resolve, reject) => setTimeout(() => reject(new Error('old')), 10))], outcome => outcomes.push(outcome))
		latest = 2
		await loadLatest(() => latest === 2, () => [Promise.resolve('new')], outcome => outcomes.push(outcome))
		await Promise.all([first, failing])
		assert.deepEqual(outcomes, [{ results: ['new'] }])
	})
})
