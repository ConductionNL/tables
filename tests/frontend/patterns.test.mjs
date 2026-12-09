/**
 * SPDX-FileCopyrightText: 2026 Nextcloud GmbH and Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

// Every pattern that tests/unit/Formats/PortablePatternCheckTest.php lets through has to compile in the browser,
// and the match vectors have to give the same result as on the server.

import assert from 'node:assert/strict'
import { readFileSync } from 'node:fs'
import { describe, it } from 'node:test'
import { evaluateFormatRule } from '../../src/shared/utils/formatRules.js'

const vectors = JSON.parse(readFileSync(new URL('../formats/pattern-vectors.json', import.meta.url), 'utf8'))

describe('portable patterns', () => {
	for (const pattern of vectors.portable) {
		it(`compiles ${pattern}`, () => {
			assert.doesNotThrow(() => new RegExp(pattern, 'u'))
		})
	}
})

describe('pattern matches', () => {
	for (const { pattern, flags, value, matches } of vectors.matches) {
		it(`${pattern} with flags "${flags}" ${matches ? 'matches' : 'does not match'} ${JSON.stringify(value)}`, () => {
			assert.equal(evaluateFormatRule({ match: [{ var: 'value' }, pattern, flags] }, value), matches)
		})
	}
})
