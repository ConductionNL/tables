/*!
 * SPDX-FileCopyrightText: 2027 Nextcloud GmbH and Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

/**
 * The field a refusal of the server names: its messages start with "Setting <name>". A
 * message that names no field of the form belongs to the field that was saved.
 *
 * @param {string} message the message of the refusal
 * @param {string[]} names the names of the fields of the form
 * @param {string} saved the name of the field that was saved
 * @return {string} the field the message belongs to
 */
export function fieldOfMessage(message, names, saved) {
	const named = /^Setting (\S+)/.exec(String(message ?? ''))?.[1]
	return named !== undefined && names.includes(named) ? named : saved
}

/**
 * The values of a free-entry list as its schema types them: a list of numbers holds numbers,
 * not the text the list field creates. A text that is not a number refuses the whole list.
 *
 * @param {Array} values the values of the list field
 * @param {string|undefined} itemType the type of the items in the schema
 * @return {{values: Array}|{invalid: string}} the typed values, or the first value that is not of the type
 */
export function typedListValues(values, itemType) {
	if (itemType !== 'integer' && itemType !== 'number') {
		return { values }
	}
	const typed = []
	for (const value of values ?? []) {
		const number = typeof value === 'number' ? value : Number(String(value).trim())
		if (String(value).trim() === '' || !Number.isFinite(number) || (itemType === 'integer' && !Number.isInteger(number))) {
			return { invalid: String(value) }
		}
		typed.push(number)
	}
	return { values: typed }
}

/**
 * The text of each field after the server answered with the stored values: a field shows the
 * stored value, except one the user is still editing, whose text differs from what was
 * stored before and that was not the one saved.
 *
 * @param {object} text the text of each field now
 * @param {object} before the values stored before the answer
 * @param {object} after the values stored now
 * @param {string|null} saved the field that was saved, whose text becomes the stored value
 * @return {object} the text of each field
 */
export function textAfterSave(text, before, after, saved = null) {
	const asText = value => value === null || value === undefined ? '' : String(value)
	const names = new Set([...Object.keys(text), ...Object.keys(after)])
	return Object.fromEntries([...names].map(name => {
		const editing = name !== saved && name in text && text[name] !== asText(before[name])
		return [name, editing ? text[name] : asText(after[name])]
	}))
}
