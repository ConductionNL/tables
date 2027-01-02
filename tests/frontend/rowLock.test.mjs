/*!
 * SPDX-FileCopyrightText: 2027 Nextcloud GmbH and Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

import assert from 'node:assert/strict'
import { describe, it } from 'node:test'
import { lockNeedsRenewal } from '../../src/modules/detail/rowLock.js'

describe('renewing a row lock', () => {
	const now = Date.parse('2027-01-02T10:00:00Z')

	it('renews a lock that would run out before the poll after the next one', () => {
		assert.equal(lockNeedsRenewal({ expiresAt: '2027-01-02T10:00:25Z' }, now, 15000), true)
		assert.equal(lockNeedsRenewal({ expiresAt: '2027-01-02T09:59:00Z' }, now, 15000), true)
	})

	it('leaves a lock with time to spare alone', () => {
		assert.equal(lockNeedsRenewal({ expiresAt: '2027-01-02T10:04:00Z' }, now, 15000), false)
		assert.equal(lockNeedsRenewal(null, now, 15000), false)
	})
})
