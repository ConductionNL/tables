/*!
 * SPDX-FileCopyrightText: 2027 Nextcloud GmbH and Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

import assert from 'node:assert/strict'
import { describe, it } from 'node:test'
import { compareCalendarItems, compareContacts, uidOf } from '../../src/shared/utils/uidCell.js'

describe('the UID of a calendar item or contact cell', () => {
	it('is the value, or the uid of the item as the cell reads it', () => {
		assert.equal(uidOf('c-1'), 'c-1')
		assert.equal(uidOf({ uid: 'c-1', available: false }), 'c-1')
		assert.equal(uidOf({ available: false }), '')
		assert.equal(uidOf(null), '')
		assert.equal(uidOf(undefined), '')
	})
})

describe('sorting calendar item and contact cells', () => {
	it('sorts contacts by the name the reader sees', () => {
		const cells = [{ uid: 'c-2', displayName: 'Jan Jansen' }, { uid: 'c-1', displayName: 'Anna de Vries' }, '', { uid: 'c-3', available: false }]
		assert.deepEqual(cells.sort(compareContacts).map(uidOf), ['', 'c-3', 'c-1', 'c-2'])
	})

	it('sorts calendar items by start, then title, with items without a start last', () => {
		const cells = [
			{ uid: 'b', title: 'Hearing', start: '2027-01-15T10:00:00+01:00' },
			{ uid: 'a', title: 'Intake', start: '2027-01-14T10:00:00+01:00' },
			{ uid: 'c', title: 'Archive', start: null },
			{ uid: 'd', title: 'Appeal', start: '2027-01-15T10:00:00+01:00' },
		]
		assert.deepEqual(cells.sort(compareCalendarItems).map(uidOf), ['a', 'd', 'b', 'c'])
	})
})
