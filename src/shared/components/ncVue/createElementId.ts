/**
 * SPDX-FileCopyrightText: 2025 Nextcloud GmbH and Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

declare global {
	interface Window {
		_nc_vue_element_id?: number
	}
}

window._nc_vue_element_id = window._nc_vue_element_id ?? 0

/**
 * The next element id for use in HTML and CSS, unique on the page.
 */
export function createElementId(): string {
	return `nc-vue-${window._nc_vue_element_id!++}`
}
