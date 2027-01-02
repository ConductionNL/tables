/*!
 * SPDX-FileCopyrightText: 2027 Nextcloud GmbH and Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

import assert from 'node:assert/strict'
import { describe, it } from 'node:test'
import { chartRows, isTooLargeAnswer, linePoints, percentOf, pieSlices, slicePath } from '../../src/modules/grid/widgets/chart.js'

const group = (keys, value, labels = keys) => ({ keys, labels, value })

describe('chartRows', () => {
	it('gives one bar per group with the value as its only part', () => {
		assert.deepEqual(chartRows([group(['open'], 3), group([null], 1)], false, 'Rows', 'Empty'), {
			stacks: ['Rows'],
			rows: [
				{ label: 'open', parts: [{ label: 'Rows', value: 3 }], total: 3 },
				{ label: 'Empty', parts: [{ label: 'Rows', value: 1 }], total: 1 },
			],
		})
	})

	it('splits each bar by the second field of a stacked chart', () => {
		const { stacks, rows } = chartRows([group(['2026-11', 'open'], 2), group(['2026-11', 'closed'], 1), group(['2026-12', 'open'], 4)], true, 'Rows', 'Empty')
		assert.deepEqual(stacks, ['open', 'closed'])
		assert.deepEqual(rows.map(row => [row.label, row.parts.map(part => part.value), row.total]), [
			['2026-11', [2, 1], 3],
			['2026-12', [4, 0], 4],
		])
	})

	it('adds up groups that end up with the same labels', () => {
		const { rows } = chartRows([group(['Empty'], 2), group([null], 3)], false, 'Rows', 'Empty')
		assert.deepEqual(rows, [{ label: 'Empty', parts: [{ label: 'Rows', value: 5 }], total: 5 }])
	})

	it('uses the labels the server sends', () => {
		assert.equal(chartRows([group(['1'], 1, ['Open'])], false, 'Rows', 'Empty').rows[0].label, 'Open')
	})
})

describe('pieSlices', () => {
	it('keeps the index of the row of each slice, also when rows of zero or less have none', () => {
		const slices = pieSlices([{ label: 'a', total: 0 }, { label: 'b', total: 5 }, { label: 'c', total: -1 }, { label: 'd', total: 5 }])
		assert.deepEqual(slices.map(slice => [slice.label, slice.index]), [['b', 1], ['d', 3]])
	})

	it('draws one slice as a whole circle and splits two equal rows in half', () => {
		assert.equal(pieSlices([{ label: 'a', total: 3 }])[0].path, slicePath(0, 0, 1))
		const [first, second] = pieSlices([{ label: 'a', total: 1 }, { label: 'b', total: 1 }])
		assert.match(first.path, /A 1 1 0 0 1/)
		assert.match(second.path, /A 1 1 0 0 1/)
	})

	it('marks a slice over half the pie as the large arc', () => {
		assert.match(pieSlices([{ label: 'a', total: 3 }, { label: 'b', total: 1 }])[0].path, /A 1 1 0 1 1/)
	})

	it('has no slices without a positive total', () => {
		assert.deepEqual(pieSlices([]), [])
		assert.deepEqual(pieSlices([{ label: 'a', total: 0 }, { label: 'b', total: -2 }]), [])
	})
})

describe('percentOf and linePoints', () => {
	it('draws a negative value as 0 and nothing without a positive maximum', () => {
		assert.equal(percentOf(5, 10), 50)
		assert.equal(percentOf(-5, 10), 0)
		assert.equal(percentOf(5, 0), 0)
	})

	it('spreads the points over the width with the largest total at the top', () => {
		assert.deepEqual(linePoints([{ total: 0 }, { total: 5 }, { total: 10 }], 100, 50), [{ x: 0, y: 50 }, { x: 50, y: 25 }, { x: 100, y: 0 }])
		assert.deepEqual(linePoints([{ total: 4 }], 100, 50), [{ x: 50, y: 0 }])
	})
})

describe('isTooLargeAnswer', () => {
	const answer = (status, message) => ({ response: { status, data: { ocs: { data: { message } } } } })

	it('knows the answers for too many rows or groups', () => {
		assert.equal(isTooLargeAnswer(answer(400, 'A grouped value returns at most 500 groups.')), true)
		assert.equal(isTooLargeAnswer(answer(400, 'A grouped sum reads at most 50000 rows; narrow the filter.')), true)
	})

	it('does not take another refusal for one', () => {
		assert.equal(isTooLargeAnswer(answer(400, 'The field 12 is not a column of this table or view.')), false)
		assert.equal(isTooLargeAnswer(answer(400, undefined)), false)
		assert.equal(isTooLargeAnswer(answer(500, 'A grouped value returns at most 500 groups.')), false)
		assert.equal(isTooLargeAnswer(new Error('Network Error')), false)
		assert.equal(isTooLargeAnswer(undefined), false)
	})
})
