/*!
 * SPDX-FileCopyrightText: 2026 Nextcloud GmbH and Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

/**
 * JSON text helpers that only change the whitespace between tokens, so number
 * literals and strings stay exactly as written. A JavaScript round trip through
 * JSON.parse would change integers above 2^53 and number spellings.
 */

const WHITESPACE = new Set([' ', '\t', '\n', '\r'])

/**
 * Whether a text is empty or valid JSON.
 *
 * @param {string|null|undefined} text the text to check
 * @return {boolean}
 */
export function isValidJsonText(text) {
	if (text === null || text === undefined || text.trim() === '') {
		return true
	}
	try {
		JSON.parse(text)
		return true
	} catch (e) {
		return false
	}
}

/**
 * The tokens of a JSON text: strings and literals as written, and the
 * structural characters, without the whitespace between them.
 *
 * @param {string} text valid JSON text
 * @return {string[]}
 */
function tokens(text) {
	const found = []
	let i = 0
	while (i < text.length) {
		const char = text[i]
		if (WHITESPACE.has(char)) {
			i++
		} else if (char === '"') {
			let end = i + 1
			while (end < text.length && text[end] !== '"') {
				end += text[end] === '\\' ? 2 : 1
			}
			found.push(text.slice(i, end + 1))
			i = end + 1
		} else if ('{}[]:,'.includes(char)) {
			found.push(char)
			i++
		} else {
			let end = i
			while (end < text.length && !WHITESPACE.has(text[end]) && !'{}[]:,"'.includes(text[end])) {
				end++
			}
			found.push(text.slice(i, end))
			i = end
		}
	}
	return found
}

/**
 * A JSON text without whitespace between its tokens, or the text itself
 * (trimmed) when it does not parse.
 *
 * @param {string} text the JSON text
 * @return {string}
 */
export function compactJsonText(text) {
	const trimmed = (text ?? '').trim()
	if (trimmed === '' || !isValidJsonText(trimmed)) {
		return trimmed
	}
	return tokens(trimmed).join('')
}

/**
 * A JSON text indented by two spaces for reading, or the text itself when it
 * does not parse.
 *
 * @param {string} text the JSON text
 * @return {string}
 */
export function prettyJsonText(text) {
	if (text === '' || !isValidJsonText(text)) {
		return text
	}
	const parts = tokens(text)
	let out = ''
	let depth = 0
	const newline = () => '\n' + '  '.repeat(depth)
	parts.forEach((token, index) => {
		const next = parts[index + 1]
		if (token === '{' || token === '[') {
			const empty = next === (token === '{' ? '}' : ']')
			out += token
			if (!empty) {
				depth++
				out += newline()
			}
		} else if (token === '}' || token === ']') {
			const previous = parts[index - 1]
			if (previous !== (token === '}' ? '{' : '[')) {
				depth--
				out += newline()
			}
			out += token
		} else if (token === ',') {
			out += ',' + newline()
		} else if (token === ':') {
			out += ': '
		} else {
			out += token
		}
	})
	return out
}
