/**
 * SPDX-FileCopyrightText: 2026 Nextcloud GmbH and Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
import axios from '@nextcloud/axios'
import { generateOcsUrl, generateUrl } from '@nextcloud/router'

/**
 * Turns the filter setting of a widget into the filter parameter of the rows listing.
 *
 * @param {Array<{field: string, operator: string, value: string}>} filters the widget's filters
 * @return {object} filter[field][operator]=value
 */
export function filterParam(filters) {
	const param = {}
	for (const filter of filters ?? []) {
		param[filter.field] = { ...(param[filter.field] ?? {}), [filter.operator || 'is-equal']: filter.value }
	}
	return param
}

/**
 * One number over the rows of a table or view the viewer may read.
 *
 * @param {{type: string, id: number}} target the table or view
 * @param {{aggregate: string, field: string, filter: Array}} settings what to compute
 * @param {Array} extraFilters filters added to the widget's own, as for a period
 * @return {Promise<number|null>} the value
 */
export async function fetchAggregate(target, settings, extraFilters = []) {
	const collection = target.type === 'view' ? 'views' : 'tables'
	const params = { aggregate: settings.aggregate || 'count' }
	if (settings.field) {
		params.field = settings.field
	}
	const filter = filterParam([...(settings.filter ?? []), ...extraFilters])
	if (Object.keys(filter).length > 0) {
		params.filter = filter
	}
	const response = await axios.get(generateOcsUrl('/apps/tables/api/2/' + collection + '/' + target.id + '/aggregate'), { params })
	return response.data.ocs.data.value
}

/**
 * The start of the current and of the earlier period, and the end of the current one, as dates.
 *
 * @param {string} period week, month or quarter
 * @param {Date} now today
 * @return {{previousStart: string, currentStart: string, nextStart: string}} YYYY-MM-DD dates
 */
export function periodBounds(period, now = new Date()) {
	const date = (y, m, d) => new Date(Date.UTC(y, m, d)).toISOString().slice(0, 10)
	const y = now.getUTCFullYear()
	const m = now.getUTCMonth()
	if (period === 'week') {
		// weeks start on Monday
		const day = (now.getUTCDay() + 6) % 7
		const d = now.getUTCDate() - day
		return { previousStart: date(y, m, d - 7), currentStart: date(y, m, d), nextStart: date(y, m, d + 7) }
	}
	const length = period === 'quarter' ? 3 : 1
	const start = m - (m % length)
	return { previousStart: date(y, start - length, 1), currentStart: date(y, start, 1), nextStart: date(y, start + length, 1) }
}

/**
 * The value per group of rows of a table or view the viewer may read.
 *
 * @param {{type: string, id: number}} target the table or view
 * @param {{aggregate: string, field: string, filter: Array}} settings what to compute
 * @param {string[]} groupBy one or two fields to group by
 * @param {string|null} bucket day, week, month or year for the dates of the first field
 * @return {Promise<Array<{keys: Array<string|null>, labels: Array<string|null>, value: number|null}>>} the groups
 */
export async function fetchGrouped(target, settings, groupBy, bucket = null) {
	const collection = target.type === 'view' ? 'views' : 'tables'
	const params = { aggregate: settings.aggregate || 'count', groupBy: groupBy.join(',') }
	if (settings.field) {
		params.field = settings.field
	}
	if (bucket) {
		params.bucket = bucket
	}
	const filter = filterParam(settings.filter ?? [])
	if (Object.keys(filter).length > 0) {
		params.filter = filter
	}
	const response = await axios.get(generateOcsUrl('/apps/tables/api/2/' + collection + '/' + target.id + '/aggregate'), { params })
	return response.data.ocs.data.groups
}

/**
 * The settings a widget computes with: its own, plus the page filter when it follows it.
 *
 * @param {object} settings the widget's settings
 * @param {{filters: Array}|null} pageFilter the page filter state
 * @return {object} settings with the filters combined
 */
export function withPageFilter(settings, pageFilter) {
	if (settings.pageFilter !== 'follow' || !pageFilter?.filters?.length) {
		return settings
	}
	return { ...settings, filter: [...(settings.filter ?? []), ...pageFilter.filters] }
}

/**
 * @param {number} contextId the application
 * @param {number} pageId the page
 * @return {Promise<Array>} the filter the user kept for the page
 */
export async function fetchPageFilter(contextId, pageId) {
	const response = await axios.get(generateOcsUrl('/apps/tables/api/2/contexts/' + contextId + '/pages/' + pageId + '/filter'))
	return response.data.ocs.data
}

/**
 * @param {number} contextId the application
 * @param {number} pageId the page
 * @param {Array} filters the filter to keep, an empty list forgets it
 * @return {Promise<Array>} the filter as kept
 */
export async function savePageFilter(contextId, pageId, filters) {
	const response = await axios.put(generateOcsUrl('/apps/tables/api/2/contexts/' + contextId + '/pages/' + pageId + '/filter'), { filters })
	return response.data.ocs.data
}

/**
 * @param {{type: string, id: number}} target the table or view
 * @return {Promise<Array>} the columns of the table or view the viewer may read
 */
export async function fetchColumns(target) {
	const collection = target.type === 'view' ? 'views' : 'tables'
	const response = await axios.get(generateUrl('/apps/tables/api/1/' + collection + '/' + target.id + '/columns'))
	return response.data
}

/**
 * The fields a page filter offers: the columns every followed source has under the same
 * technical name, narrowed to the names asked for when there are any. A selection offers its
 * options only when every source has the same options, because a filter compares option ids.
 *
 * @param {Array<Array>} columnLists the columns of each followed table or view
 * @param {Array<string>} names technical names or column ids from the widget settings, empty for all shared columns
 * @return {Array<{field: string, title: string, options: Array<{id: number, label: string}>|null, operator: string}>} the fields
 */
export function sharedFilterFields(columnLists, names = []) {
	if (columnLists.length === 0) {
		return names.map(field => ({ field, title: field, options: null, operator: 'is-equal' }))
	}
	const [first, ...others] = columnLists
	const candidates = names.length > 0
		? names.map(name => ({ name, column: first.find(column => column.technicalName === name || String(column.id) === name) })).filter(candidate => candidate.column)
		: first.filter(column => column.technicalName).map(column => ({ name: column.technicalName, column }))
	const fields = []
	for (const { name, column } of candidates) {
		const matches = others.map(columns => columns.find(other => other.technicalName === column.technicalName))
		if (matches.some(match => !match || match.type !== column.type)) {
			continue
		}
		const isSelection = column.type === 'selection' && column.subtype !== 'check'
		const optionKey = item => JSON.stringify((item.selectionOptions ?? []).map(option => [option.id, option.label]))
		const sameOptions = isSelection && matches.every(match => optionKey(match) === optionKey(column))
		fields.push({
			field: column.technicalName || name,
			title: column.title || column.technicalName,
			options: sameOptions ? (column.selectionOptions ?? []).map(option => ({ id: option.id, label: option.label })) : null,
			operator: isSelection && column.subtype === 'multi' ? 'contains-item' : 'is-equal',
		})
	}
	return fields
}
