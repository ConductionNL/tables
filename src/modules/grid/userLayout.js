/*!
 * SPDX-FileCopyrightText: 2026 Nextcloud GmbH and Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

/**
 * The key under which an application's preferences keep the user layouts of its pages.
 */
export const LAYOUTS_PREFERENCE = 'pageLayouts'

const POSITION_FIELDS = ['gridX', 'gridY', 'gridWidth', 'gridHeight']

/**
 * Whether a stored position has every field as a non-negative whole number.
 *
 * @param {object} position a stored position
 * @return {boolean} true when it can be applied
 */
function isPosition(position) {
	return POSITION_FIELDS.every(field => Number.isInteger(position?.[field]) && position[field] >= 0)
}

/**
 * The layout a user sees: the builder's layout with the user's own positions and hidden
 * widgets applied. A widget the user layout names but the page no longer has is skipped;
 * a widget the user layout does not name keeps the builder's position.
 *
 * @param {Array} builderLayout layout items of the page, as pageToGrid returns them
 * @param {{positions?: object, hidden?: string[]}|null} userLayout the user's layout of the page
 * @return {{layout: Array, hidden: string[]}} the layout to show and the hidden widget ids
 */
export function applyUserLayout(builderLayout, userLayout) {
	const positions = userLayout?.positions ?? {}
	const pageWidgets = new Set(builderLayout.map(item => item.widgetId))
	const hidden = (Array.isArray(userLayout?.hidden) ? userLayout.hidden : []).filter(id => pageWidgets.has(id))

	return {
		layout: builderLayout
			.filter(item => !hidden.includes(item.widgetId))
			.map(item => {
				const position = positions[item.widgetId]
				return isPosition(position) ? { ...item, ...pick(position) } : item
			}),
		hidden,
	}
}

/**
 * The user layout to store: only the positions that differ from the builder's, and the
 * hidden widgets. Null when the user's view equals the builder's, so nothing is stored.
 *
 * @param {Array} builderLayout layout items of the page
 * @param {Array} shownLayout the layout the user arranged, without hidden widgets
 * @param {string[]} hidden ids of the widgets the user hid
 * @return {{positions: object, hidden: string[]}|null} the user layout
 */
export function userLayoutFrom(builderLayout, shownLayout, hidden = []) {
	const builder = Object.fromEntries(builderLayout.map(item => [item.widgetId, item]))
	const positions = {}
	for (const item of shownLayout) {
		const original = builder[item.widgetId]
		if (original && POSITION_FIELDS.some(field => original[field] !== item[field])) {
			positions[item.widgetId] = pick(item)
		}
	}
	const hiddenOnPage = hidden.filter(id => builder[id])
	if (Object.keys(positions).length === 0 && hiddenOnPage.length === 0) {
		return null
	}
	return { positions, hidden: hiddenOnPage }
}

/**
 * The application's preferences with one page's user layout set, or removed for null.
 * The other preferences and the layouts of other pages stay as they are.
 *
 * @param {object} preferences the application's preferences of the user
 * @param {number} pageId id of the page
 * @param {object|null} userLayout the page's user layout
 * @return {object} the preferences to store
 */
export function withPageLayout(preferences, pageId, userLayout) {
	const current = preferences && !Array.isArray(preferences) ? preferences : {}
	const layouts = { ...(current[LAYOUTS_PREFERENCE] ?? {}) }
	if (userLayout) {
		layouts[String(pageId)] = userLayout
	} else {
		delete layouts[String(pageId)]
	}
	const next = { ...current, [LAYOUTS_PREFERENCE]: layouts }
	if (Object.keys(layouts).length === 0) {
		delete next[LAYOUTS_PREFERENCE]
	}
	return next
}

/**
 * The user layout of one page in the application's preferences.
 *
 * @param {object} preferences the application's preferences of the user
 * @param {number} pageId id of the page
 * @return {object|null} the user layout, null when the user has none
 */
export function pageLayoutOf(preferences, pageId) {
	return preferences?.[LAYOUTS_PREFERENCE]?.[String(pageId)] ?? null
}

/**
 * @param {object} position an object with the position fields
 * @return {object} only the position fields
 */
function pick(position) {
	return Object.fromEntries(POSITION_FIELDS.map(field => [field, position[field]]))
}

/**
 * The preferences object of an application from the API answer, which carries it as
 * `preferences` next to the `contextId`. An empty object comes back as an empty list.
 *
 * @param {object|Array|null} data the `ocs.data` of a preferences response
 * @return {object} the preferences, an empty object when there are none
 */
export function preferencesFrom(data) {
	const value = data && !Array.isArray(data) && typeof data === 'object' && 'contextId' in data ? data.preferences : data
	return value && !Array.isArray(value) && typeof value === 'object' ? value : {}
}
