/*!
 * SPDX-FileCopyrightText: 2026 Nextcloud GmbH and Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

/**
 * The page type of the optional features and roadmap page.
 */
export const PAGE_TYPE_ROADMAP = 'roadmap'

/**
 * The statuses a roadmap item can have, in the order the page lists them.
 */
export const ROADMAP_STATUSES = Object.freeze(['inProgress', 'planned', 'done'])

/**
 * The features and the roadmap items a page declares in its settings.
 *
 * Anything that is not a list, or an entry without a title, is left out, so a
 * half-filled settings object still shows a page.
 *
 * @param {object} page the page, with optional `settings.features` and `settings.roadmap` lists
 * @return {{features: object[], roadmap: object[]}} the cleaned lists
 */
export function roadmapContent(page) {
	const settings = page?.settings && !Array.isArray(page.settings) ? page.settings : {}
	const clean = (list) => (Array.isArray(list) ? list : [])
		.filter(entry => entry && typeof entry.title === 'string' && entry.title.trim() !== '')
		.map((entry, index) => ({
			id: entry.id ?? index,
			title: entry.title.trim(),
			description: typeof entry.description === 'string' ? entry.description : '',
			status: ROADMAP_STATUSES.includes(entry.status) ? entry.status : 'planned',
		}))

	return {
		features: clean(settings.features),
		roadmap: clean(settings.roadmap),
	}
}

/**
 * Group roadmap items by status, in the order of ROADMAP_STATUSES.
 *
 * @param {object[]} items the cleaned roadmap items
 * @return {{status: string, items: object[]}[]} one group per status that has items
 */
export function groupByStatus(items = []) {
	return ROADMAP_STATUSES
		.map(status => ({ status, items: items.filter(item => item.status === status) }))
		.filter(group => group.items.length > 0)
}
