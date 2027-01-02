/*!
 * SPDX-FileCopyrightText: 2026 Nextcloud GmbH and Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

import axios from '@nextcloud/axios'
import { generateOcsUrl } from '@nextcloud/router'
import { filterParams } from './aggregateFilters.js'

export * from './aggregateFilters.js'
export { fetchColumns } from './listWidget.js'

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
