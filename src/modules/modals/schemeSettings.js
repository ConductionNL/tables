/*!
 * SPDX-FileCopyrightText: 2027 Nextcloud GmbH and Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

/**
 * The names of the settings whose value a scheme import changes, adds or removes.
 *
 * @param {{values?: object}|null} from the settings the application has
 * @param {{values?: object}|null} to the settings the scheme writes
 * @return {Array<string>} the names, sorted
 */
export function changedSettingNames(from, to) {
	const before = from?.values ?? {}
	const after = to?.values ?? {}
	const names = new Set([...Object.keys(before), ...Object.keys(after)])
	return [...names].filter(name => JSON.stringify(before[name]) !== JSON.stringify(after[name])).sort()
}

/**
 * Whether a scheme import changes the schema of the settings.
 *
 * @param {{schema?: object}|null} from the settings the application has
 * @param {{schema?: object}|null} to the settings the scheme writes
 * @return {boolean} true when the schema differs
 */
export function changesSettingsSchema(from, to) {
	return JSON.stringify(from?.schema ?? {}) !== JSON.stringify(to?.schema ?? {})
}
