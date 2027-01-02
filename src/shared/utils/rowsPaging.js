/*!
 * SPDX-FileCopyrightText: 2026 Nextcloud GmbH and Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

import { loadState } from '@nextcloud/initial-state'

export const ROWS_PAGING_THRESHOLD_DEFAULT = 2000

/**
 * The admin's row count above which the table view reads one page at a time; 0 turns paging off.
 *
 * @return {number} The threshold
 */
export function rowsPagingThreshold() {
	return Number(loadState('tables', 'rowsPagingThreshold', ROWS_PAGING_THRESHOLD_DEFAULT))
}

/**
 * Whether a table or view has more rows than the threshold and so pages on the server.
 *
 * @param {object|null} element The table or view, with its rowsCount
 * @param {number} threshold The threshold, 0 for never
 * @return {boolean} True when the view should read one page at a time
 */
export function pagesOnServer(element, threshold) {
	if (!element || threshold <= 0) {
		return false
	}
	return (element.rowsCount ?? 0) > threshold
}

/**
 * Scrolls the nearest scrollable ancestor of an element, and the window, back to the top.
 * A new page of rows replaces the old one in place, so without this the page is shown scrolled to its end.
 *
 * @param {Element|null} element The element whose ancestors are scrolled
 */
export function scrollToTop(element) {
	let node = element?.parentElement ?? null
	while (node) {
		if (node.scrollTop > 0) {
			node.scrollTop = 0
		}
		node = node.parentElement
	}
	if (typeof window !== 'undefined' && window.scrollY > 0) {
		window.scrollTo(0, 0)
	}
}
