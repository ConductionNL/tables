/*!
 * SPDX-FileCopyrightText: 2027 Nextcloud GmbH and Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

/**
 * Escapes the `!` of every image in a Markdown text, so the image renders as a link to its
 * address and the page loads nothing from it.
 *
 * Every image starts with `![`. The `!` is escaped only where it is not escaped already, that
 * is after an even number of backslashes; escaping an escaped `!` would turn its backslash
 * into an escaped backslash and the image would be live again.
 *
 * @param {string} text Markdown text
 * @return {string}
 */
export function imagesAsLinks(text) {
	return String(text).replace(/(\\*)!\[/g, (match, backslashes) => {
		return backslashes.length % 2 === 0 ? `${backslashes}\\![` : match
	})
}
