/*!
 * SPDX-FileCopyrightText: 2026 Nextcloud GmbH and Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

import { AbstractColumn } from '../columnClass.js'
import { ColumnTypes } from '../columnHandler.js'
import { compactJsonText, isValidJsonText, prettyJsonText } from '../../../../utils/jsonText.js'

/**
 * Cells of json columns hold one JSON value, stored and read as JSON text.
 * The column is never sorted, filtered or searched: it has no sort method,
 * no filter operator lists it and a search never matches it.
 */
export default class JsonColumn extends AbstractColumn {

	constructor(data) {
		super(data)
		this.type = ColumnTypes.Json
	}

	default() {
		return null
	}

	getValueString(valueObject) {
		return JsonColumn.toText(valueObject?.value)
	}

	isSearchStringFound() {
		return false
	}

	/**
	 * A cell value as JSON text. The API answers with JSON text; a value that
	 * is not a string yet is encoded.
	 *
	 * @param {unknown} value the cell value
	 * @return {string}
	 */
	static toText(value) {
		if (value === null || value === undefined) {
			return ''
		}
		return typeof value === 'string' ? value : JSON.stringify(value)
	}

	/**
	 * JSON text indented for reading, or the text itself when it does not parse.
	 * Number literals and strings stay as they are stored.
	 *
	 * @param {unknown} value the cell value
	 * @return {string}
	 */
	static toPrettyText(value) {
		return prettyJsonText(JsonColumn.toText(value))
	}

	/**
	 * JSON text without whitespace between its tokens, as it is saved.
	 *
	 * @param {string} text the JSON text
	 * @return {string}
	 */
	static toCompactText(text) {
		return compactJsonText(text)
	}

	/**
	 * Whether a text is empty or valid JSON.
	 *
	 * @param {string} text the text to check
	 * @return {boolean}
	 */
	static isValidText(text) {
		return isValidJsonText(text)
	}

}
