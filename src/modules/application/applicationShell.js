/*!
 * SPDX-FileCopyrightText: 2026 Nextcloud GmbH and Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

import { isWebAddress } from '../grid/linkTarget.js'

/**
 * The phases an application goes through before its pages show, in order.
 */
export const SHELL_PHASES = Object.freeze(['loading', 'notFound', 'missingApps', 'setup', 'shell'])

/**
 * Pick the phase the application shell shows.
 *
 * @param {object} state what is known about the application
 * @param {boolean} state.loading the application is still being fetched
 * @param {object|null} state.application the application, null when the user cannot read it
 * @param {string[]} state.enabledApps ids of the apps enabled on the instance
 * @param {boolean} state.setupDone the declared setup steps were finished
 * @return {string} one of SHELL_PHASES
 */
export function shellPhase({ loading, application, enabledApps = [], setupDone = false }) {
	if (loading) {
		return 'loading'
	}
	if (!application) {
		return 'notFound'
	}
	if (missingApps(application, enabledApps).length > 0) {
		return 'missingApps'
	}
	if (setupSteps(application).length > 0 && !setupDone) {
		return 'setup'
	}
	return 'shell'
}

/**
 * The apps an application needs that are not enabled.
 *
 * @param {object} application the application, with an optional `requiredApps` list of app ids
 * @param {string[]} enabledApps ids of the apps enabled on the instance
 * @return {string[]} the missing app ids, in the order the application declares them
 */
export function missingApps(application, enabledApps = []) {
	const required = Array.isArray(application?.requiredApps) ? application.requiredApps : []
	return required.filter(appId => !enabledApps.includes(appId))
}

/**
 * The setup steps an application declares.
 *
 * @param {object} application the application, with an optional `setupSteps` list
 * @return {object[]} the steps, empty when none are declared
 */
export function setupSteps(application) {
	return Array.isArray(application?.setupSteps) ? application.setupSteps : []
}

/**
 * Turn the flat menu of an application into its two levels.
 *
 * The menu listing is already ordered at both levels; this keeps that order.
 * An item whose parent is not a top-level item of the same menu is shown at
 * the top level, so nothing the user may open disappears.
 *
 * @param {object[]} items the menu items as the menu listing returns them
 * @return {object[]} top-level items, each with a `children` array
 */
export function menuTree(items = []) {
	const topLevel = items.filter(item => item.parentId === null || item.parentId === undefined)
	const topIds = new Set(topLevel.map(item => item.id))
	const orphans = items.filter(item => item.parentId !== null && item.parentId !== undefined && !topIds.has(item.parentId))
	const placed = new Set(orphans.map(item => item.id))

	return items
		.filter(item => topIds.has(item.id) || placed.has(item.id))
		.map(item => ({
			...item,
			children: topIds.has(item.id)
				? items.filter(child => child.parentId === item.id).map(child => ({ ...child, children: [] }))
				: [],
		}))
}

/**
 * Where a menu item leads. A table or view opens inside the application, in place of a page.
 *
 * @param {object} item a menu item
 * @param {number} contextId the id of the application
 * @return {{to: object}|{href: string}|null} a router location, a web address, or null for a group
 *   and for a stored address that is not an http or https one
 */
export function menuItemLocation(item, contextId) {
	const target = item?.target
	if (!target) {
		return null
	}
	if (target.pageId !== undefined && target.pageId !== null) {
		return { to: { name: 'contextPage', params: { contextId: String(contextId), pageId: String(target.pageId) } } }
	}
	if (target.url) {
		return isWebAddress(target.url) ? { href: target.url } : null
	}
	if (target.nodeRelId !== undefined && target.nodeRelId !== null) {
		return { to: { name: 'context', params: { contextId: String(contextId) }, query: { node: String(target.nodeRelId) } } }
	}
	return null
}

/**
 * The type of a page, whichever spelling the API used.
 *
 * @param {object} page a page of an application
 * @return {string} the page type, empty when the page has none
 */
export function pageTypeOf(page) {
	return page?.pageType ?? page?.page_type ?? ''
}

/**
 * The table or view whose rows a menu item counts, from the nodes of its application.
 * A menu item counts rows only when it leads to a table or view of the application.
 *
 * @param {object} item a menu item
 * @param {object} nodes the nodes of the application, keyed by relation id
 * @return {{collection: string, id: number}|null} the rows listing to count, or null
 */
export function countTarget(item, nodes = {}) {
	const relId = item?.target?.nodeRelId
	if (relId === undefined || relId === null) {
		return null
	}
	const node = nodes?.[relId] ?? Object.values(nodes ?? {}).find((candidate) => Number(candidate?.id) === Number(relId))
	if (!node) {
		return null
	}
	const nodeType = parseInt(node.node_type ?? node.nodeType)
	const collection = nodeType === 0 ? 'tables' : (nodeType === 1 ? 'views' : null)
	if (collection === null) {
		return null
	}
	return { collection, id: Number(node.node_id ?? node.nodeId) }
}
