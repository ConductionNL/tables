/*!
 * SPDX-FileCopyrightText: 2027 Nextcloud GmbH and Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

import assert from 'node:assert/strict'
import { describe, it } from 'node:test'
import {
	awaitsPageFilter,
	filterParam,
	filterParams,
	periodBounds,
	periodFilters,
	periodOf,
	resolvePeriodTokens,
	sharedFilterFields,
	withPageFilter,
} from '../../src/modules/grid/widgets/aggregateFilters.js'

// Periods follow the viewer's calendar, so the tests run east of UTC where the two differ
process.env.TZ = 'Europe/Amsterdam'

describe('filterParam', () => {
	it('keys each filter by field and operator, with is-equal as the default', () => {
		assert.deepEqual(filterParam([{ field: 'status', value: 'open' }, { field: 'size', operator: 'is-greater-than', value: '3' }]), {
			status: { 'is-equal': 'open' },
			size: { 'is-greater-than': '3' },
		})
	})

	it('turns a field and operator given twice into a list of values', () => {
		assert.deepEqual(filterParam([
			{ field: 'status', operator: 'is-equal', value: 'open' },
			{ field: 'status', operator: 'is-equal', value: 'new' },
			{ field: 'status', operator: 'is-equal', value: 'open' },
			{ field: 'status', operator: 'is-equal', value: 'done' },
		]), { status: { 'is-equal': ['open', 'new', 'done'] } })
	})

	it('keeps one value when the same filter is given twice', () => {
		assert.deepEqual(filterParam([{ field: 'a', value: 'x' }, { field: 'a', value: 'x' }]), { a: { 'is-equal': 'x' } })
		assert.deepEqual(filterParam(undefined), {})
	})
})

describe('filterParams', () => {
	it('sends groups of conditions as filterGroups and the page filter as filter', () => {
		const groups = [[{ columnId: 1, operator: 'is-equal', value: 'a' }], []]
		assert.deepEqual(filterParams({ filter: groups, pageFilters: [{ field: 'owner', value: 'me' }] }), {
			filter: { owner: { 'is-equal': 'me' } },
			filterGroups: JSON.stringify([[{ columnId: 1, operator: 'is-equal', value: 'a' }]]),
		})
	})

	it('sends a flat list saved before filter groups as filter, with the extra filters', () => {
		assert.deepEqual(filterParams({ filter: [{ field: 'a', value: '1' }] }, [{ field: 'b', operator: 'is-lower-than', value: '2' }]), {
			filter: { a: { 'is-equal': '1' }, b: { 'is-lower-than': '2' } },
		})
	})

	it('sends nothing without filters', () => {
		assert.deepEqual(filterParams({}), {})
		assert.deepEqual(filterParams({ filter: [[]] }), {})
	})
})

describe('periodBounds', () => {
	it('starts a week on Monday', () => {
		// Sunday 10 January 2027
		assert.deepEqual(periodBounds('week', new Date(2027, 0, 10, 12)), { previousStart: '2026-12-28', currentStart: '2027-01-04', nextStart: '2027-01-11' })
		// Monday 4 January 2027
		assert.deepEqual(periodBounds('week', new Date(2027, 0, 4, 12)), { previousStart: '2026-12-28', currentStart: '2027-01-04', nextStart: '2027-01-11' })
	})

	it('goes back over the year for the month before January', () => {
		assert.deepEqual(periodBounds('month', new Date(2027, 0, 15)), { previousStart: '2026-12-01', currentStart: '2027-01-01', nextStart: '2027-02-01' })
		assert.deepEqual(periodBounds('month', new Date(2027, 11, 15)), { previousStart: '2027-11-01', currentStart: '2027-12-01', nextStart: '2028-01-01' })
	})

	it('counts quarters from January, April, July and October', () => {
		assert.deepEqual(periodBounds('quarter', new Date(2027, 1, 15)), { previousStart: '2026-10-01', currentStart: '2027-01-01', nextStart: '2027-04-01' })
		assert.deepEqual(periodBounds('quarter', new Date(2027, 10, 30)), { previousStart: '2027-07-01', currentStart: '2027-10-01', nextStart: '2028-01-01' })
	})

	it('follows the viewer\'s calendar day, not the UTC one', () => {
		// 00:30 on 1 January in Amsterdam is still 31 December in UTC
		assert.equal(periodBounds('month', new Date(2027, 0, 1, 0, 30)).currentStart, '2027-01-01')
		// 00:30 on Monday 4 January in Amsterdam is still Sunday in UTC
		assert.equal(periodBounds('week', new Date(2027, 0, 4, 0, 30)).currentStart, '2027-01-04')
	})
})

describe('periodFilters and periodOf', () => {
	it('keeps a preset as tokens and reads it back', () => {
		const filters = periodFilters('due', { preset: 'month' })
		assert.deepEqual(filters, [
			{ field: 'due', operator: 'is-greater-than-or-equal', value: '@period-start:month' },
			{ field: 'due', operator: 'is-lower-than', value: '@period-end:month' },
		])
		assert.deepEqual(periodOf(filters, 'due'), { preset: 'month', from: '', to: '' })
	})

	it('keeps a custom range with an exclusive end and reads it back', () => {
		for (const period of [
			{ preset: 'custom', from: '2027-01-01', to: '2027-01-31' },
			{ preset: 'custom', from: '2028-02-01', to: '2028-02-29' },
			{ preset: 'custom', from: '', to: '2026-12-31' },
			{ preset: 'custom', from: '2027-03-01', to: '' },
		]) {
			assert.deepEqual(periodOf(periodFilters('due', period), 'due'), period)
		}
		assert.deepEqual(periodFilters('due', { preset: 'custom', from: '', to: '2026-12-31' }), [{ field: 'due', operator: 'is-lower-than', value: '2027-01-01' }])
	})

	it('has no filters for any period and reads other columns as any', () => {
		assert.deepEqual(periodFilters('due', { preset: 'any' }), [])
		assert.deepEqual(periodFilters('due', null), [])
		assert.deepEqual(periodOf(periodFilters('due', { preset: 'week' }), 'start'), { preset: 'any', from: '', to: '' })
		assert.deepEqual(periodOf(undefined, 'due'), { preset: 'any', from: '', to: '' })
	})
})

describe('resolvePeriodTokens', () => {
	it('replaces tokens with today\'s dates and leaves other filters alone', () => {
		const now = new Date(2027, 4, 20)
		assert.deepEqual(resolvePeriodTokens([
			...periodFilters('due', { preset: 'quarter' }),
			{ field: 'status', operator: 'is-equal', value: 3 },
		], now), [
			{ field: 'due', operator: 'is-greater-than-or-equal', value: '2027-04-01' },
			{ field: 'due', operator: 'is-lower-than', value: '2027-07-01' },
			{ field: 'status', operator: 'is-equal', value: 3 },
		])
	})
})

describe('withPageFilter and awaitsPageFilter', () => {
	it('adds the page filter only to a widget that follows it', () => {
		const pageFilter = { ready: true, filters: [{ field: 'owner', operator: 'is-equal', value: 'me' }] }
		assert.deepEqual(withPageFilter({ pageFilter: 'follow', aggregate: 'count' }, pageFilter), { pageFilter: 'follow', aggregate: 'count', pageFilters: pageFilter.filters })
		const own = { aggregate: 'count' }
		assert.equal(withPageFilter(own, pageFilter), own)
		assert.equal(withPageFilter({ pageFilter: 'follow' }, { filters: [] }).pageFilters, undefined)
	})

	it('waits only while a followed page filter is not read yet', () => {
		assert.equal(awaitsPageFilter({ pageFilter: 'follow' }, { ready: false }), true)
		assert.equal(awaitsPageFilter({ pageFilter: 'follow' }, { ready: true }), false)
		assert.equal(awaitsPageFilter({}, { ready: false }), false)
		assert.equal(awaitsPageFilter({ pageFilter: 'follow' }, null), false)
	})
})

describe('sharedFilterFields', () => {
	const status = (options) => ({ id: 1, technicalName: 'status', title: 'Status', type: 'selection', subtype: '', selectionOptions: options })
	const due = { id: 2, technicalName: 'due', title: 'Due', type: 'datetime', subtype: 'date' }
	const tags = { id: 3, technicalName: 'tags', title: 'Tags', type: 'selection', subtype: 'multi', selectionOptions: [] }

	it('offers the columns every source has, with options only when they are the same', () => {
		const same = [{ id: 1, label: 'Open' }]
		assert.deepEqual(sharedFilterFields([[status(same), due, tags], [status(same), due]]), [
			{ field: 'status', title: 'Status', options: [{ id: 1, label: 'Open' }], operator: 'is-equal', isDate: false },
			{ field: 'due', title: 'Due', options: null, operator: 'is-equal', isDate: true },
		])
		assert.equal(sharedFilterFields([[status(same)], [status([{ id: 1, label: 'New' }])]])[0].options, null)
	})

	it('narrows to the names asked for, by technical name or id, and uses contains-item for a multi selection', () => {
		assert.deepEqual(sharedFilterFields([[status([]), due, tags]], ['3', 'missing']).map(field => [field.field, field.operator]), [['tags', 'contains-item']])
	})

	it('offers the names asked for as text fields when no source is read', () => {
		assert.deepEqual(sharedFilterFields([], ['a']), [{ field: 'a', title: 'a', options: null, operator: 'is-equal', isDate: false }])
	})
})
