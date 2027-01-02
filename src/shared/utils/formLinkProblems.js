/*!
 * SPDX-FileCopyrightText: 2027 Nextcloud GmbH and Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

import { ColumnTypes } from '../components/ncTable/mixins/columnHandler.js'

/**
 * Column types a visitor of a form link cannot fill: relations, links and users or groups
 * point at data a visitor may not see; files, contacts and calendar items come from the
 * visitor's own account, and tags from the builder's, neither of which a visitor has.
 */
export const NOT_PUBLIC_TYPES = [ColumnTypes.Relation, ColumnTypes.Usergroup, ColumnTypes.TextLink, ColumnTypes.File, ColumnTypes.TextContact, ColumnTypes.TextCalendar, ColumnTypes.Tag]

/**
 * @param {{steps: Array<{columns: number[]}>}} form the form of a form page
 * @return {Set<number>} the ids of the columns the form asks for
 */
function listedColumnIds(form) {
	return new Set((form?.steps ?? []).flatMap(step => step.columns))
}

/**
 * The titles of the mandatory columns of the table that the form does not ask for: without
 * them no one can submit the form.
 *
 * @param {Array<{id: number, title: string, mandatory: boolean}>} columns the columns of the form's table
 * @param {{steps: Array<{columns: number[]}>}} form the form of a form page
 * @return {string[]}
 */
export function missingMandatoryTitles(columns, form) {
	const listed = listedColumnIds(form)
	return columns.filter(column => column.id >= 0 && column.mandatory && !listed.has(column.id)).map(column => column.title)
}

/**
 * The titles of the columns the form asks for that a visitor of a form link cannot fill.
 *
 * @param {Array<{id: number, title: string, type: string}>} columns the columns of the form's table
 * @param {{steps: Array<{columns: number[]}>}} form the form of a form page
 * @return {string[]}
 */
export function notPublicTitles(columns, form) {
	const listed = listedColumnIds(form)
	return columns.filter(column => listed.has(column.id) && NOT_PUBLIC_TYPES.includes(column.type)).map(column => column.title)
}
