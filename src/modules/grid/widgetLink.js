/*!
 * SPDX-FileCopyrightText: 2026 Nextcloud GmbH and Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

// A browser reads a backslash as a slash and drops tabs and line breaks, so /\host would open another host
// eslint-disable-next-line no-control-regex
const UNSAFE = /[\\\s\u0000-\u001f\u007f]/
const WEB_ADDRESS = /^https?:\/\//i
const PATH = /^\/(?!\/)/

/**
 * A link a builder typed into a widget, as the server accepts it: an http or https
 * address, or a path on this server starting with a single slash. Checked again here
 * so a stored value can never run script or lead to another host unseen.
 *
 * @param {unknown} value the stored link
 * @return {{url: string, external: boolean}|null} null when the value is no safe link
 */
export function widgetLink(value) {
	const url = String(value ?? '').trim()
	if (url === '' || UNSAFE.test(url)) {
		return null
	}
	if (WEB_ADDRESS.test(url)) {
		return { url, external: true }
	}
	return PATH.test(url) ? { url, external: false } : null
}
