/*!
 * SPDX-FileCopyrightText: 2026 Nextcloud GmbH and Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

import { translate as t } from '@nextcloud/l10n'

/**
 * What a manager sees on a link whose page, table or view is gone.
 *
 * @return {string} the text
 */
export function brokenLinkText() {
	return t('tables', 'What this link opened is gone. Choose what it opens now.')
}

/**
 * Whether a stored address is an http or https address, the only kind a link may open.
 *
 * @param {unknown} value the stored address
 * @return {boolean} true for an http or https address
 */
export function isWebAddress(value) {
	if (typeof value !== 'string') {
		return false
	}
	try {
		return ['http:', 'https:'].includes(new URL(value).protocol)
	} catch {
		return false
	}
}

/**
 * Where a link setting leads the viewer: a route inside the application, a web address,
 * or nothing when the link is broken, its page is not in the application or its table or
 * view is not one the viewer has.
 *
 * @param {{kind?: string, target?: string, broken?: boolean}|undefined} link the link setting
 * @param {object} where what the viewer has
 * @param {Array<{id: number}>} where.tables the viewer's tables
 * @param {Array<{id: number}>} where.views the viewer's views
 * @param {object|undefined} where.context the application the page belongs to
 * @param {number} where.contextId its id
 * @return {{to: string}|{href: string}|null} the route or address
 */
export function resolveLinkTarget(link, { tables, views, context, contextId }) {
	const { kind, target, broken } = link ?? {}
	if (broken) {
		return null
	}
	if (kind === 'url') {
		return isWebAddress(target) ? { href: new URL(target).href } : null
	}
	if (kind === 'table' || kind === 'view') {
		const list = kind === 'table' ? tables : views
		return list.some(node => String(node.id) === String(target)) ? { to: '/' + kind + '/' + target } : null
	}
	if (kind === 'page') {
		const page = Object.values(context?.pages ?? {}).find(p => p.slug === target)
		return page ? { to: '/application/' + contextId + '/page/' + page.id } : null
	}
	return null
}
