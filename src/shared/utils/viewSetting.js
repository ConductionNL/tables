/*!
 * SPDX-FileCopyrightText: 2026 Nextcloud GmbH and Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

import { CARD_LAYOUTS, LAYOUT_TABLE } from '../constants.ts'

/**
 * The layout to render with.
 *
 * A viewer may switch layout for themselves; that choice lives in the local view
 * setting and is never saved, so it falls back to the layout of the view itself.
 * A value this version does not know renders as a table rather than as nothing.
 *
 * @param {object|null} viewSetting the local view setting of a table or view
 * @param {string|null} savedLayout the layout the view is stored with
 * @return {string} one of the known layouts
 */
export function resolveLayout(viewSetting, savedLayout) {
	const layout = viewSetting?.layout ?? savedLayout

	return CARD_LAYOUTS.includes(layout) ? layout : LAYOUT_TABLE
}

/**
 * Whether the viewer has adjusted the view for themselves.
 *
 * These are the unsaved tweaks that "Reset local adjustments" clears, the layout a
 * viewer switched to included. The columns and quick filters a list page sets itself
 * are not the viewer's. Several components show a cue for this state, so they
 * all have to agree on what counts.
 *
 * @param {object|null} viewSetting the local view setting of a table or view
 * @return {boolean} true when anything is set
 */
export function hasLocalViewAdjustments(viewSetting) {
	if (!viewSetting) {
		return false
	}

	const pageHidden = viewSetting.pageHiddenColumns ?? []
	const hiddenByViewer = (viewSetting.hiddenColumns ?? []).some(id => !pageHidden.includes(id))
	return hiddenByViewer
		|| !!viewSetting.sorting
		|| (viewSetting.filter ?? []).some(filter => !filter.quick)
		|| !!viewSetting.layout
}

/**
 * The loaded columns a list page hides: those it does not list. When the page lists
 * none of the loaded columns, for example after its view dropped them, it shows them all.
 *
 * @param {Array<number>} loadedIds the ids of the loaded columns
 * @param {Array<number>} shownColumns the ids of the columns the page lists
 * @return {Array<number>} the ids to hide
 */
export function unlistedColumns(loadedIds, shownColumns) {
	if (!shownColumns?.some(id => loadedIds.includes(id))) {
		return []
	}
	return loadedIds.filter(id => !shownColumns.includes(id))
}

/**
 * The sort rules of a list page on columns that are loaded.
 *
 * @param {Array<{columnId: number, mode: string}>} sort the sort rules
 * @param {Array<number>} loadedIds the ids of the loaded columns
 * @return {Array<{columnId: number, mode: string}>} the rules that can sort
 */
export function sortOnLoadedColumns(sort, loadedIds) {
	return (sort ?? []).filter(rule => loadedIds.includes(rule.columnId))
}

/**
 * The view setting a table or view starts with: its rows in the sorting it is saved with.
 *
 * @param {object|null} element a table or view
 * @return {object} a new view setting
 */
export function presetViewSetting(element) {
	return element?.sort?.length ? { presetSorting: [...element.sort] } : {}
}

/**
 * The view setting with the quick filters of a list page applied.
 *
 * A quick filter keeps the rows whose cell in its column contains the typed text. The
 * filters a viewer set in the column menu stay; only earlier quick filters are replaced.
 * An empty or blank value filters nothing.
 *
 * @param {object|null} viewSetting the local view setting of a table or view
 * @param {object} values the typed text by column id
 * @param {object} operator the contains operator of the table filters
 * @return {object} the new view setting
 */
export function withQuickFilters(viewSetting, values, operator) {
	const kept = (viewSetting?.filter ?? []).filter(filter => !filter.quick)
	const quick = Object.entries(values ?? {})
		.filter(([, value]) => typeof value === 'string' && value.trim() !== '')
		.map(([columnId, value]) => ({ columnId: Number(columnId), operator, value: value.trim(), quick: true }))

	return { ...(viewSetting ?? {}), filter: [...kept, ...quick] }
}
