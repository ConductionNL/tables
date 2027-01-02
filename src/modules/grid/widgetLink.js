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

/**
 * A path on this server as generateUrl takes it: without the web root and without
 * index.php, which a path copied from the address bar often starts with.
 *
 * @param {string} path a path starting with a slash
 * @param {string} webRoot the web root of this server, empty at the root of the domain
 * @return {string} the path inside Nextcloud
 */
export function serverPath(path, webRoot) {
	let inside = path
	if (webRoot !== '' && (inside === webRoot || inside.startsWith(webRoot + '/'))) {
		inside = inside.slice(webRoot.length) || '/'
	}
	if (inside === '/index.php' || inside.startsWith('/index.php/')) {
		inside = inside.slice('/index.php'.length) || '/'
	}
	return inside
}
