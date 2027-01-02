/*!
 * SPDX-FileCopyrightText: 2027 Nextcloud GmbH and Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

import assert from 'node:assert/strict'
import { describe, it } from 'node:test'
import { isLeftOutForLinkVisitors } from '../../src/shared/utils/linkVisitorColumns.js'

describe('the row form of a link share', () => {
	it('leaves out file, contact and calendar columns for a visitor', () => {
		for (const type of ['file', 'text-contact', 'text-calendar']) {
			assert.equal(isLeftOutForLinkVisitors({ type }, true), true)
		}
		assert.equal(isLeftOutForLinkVisitors({ type: 'text-line' }, true), false)
	})

	it('keeps every column for a signed-in user', () => {
		assert.equal(isLeftOutForLinkVisitors({ type: 'text-contact' }, false), false)
	})
})
