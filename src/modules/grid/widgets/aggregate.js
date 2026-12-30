/*!
 * SPDX-FileCopyrightText: 2026 Nextcloud GmbH and Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

import axios from '@nextcloud/axios'
import { generateOcsUrl } from '@nextcloud/router'

/**
 * Turns the filter setting of a widget into the filter parameter of the rows listing. Every
 * filter applies: a field and operator given twice, as a widget's own filter and the page
 * filter on the same column, become a list of values that must each match.
 *
 * @param {Array<{field: string, operator: string, value: string}>} filters the widget's filters
 * @return {object} filter[field][operator]=value, or filter[field][operator][]=value
 */
export function filterParam(filters) {
	const param = {}
	for (const filter of filters ?? []) {
		const operator = filter.operator || 'is-equal'
		const conditions = param[filter.field] ?? {}
		const kept = conditions[operator]
		const value = kept === undefined || kept === filter.value
			? filter.value
			: [...new Set([...(Array.isArray(kept) ? kept : [kept]), filter.value])]
		param[filter.field] = { ...conditions, [operator]: value }
	}
	return param
}

/**
 * The filter parameters of a widget's request. Its own filter is groups of conditions, as a
 * view stores them, sent as filterGroups; the page filter and the bounds of a period are added
 * as filter parameters, which every group has to pass as well. A widget saved before filter
 * groups still holds a flat list, which is sent as filter parameters.
 *
 * @param {{filter: Array, pageFilters: Array}} settings the widget's settings, with the page filter it follows
 * @param {Array} extraFilters filters added to the widget's own, as for a period
 * @return {{filter?: object, filterGroups?: string}} the parameters
 */
export function filterParams(settings, extraFilters = []) {
	const own = settings.filter ?? []
	const isFlat = own.length > 0 && !Array.isArray(own[0])
	const params = {}
	const filter = filterParam([...(isFlat ? own : []), ...(settings.pageFilters ?? []), ...extraFilters])
	if (Object.keys(filter).length > 0) {
		params.filter = filter
	}
	const groups = isFlat ? [] : own.filter(group => Array.isArray(group) && group.length > 0)
	if (groups.length > 0) {
		params.filterGroups = JSON.stringify(groups)
	}
	return params
}

/**
 * One number over the rows of a table or view the viewer may read.
 *
 * @param {{type: string, id: number}} target the table or view
 * @param {{aggregate: string, field: string, filter: Array, pageFilters: Array}} settings what to compute, with the filter groups and the page filter
 * @param {Array} extraFilters filters added to the widget's own, as for a period
 * @return {Promise<{value: number|null, format: object|null}>} the value, with the number format of its column
 */
export async function fetchAggregate(target, settings, extraFilters = []) {
	const collection = target.type === 'view' ? 'views' : 'tables'
	const params = { aggregate: settings.aggregate || 'count' }
	if (settings.field) {
		params.field = settings.field
	}
	Object.assign(params, filterParams(settings, extraFilters))
	const response = await axios.get(generateOcsUrl('/apps/tables/api/2/' + collection + '/' + target.id + '/aggregate'), { params })
	const data = response.data.ocs.data
	return { value: data.value, format: data.format ?? null }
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
	Object.assign(params, filterParams(settings))
	const response = await axios.get(generateOcsUrl('/apps/tables/api/2/' + collection + '/' + target.id + '/aggregate'), { params })
	return response.data.ocs.data.groups
}

/**
 * The settings a widget computes with: its own, plus the page filter when it follows it.
 *
 * @param {object} settings the widget's settings
 * @param {{filters: Array}|null} pageFilter the page filter state
 * @return {object} settings with the page filter's conditions as pageFilters
 */
export function withPageFilter(settings, pageFilter) {
	if (settings.pageFilter !== 'follow' || !pageFilter?.filters?.length) {
		return settings
	}
	return { ...settings, pageFilters: resolvePeriodTokens(pageFilter.filters) }
}

/**
 * Whether a widget waits for the page filter: it follows it, and the page filter widget has
 * not read the kept filter yet.
 *
 * @param {object} settings the widget's settings
 * @param {{ready: boolean}|null} pageFilter the page filter state
 * @return {boolean} true while the widget should not ask the server
 */
export function awaitsPageFilter(settings, pageFilter) {
	return settings.pageFilter === 'follow' && pageFilter?.ready === false
}

/** The periods a page filter offers for a date column, relative to today. */
export const PERIOD_PRESETS = ['week', 'month', 'quarter']

const PERIOD_START = '@period-start:'
const PERIOD_END = '@period-end:'

/**
 * The filters for one date column of a page filter. A preset is kept as a token, so that
 * "this month" still means the current month when the viewer comes back next month; a custom
 * range is kept as dates. The end of a range is exclusive, so a date and time on the last day
 * still counts.
 *
 * @param {string} field the column's technical name
 * @param {{preset: string, from: string, to: string}} period a preset, or 'custom' with YYYY-MM-DD dates
 * @return {Array<{field: string, operator: string, value: string}>} zero, one or two filters
 */
export function periodFilters(field, period) {
	if (PERIOD_PRESETS.includes(period?.preset)) {
		return [
			{ field, operator: 'is-greater-than-or-equal', value: PERIOD_START + period.preset },
			{ field, operator: 'is-lower-than', value: PERIOD_END + period.preset },
		]
	}
	if (period?.preset !== 'custom') {
		return []
	}
	const filters = []
	if (period.from) {
		filters.push({ field, operator: 'is-greater-than-or-equal', value: period.from })
	}
	if (period.to) {
		const next = new Date(period.to + 'T00:00:00Z')
		next.setUTCDate(next.getUTCDate() + 1)
		filters.push({ field, operator: 'is-lower-than', value: next.toISOString().slice(0, 10) })
	}
	return filters
}

/**
 * Reads the period of one date column back from kept filters, the reverse of periodFilters.
 *
 * @param {Array} filters the kept filters
 * @param {string} field the column's technical name
 * @return {{preset: string, from: string, to: string}} 'any' when the column is not filtered
 */
export function periodOf(filters, field) {
	const own = (filters ?? []).filter(filter => filter.field === field)
	const from = own.find(filter => filter.operator === 'is-greater-than-or-equal')?.value ?? ''
	const until = own.find(filter => filter.operator === 'is-lower-than')?.value ?? ''
	if (from.startsWith(PERIOD_START)) {
		return { preset: from.slice(PERIOD_START.length), from: '', to: '' }
	}
	if (!from && !until) {
		return { preset: 'any', from: '', to: '' }
	}
	let to = ''
	if (until) {
		const last = new Date(until + 'T00:00:00Z')
		last.setUTCDate(last.getUTCDate() - 1)
		to = last.toISOString().slice(0, 10)
	}
	return { preset: 'custom', from, to }
}

/**
 * Replaces the period tokens of kept filters with the dates they stand for today.
 *
 * @param {Array} filters the kept filters
 * @param {Date} now today
 * @return {Array} the filters as the rows listing takes them
 */
export function resolvePeriodTokens(filters, now = new Date()) {
	return filters.map(filter => {
		const value = String(filter.value)
		const isStart = value.startsWith(PERIOD_START)
		if (!isStart && !value.startsWith(PERIOD_END)) {
			return filter
		}
		const bounds = periodBounds(value.slice((isStart ? PERIOD_START : PERIOD_END).length), now)
		return { ...filter, value: isStart ? bounds.currentStart : bounds.nextStart }
	})
}

/**
 * @param {number} contextId the application
 * @param {number} pageId the page
 * @return {Promise<Array>} the filter the user kept for the page
 */
export async function fetchPageFilter(contextId, pageId) {
	const response = await axios.get(generateOcsUrl('/apps/tables/api/2/applications/' + contextId + '/pages/' + pageId + '/filter'))
	return response.data.ocs.data
}

/**
 * @param {number} contextId the application
 * @param {number} pageId the page
 * @param {Array} filters the filter to keep, an empty list forgets it
 * @return {Promise<Array>} the filter as kept
 */
export async function savePageFilter(contextId, pageId, filters) {
	const response = await axios.put(generateOcsUrl('/apps/tables/api/2/applications/' + contextId + '/pages/' + pageId + '/filter'), { filters })
	return response.data.ocs.data
}

export { fetchColumns } from './listWidget.js'

/**
 * The fields a page filter offers: the columns every followed source has under the same
 * technical name, narrowed to the names asked for when there are any. A selection offers its
 * options only when every source has the same options, because a filter compares option ids.
 *
 * @param {Array<Array>} columnLists the columns of each followed table or view
 * @param {Array<string>} names technical names or column ids from the widget settings, empty for all shared columns
 * @return {Array<{field: string, title: string, options: Array<{id: number, label: string}>|null, operator: string, isDate: boolean}>} the fields
 */
export function sharedFilterFields(columnLists, names = []) {
	if (columnLists.length === 0) {
		return names.map(field => ({ field, title: field, options: null, operator: 'is-equal', isDate: false }))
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
		const isDate = column.type === 'datetime' && column.subtype !== 'time'
		const isSelection = column.type === 'selection' && column.subtype !== 'check'
		const optionKey = item => JSON.stringify((item.selectionOptions ?? []).map(option => [option.id, option.label]))
		const sameOptions = isSelection && matches.every(match => optionKey(match) === optionKey(column))
		fields.push({
			field: column.technicalName || name,
			title: column.title || column.technicalName,
			options: sameOptions ? (column.selectionOptions ?? []).map(option => ({ id: option.id, label: option.label })) : null,
			operator: isSelection && column.subtype === 'multi' ? 'contains-item' : 'is-equal',
			isDate,
		})
	}
	return fields
}
