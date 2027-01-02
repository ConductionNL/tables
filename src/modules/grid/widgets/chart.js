/*!
 * SPDX-FileCopyrightText: 2027 Nextcloud GmbH and Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

/**
 * The bars of a chart from the groups of the aggregate answer: one row per value of the first
 * field, with one part per stack, the value of the second field, when the chart is stacked.
 * Groups that end up with the same labels add up.
 *
 * @param {Array<{keys: Array<string|null>, labels: Array<string|null>, value: number|null}>} groups the groups
 * @param {boolean} isStacked whether a second field splits each bar
 * @param {string} valueLabel the name of the single part of an unstacked bar
 * @param {string} emptyLabel the label of a group without a value
 * @return {{stacks: string[], rows: Array<{label: string, parts: Array<{label: string, value: number}>, total: number}>}} the stacks and the rows
 */
export function chartRows(groups, isStacked, valueLabel, emptyLabel) {
	const keyLabel = (group, position) => {
		const key = group.keys[position]
		return key === null || key === undefined ? emptyLabel : String(group.labels?.[position] ?? key)
	}
	const stacks = isStacked ? [...new Set(groups.map(group => keyLabel(group, 1)))] : [valueLabel]
	const rows = new Map()
	for (const group of groups) {
		const label = keyLabel(group, 0)
		if (!rows.has(label)) {
			rows.set(label, { label, parts: stacks.map(stack => ({ label: stack, value: 0 })), total: 0 })
		}
		const row = rows.get(label)
		const index = isStacked ? stacks.indexOf(keyLabel(group, 1)) : 0
		row.parts[index].value += group.value ?? 0
		row.total += group.value ?? 0
	}
	return { stacks, rows: [...rows.values()] }
}

/**
 * The outline of one pie slice on a circle of radius 1 around the origin.
 *
 * @param {number} start the start angle in radians
 * @param {number} end the end angle in radians
 * @param {number} share the slice's share of the whole, from 0 to 1
 * @return {string} the SVG path
 */
export function slicePath(start, end, share) {
	if (share >= 1) {
		return 'M 1 0 A 1 1 0 1 1 -1 0 A 1 1 0 1 1 1 0 Z'
	}
	const large = share > 0.5 ? 1 : 0
	return `M 0 0 L ${Math.cos(start)} ${Math.sin(start)} A 1 1 0 ${large} 1 ${Math.cos(end)} ${Math.sin(end)} Z`
}

/**
 * The slices of a pie, one per row with a positive total, from the top clockwise. A row of zero
 * or less has no slice. Each slice keeps the index of its row, so its colour and the legend
 * entry of that row match.
 *
 * @param {Array<{label: string, total: number}>} rows the rows of the chart
 * @return {Array<{label: string, value: number, path: string, index: number}>} the slices
 */
export function pieSlices(rows) {
	const total = rows.reduce((sum, row) => sum + Math.max(0, row.total), 0)
	if (total <= 0) {
		return []
	}
	let angle = -Math.PI / 2
	return rows.flatMap((row, index) => {
		if (row.total <= 0) {
			return []
		}
		const share = row.total / total
		const start = angle
		angle += share * 2 * Math.PI
		return [{ label: row.label, value: row.total, path: slicePath(start, angle, share), index }]
	})
}

/**
 * A value as a percentage of the largest total, from 0 to 100; a negative value is drawn as 0.
 *
 * @param {number} value the value
 * @param {number} maximum the largest total of the chart
 * @return {number} the percentage
 */
export function percentOf(value, maximum) {
	return maximum > 0 ? Math.max(0, 100 * value / maximum) : 0
}

/**
 * The points of a line through the totals of the rows, left to right over the width, with the
 * largest total at the top.
 *
 * @param {Array<{total: number}>} rows the rows of the chart
 * @param {number} width the width of the drawing
 * @param {number} height the height of the drawing
 * @return {Array<{x: number, y: number}>} the points
 */
export function linePoints(rows, width, height) {
	const maximum = Math.max(0, ...rows.map(row => row.total))
	const step = rows.length > 1 ? width / (rows.length - 1) : 0
	return rows.map((row, index) => ({
		x: rows.length > 1 ? index * step : width / 2,
		y: height - height * percentOf(row.total, maximum) / 100,
	}))
}

/**
 * Whether a failed read of the grouped values was refused for holding more rows or
 * groups than the server groups at once, rather than for another reason.
 *
 * @param {object|undefined} error the error of the failed request
 * @return {boolean}
 */
export function isTooLargeAnswer(error) {
	const message = error?.response?.data?.ocs?.data?.message
	return error?.response?.status === 400 && typeof message === 'string' && /\bat most \d+ (rows|groups)\b/.test(message)
}
