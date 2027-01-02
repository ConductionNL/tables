/*!
 * SPDX-FileCopyrightText: 2026 Nextcloud GmbH and Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

import assert from 'node:assert/strict'
import { describe, it } from 'node:test'
import { compactJsonText, isValidJsonText, prettyJsonText } from '../../src/shared/utils/jsonText.js'

const big = '{"id": 12345678901234567890, "price": 1.50, "e": 1E+2}'

describe('prettyJsonText', () => {
	it('indents without changing a number literal', () => {
		assert.equal(prettyJsonText(big), '{\n  "id": 12345678901234567890,\n  "price": 1.50,\n  "e": 1E+2\n}')
	})

	it('keeps whitespace, brackets and escaped quotes inside strings', () => {
		assert.equal(prettyJsonText('{"a":"x, [y] {\\"z\\": 1}"}'), '{\n  "a": "x, [y] {\\"z\\": 1}"\n}')
	})

	it('writes empty objects and lists on one line and nests the rest', () => {
		assert.equal(prettyJsonText('{"a":{},"b":[],"c":[1,{"d":null}]}'), '{\n  "a": {},\n  "b": [],\n  "c": [\n    1,\n    {\n      "d": null\n    }\n  ]\n}')
	})

	it('gives back text that does not parse as it is, and empty text as empty', () => {
		assert.equal(prettyJsonText('{"a":'), '{"a":')
		assert.equal(prettyJsonText(''), '')
	})
})

describe('compactJsonText', () => {
	it('drops the whitespace between tokens only', () => {
		assert.equal(compactJsonText(prettyJsonText(big)), '{"id":12345678901234567890,"price":1.50,"e":1E+2}')
		assert.equal(compactJsonText('{ "a b" : " c " }'), '{"a b":" c "}')
	})
})

describe('isValidJsonText', () => {
	it('accepts empty text and JSON, and refuses anything else', () => {
		assert.equal(isValidJsonText(''), true)
		assert.equal(isValidJsonText('  '), true)
		assert.equal(isValidJsonText(null), true)
		assert.equal(isValidJsonText(big), true)
		assert.equal(isValidJsonText('{"theme": "dark"'), false)
	})
})
