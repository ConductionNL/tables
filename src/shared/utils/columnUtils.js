/*!
 * SPDX-FileCopyrightText: 2026 Nextcloud GmbH and Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

/**
 * @param {string|null|undefined} technicalName the raw technical name to normalize
 * @return {string|null}
 */
export function normalizeTechnicalName(technicalName) {
	const normalized = technicalName?.trim()
	return normalized === '' ? null : normalized
}

/**
 * returns true if the technical name is valid including null value.
 *
 * @param {string|null|undefined} technicalName the technical name to validate
 * @return {boolean}
 */
export function isTechnicalNameValid(technicalName) {
	const normalized = normalizeTechnicalName(technicalName)
	if (normalized === null) {
		return true
	}
	return /^[a-z][a-z0-9_]*$/.test(normalized)
}

/**
 * The columns a filter can be set on: those with at least one filter operator.
 * A json column has none, so the filter dialog does not offer it.
 *
 * @param {Array<object>|null|undefined} columns the columns of the table or view
 * @return {Array<object>}
 */
export function filterableColumns(columns) {
	return (columns ?? []).filter(column => typeof column?.getPossibleOperators !== 'function'
		|| column.getPossibleOperators().length > 0)
}

/**
 * Whether one of the columns is a file column, whose files a share of the table does not reach.
 *
 * @param {Array<{type: string}>|null|undefined} columns the columns of a table or view
 * @return {boolean}
 */
export function hasFileColumn(columns) {
	return (columns ?? []).some(column => column.type === 'file')
}
