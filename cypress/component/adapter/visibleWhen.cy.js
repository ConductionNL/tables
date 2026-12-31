/**
 * SPDX-FileCopyrightText: 2026 Nextcloud GmbH and Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
import { compare, evaluateVisibleWhen, evaluateVisibleWhenLocal } from '../../../src/shared/adapter/visibleWhen.js'

describe('evaluateVisibleWhenLocal', () => {
	it('shows an element without a condition', () => {
		expect(evaluateVisibleWhenLocal(null, {})).to.equal(true)
	})

	it('compares a field of the record', () => {
		expect(evaluateVisibleWhenLocal({ field: 'status', value: 'open' }, { status: 'open' })).to.equal(true)
		expect(evaluateVisibleWhenLocal({ field: 'owner.id', op: 'neq', value: 'ann' }, { owner: { id: 'ann' } })).to.equal(false)
	})

	it('needs the reader in a listed group, and hides while the groups are unknown', () => {
		const condition = { readerGroups: ['board', 'admin'] }
		expect(evaluateVisibleWhenLocal(condition, {}, { readerGroups: ['board'] })).to.equal(true)
		expect(evaluateVisibleWhenLocal(condition, {}, { readerGroups: ['staff'] })).to.equal(false)
		expect(evaluateVisibleWhenLocal(condition, {}, { readerGroups: null })).to.equal(false)
	})

	it('needs an installed app', () => {
		expect(evaluateVisibleWhenLocal({ appInstalled: 'calendar' }, {}, { installedApps: ['calendar'] })).to.equal(true)
		expect(evaluateVisibleWhenLocal({ appInstalled: 'calendar' }, {}, { installedApps: [] })).to.equal(false)
	})

	it('combines with all and any, and reads a remote condition as false', () => {
		const record = { status: 'open' }
		expect(evaluateVisibleWhenLocal({ all: [{ field: 'status', value: 'open' }, { field: 'status', op: 'notEmpty' }] }, record)).to.equal(true)
		expect(evaluateVisibleWhenLocal({ any: [{ field: 'status', value: 'done' }, { field: 'status', value: 'open' }] }, record)).to.equal(true)
		expect(evaluateVisibleWhenLocal({ source: { type: 'table', id: 1 } }, record)).to.equal(false)
	})
})

describe('evaluateVisibleWhen', () => {
	it('shows an element when the count of its source holds, with one count call', async () => {
		const calls = []
		const count = async (source, filter) => {
			calls.push({ source, filter })
			return 3
		}
		const condition = { source: { type: 'view', id: 4, filter: { 5: { eq: 'open' } } }, op: 'gte', value: 3 }
		expect(await evaluateVisibleWhen(condition, {}, { count })).to.equal(true)
		expect(calls).to.deep.equal([{ source: condition.source, filter: { 5: { eq: 'open' } } }])
	})

	it('reads more than zero rows as shown by default and an empty source as hidden', async () => {
		expect(await evaluateVisibleWhen({ source: { type: 'table', id: 1 } }, {}, { count: async () => 1 })).to.equal(true)
		expect(await evaluateVisibleWhen({ source: { type: 'table', id: 1 } }, {}, { count: async () => 0 })).to.equal(false)
	})

	it('hides the element when the count is not answered', async () => {
		const failing = async () => { throw new Error('offline') }
		expect(await evaluateVisibleWhen({ source: { type: 'table', id: 1 } }, {}, { count: failing })).to.equal(false)
	})

	it('does not count when a precondition fails', async () => {
		let counted = false
		const count = async () => { counted = true; return 9 }
		expect(await evaluateVisibleWhen({ appInstalled: 'deck', source: { type: 'table', id: 1 } }, {}, { count, installedApps: [] })).to.equal(false)
		expect(counted).to.equal(false)
	})
})

describe('compare', () => {
	it('knows the list and empty operators', () => {
		expect(compare('a', 'in', ['a', 'b'])).to.equal(true)
		expect(compare('c', 'notIn', ['a', 'b'])).to.equal(true)
		expect(compare([], 'empty')).to.equal(true)
		expect(compare('x', 'unknown', 'x')).to.equal(false)
	})
})
