/*!
 * SPDX-FileCopyrightText: 2027 Nextcloud GmbH and Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

import { periodBounds } from './aggregateFilters.js'

/**
 * The numbers a stat widget asks for, each as the settings and extra filters of one aggregate
 * request: one per stat of a stats block, the current and the earlier period of a delta, and
 * one number otherwise.
 *
 * @param {string} type stat, delta, gauge or statsblock
 * @param {object} settings the widget's own settings
 * @param {object} effectiveSettings the settings with the page filter it follows
 * @param {Date} now today
 * @return {Array<{settings: object, extraFilters: Array}>} the requests, in the order of the values
 */
export function statRequests(type, settings, effectiveSettings, now = new Date()) {
	if (type === 'statsblock') {
		return (settings.stats ?? []).map(stat => ({
			settings: { ...stat, filter: effectiveSettings.filter, pageFilters: effectiveSettings.pageFilters },
			extraFilters: [],
		}))
	}
	if (type === 'delta') {
		const bounds = periodBounds(settings.period, now)
		const field = settings.dateField || 'createdAt'
		const between = (from, until) => [
			{ field, operator: 'is-greater-than-or-equal', value: from },
			{ field, operator: 'is-lower-than', value: until },
		]
		return [
			{ settings: effectiveSettings, extraFilters: between(bounds.currentStart, bounds.nextStart) },
			{ settings: effectiveSettings, extraFilters: between(bounds.previousStart, bounds.currentStart) },
		]
	}
	return [{ settings: effectiveSettings, extraFilters: [] }]
}

/**
 * How far a value is towards the target of a gauge, as a whole percentage from 0 to 100.
 *
 * @param {number|null} value the computed value
 * @param {number|string} target the gauge's target
 * @return {number} 0 without a positive target
 */
export function gaugePercent(value, target) {
	const goal = Number(target)
	return goal > 0 ? Math.max(0, Math.min(100, Math.round(100 * (value ?? 0) / goal))) : 0
}

/**
 * The change of a delta widget from the earlier period to the current one.
 *
 * @param {number|null} current the value of the current period
 * @param {number|null|undefined} previous the value of the earlier period
 * @return {number|null} null when either value is missing
 */
export function deltaChange(current, previous) {
	if (current === null || current === undefined || previous === null || previous === undefined) {
		return null
	}
	return current - previous
}
