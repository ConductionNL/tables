/*!
 * SPDX-FileCopyrightText: 2027 Nextcloud GmbH and Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

import assert from 'node:assert/strict'
import { describe, it } from 'node:test'
import { fieldOfMessage, textAfterSave, typedListValues } from '../../src/modules/settings/settingsForm.js'

describe('fieldOfMessage', () => {
	it('puts a refusal on the field it names', () => {
		assert.equal(fieldOfMessage('Setting contact is required', ['contact', 'pageSize'], 'pageSize'), 'contact')
	})

	it('puts a refusal that names no field of the form on the field saved', () => {
		assert.equal(fieldOfMessage('Setting secret is not declared', ['pageSize'], 'pageSize'), 'pageSize')
		assert.equal(fieldOfMessage('Too many requests', ['pageSize'], 'pageSize'), 'pageSize')
		assert.equal(fieldOfMessage(undefined, ['pageSize'], 'pageSize'), 'pageSize')
	})
})

describe('typedListValues', () => {
	it('stores a list of numbers as numbers', () => {
		assert.deepEqual(typedListValues(['2027', 5, ' 2.5 '], 'number'), { values: [2027, 5, 2.5] })
		assert.deepEqual(typedListValues(['2027'], 'integer'), { values: [2027] })
	})

	it('refuses a text that is not a number of the type', () => {
		assert.deepEqual(typedListValues(['2027', 'soon'], 'integer'), { invalid: 'soon' })
		assert.deepEqual(typedListValues(['2.5'], 'integer'), { invalid: '2.5' })
		assert.deepEqual(typedListValues([''], 'number'), { invalid: '' })
	})

	it('leaves a list of texts as it is', () => {
		assert.deepEqual(typedListValues(['a', '1'], 'string'), { values: ['a', '1'] })
		assert.deepEqual(typedListValues(['a'], undefined), { values: ['a'] })
	})
})

describe('textAfterSave', () => {
	it('shows the stored values and keeps what the user is typing in another field', () => {
		const text = { contact: 'new@example.org', pageSize: '25' }
		const before = { contact: 'old@example.org', pageSize: 10 }
		const after = { contact: 'old@example.org', pageSize: 25 }
		assert.deepEqual(textAfterSave(text, before, after, 'pageSize'), { contact: 'new@example.org', pageSize: '25' })
	})

	it('shows what another manager stored in a field the user did not touch', () => {
		assert.deepEqual(textAfterSave({ contact: 'a', size: '1' }, { contact: 'a', size: 1 }, { contact: 'b', size: 2 }, 'size'), { contact: 'b', size: '2' })
	})

	it('shows an emptied value as empty text', () => {
		assert.deepEqual(textAfterSave({ size: '' }, { size: 3 }, {}, 'size'), { size: '' })
	})
})
