/*!
 * SPDX-FileCopyrightText: 2026 Nextcloud GmbH and Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

import axios from '@nextcloud/axios'
import { generateOcsUrl } from '@nextcloud/router'

/**
 * The number of rows of a table or view that match a filter, read as one api/2 rows listing call.
 *
 * @param {{type: 'table'|'view', id: number}} source The table or view
 * @param {object|null} [filter] The listing's filter parameter, `{field: {operator: value}}`
 * @return {Promise<number>} The total of matching rows
 */
export async function count(source, filter = null) {
	const collection = source.type === 'view' ? 'views' : 'tables'
	const params = { page: 1, limit: 1 }
	if (filter) {
		params.filter = filter
	}
	const res = await axios.get(generateOcsUrl(`/apps/tables/api/2/${collection}/${source.id}/rows`), { params })
	return res.data.ocs.data.total ?? 0
}

/**
 * Reads a dot path from a record.
 *
 * @param {object} record The record
 * @param {string} path A dot path such as `owner.id`
 * @return {unknown} The value, undefined when a step is missing
 */
function readPath(record, path) {
	return String(path).split('.').reduce((value, key) => (value === null || value === undefined ? undefined : value[key]), record)
}

/**
 * Compares a value with the condition's value.
 *
 * @param {unknown} actual The value read
 * @param {string} op eq, neq, gt, gte, lt, lte, in, notIn, empty or notEmpty
 * @param {unknown} expected The condition's value
 * @return {boolean} Whether the comparison holds
 */
export function compare(actual, op = 'eq', expected = undefined) {
	switch (op) {
	case 'eq': return actual === expected
	case 'neq': return actual !== expected
	case 'gt': return Number(actual) > Number(expected)
	case 'gte': return Number(actual) >= Number(expected)
	case 'lt': return Number(actual) < Number(expected)
	case 'lte': return Number(actual) <= Number(expected)
	case 'in': return Array.isArray(expected) && expected.includes(actual)
	case 'notIn': return Array.isArray(expected) && !expected.includes(actual)
	case 'empty': return actual === null || actual === undefined || actual === '' || (Array.isArray(actual) && actual.length === 0)
	case 'notEmpty': return !compare(actual, 'empty')
	default: return false
	}
}

/**
 * The preconditions every mode shares: an installed app and the reader's groups.
 *
 * @param {object} condition The condition
 * @param {{installedApps?: Array<string>, readerGroups?: Array<string>|null}} context What the page knows about the reader
 * @return {boolean} False when a precondition does not hold or is not known yet
 */
function preconditionsHold(condition, context) {
	if (condition.appInstalled && !(context.installedApps ?? []).includes(condition.appInstalled)) {
		return false
	}
	if (condition.readerGroups) {
		const groups = context.readerGroups
		if (!Array.isArray(groups) || !condition.readerGroups.some(group => groups.includes(group))) {
			return false
		}
	}
	return true
}

/**
 * Answers a condition from the caller's record only; a condition that needs the server reads false.
 * It hides an element for display and is never an authorization decision.
 *
 * @param {object|null|undefined} condition The condition, or all / any of several
 * @param {object} record The record the element belongs to
 * @param {object} [context] See preconditionsHold
 * @return {boolean} Whether the element shows
 */
export function evaluateVisibleWhenLocal(condition, record, context = {}) {
	if (!condition) {
		return true
	}
	if (Array.isArray(condition.all)) {
		return condition.all.every(part => evaluateVisibleWhenLocal(part, record, context))
	}
	if (Array.isArray(condition.any)) {
		return condition.any.some(part => evaluateVisibleWhenLocal(part, record, context))
	}
	if (!preconditionsHold(condition, context)) {
		return false
	}
	if (condition.source) {
		return false
	}
	if (condition.field === undefined) {
		return true
	}
	return compare(readPath(record ?? {}, condition.field), condition.op, condition.value)
}

/**
 * Answers a condition, with its remote branch as one count of a table or view.
 * An error or an unanswered count reads false, so the element stays hidden.
 *
 * @param {object|null|undefined} condition The condition; `source: {type, id, filter?}` compares the count
 * @param {object} record The record the element belongs to
 * @param {object} [context] See preconditionsHold, plus `count` to replace the request
 * @return {Promise<boolean>} Whether the element shows
 */
export async function evaluateVisibleWhen(condition, record, context = {}) {
	if (!condition) {
		return true
	}
	if (Array.isArray(condition.all)) {
		for (const part of condition.all) {
			if (!(await evaluateVisibleWhen(part, record, context))) {
				return false
			}
		}
		return true
	}
	if (Array.isArray(condition.any)) {
		for (const part of condition.any) {
			if (await evaluateVisibleWhen(part, record, context)) {
				return true
			}
		}
		return false
	}
	if (!condition.source) {
		return evaluateVisibleWhenLocal(condition, record, context)
	}
	if (!preconditionsHold(condition, context)) {
		return false
	}
	try {
		const total = await (context.count ?? count)(condition.source, condition.source.filter ?? null)
		return compare(total, condition.op ?? 'gt', condition.value ?? 0)
	} catch {
		return false
	}
}
