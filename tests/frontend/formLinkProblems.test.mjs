/*!
 * SPDX-FileCopyrightText: 2027 Nextcloud GmbH and Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

import assert from 'node:assert/strict'
import { describe, it } from 'node:test'
import { missingMandatoryTitles, notPublicTitles } from '../../src/shared/utils/formLinkProblems.js'

const columns = [
	{ id: 1, title: 'Name', type: 'text-line', mandatory: true },
	{ id: 2, title: 'Phone', type: 'text-line', mandatory: true },
	{ id: 3, title: 'Labels', type: 'tag', mandatory: false },
	{ id: 4, title: 'Notes', type: 'text-long', mandatory: false },
	{ id: -1, title: 'Created at', type: 'datetime', mandatory: true },
]

describe('what keeps a form from being submitted through a link', () => {
	it('names the mandatory fields the form leaves out', () => {
		assert.deepEqual(missingMandatoryTitles(columns, { steps: [{ columns: [1, 3] }] }), ['Phone'])
		assert.deepEqual(missingMandatoryTitles(columns, { steps: [{ columns: [1] }, { columns: [2] }] }), [])
	})

	it('names a tag field on the form', () => {
		assert.deepEqual(notPublicTitles(columns, { steps: [{ columns: [1, 3] }] }), ['Labels'])
		assert.deepEqual(notPublicTitles(columns, { steps: [{ columns: [1, 4] }] }), [])
	})
})
