/*!
 * SPDX-FileCopyrightText: 2027 Nextcloud GmbH and Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

// Column types whose values come from the writer's own files, contacts or calendars
const OWN_DATA_TYPES = ['file', 'text-contact', 'text-calendar']

/**
 * Whether the row form of a link share leaves the column out: a visitor has no files,
 * contacts or calendars to pick from, and the server keeps such a cell as it is.
 *
 * @param {object} column a column as parsed for the table views
 * @param {boolean} isLinkShare whether the form is on a link share
 * @return {boolean} true when the form leaves the column out
 */
export function isLeftOutForLinkVisitors(column, isLinkShare) {
	return isLinkShare && OWN_DATA_TYPES.includes(column?.type)
}
