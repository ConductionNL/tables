/*!
 * SPDX-FileCopyrightText: 2027 Nextcloud GmbH and Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

import assert from 'node:assert/strict'
import { describe, it } from 'node:test'
import { loadLatest } from '../../src/modules/grid/widgets/latestLoad.js'
import { deltaChange, gaugePercent, statRequests } from '../../src/modules/grid/widgets/statWidget.js'

describe('statRequests', () => {
	it('asks one number for a stat or a gauge', () => {
		const effective = { aggregate: 'sum', field: 'amount', pageFilters: [] }
		assert.deepEqual(statRequests('stat', { aggregate: 'sum' }, effective), [{ settings: effective, extraFilters: [] }])
		assert.deepEqual(statRequests('gauge', {}, effective), [{ settings: effective, extraFilters: [] }])
	})

	it('asks the current and the earlier period for a delta, over its date field', () => {
		const requests = statRequests('delta', { period: 'month', dateField: 'due' }, { aggregate: 'count' }, new Date(2027, 2, 10))
		assert.deepEqual(requests.map(request => request.extraFilters), [
			[{ field: 'due', operator: 'is-greater-than-or-equal', value: '2027-03-01' }, { field: 'due', operator: 'is-lower-than', value: '2027-04-01' }],
			[{ field: 'due', operator: 'is-greater-than-or-equal', value: '2027-02-01' }, { field: 'due', operator: 'is-lower-than', value: '2027-03-01' }],
		])
		assert.equal(statRequests('delta', { period: 'week' }, {}, new Date(2027, 2, 10))[0].extraFilters[0].field, 'createdAt')
	})

	it('asks one number per stat of a stats block, each with the widget filter', () => {
		const settings = { stats: [{ label: 'Open', aggregate: 'count' }, { label: 'Total', aggregate: 'sum', field: 'amount' }] }
		const effective = { ...settings, filter: [[{ columnId: 1 }]], pageFilters: [{ field: 'owner', value: 'me' }] }
		assert.deepEqual(statRequests('statsblock', settings, effective).map(request => request.settings), [
			{ label: 'Open', aggregate: 'count', filter: effective.filter, pageFilters: effective.pageFilters },
			{ label: 'Total', aggregate: 'sum', field: 'amount', filter: effective.filter, pageFilters: effective.pageFilters },
		])
		assert.deepEqual(statRequests('statsblock', {}, {}), [])
	})
})

describe('gaugePercent', () => {
	it('rounds to a whole percentage between 0 and 100', () => {
		assert.equal(gaugePercent(25, 200), 13)
		assert.equal(gaugePercent(300, '200'), 100)
		assert.equal(gaugePercent(-5, 200), 0)
		assert.equal(gaugePercent(null, 200), 0)
	})

	it('is 0 without a positive target', () => {
		assert.equal(gaugePercent(5, 0), 0)
		assert.equal(gaugePercent(5, ''), 0)
		assert.equal(gaugePercent(5, -1), 0)
	})
})

describe('deltaChange', () => {
	it('is the difference, or null when a value is missing', () => {
		assert.equal(deltaChange(7, 4), 3)
		assert.equal(deltaChange(2, 4), -2)
		assert.equal(deltaChange(null, 4), null)
		assert.equal(deltaChange(4, null), null)
		assert.equal(deltaChange(4, undefined), null)
	})
})

describe('loadLatest', () => {
	const deferred = () => {
		let resolve, reject
		const promise = new Promise((res, rej) => { resolve = res; reject = rej })
		return { promise, resolve, reject }
	}

	it('settles with the results of the newest load', async () => {
		const outcomes = []
		await loadLatest(() => true, () => [Promise.resolve(1), Promise.resolve(2)], outcome => outcomes.push(outcome))
		assert.deepEqual(outcomes, [{ results: [1, 2] }])
	})

	it('settles a failed newest load as failed', async () => {
		const outcomes = []
		const error = new Error('gone')
		await loadLatest(() => true, () => [Promise.reject(error)], outcome => outcomes.push(outcome))
		assert.deepEqual(outcomes, [{ failed: true, error }])
	})

	it('ignores an older load that fails after a newer one succeeded', async () => {
		let latest = 0
		const outcomes = []
		const older = deferred()
		const first = ++latest
		const olderLoad = loadLatest(() => first === latest, () => [older.promise], outcome => outcomes.push(outcome))
		const second = ++latest
		await loadLatest(() => second === latest, () => [Promise.resolve(5)], outcome => outcomes.push(outcome))
		older.reject(new Error('network'))
		await olderLoad
		assert.deepEqual(outcomes, [{ results: [5] }])
	})
})
