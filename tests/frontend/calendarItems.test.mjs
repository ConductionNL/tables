/*!
 * SPDX-FileCopyrightText: 2027 Nextcloud GmbH and Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

import assert from 'node:assert/strict'
import { describe, it } from 'node:test'

globalThis.window = { location: { protocol: 'https:', host: 'cloud.example' }, _oc_webroot: '' }
const { formatCalendarItemTime } = await import('../../src/shared/utils/calendarItems.js')

describe('the time of a calendar item', () => {
	it('shows the day of an all-day item without a time, in any time zone', () => {
		assert.equal(formatCalendarItemTime({ start: '2027-01-15' }, 'en-US'), 'Jan 15, 2027')
	})

	it('shows the day and time of an item with a time', () => {
		assert.match(formatCalendarItemTime({ start: '2027-01-15T10:30:00+00:00' }, 'en-US'), /2027, \d{1,2}:30/)
	})

	it('is empty without a start', () => {
		assert.equal(formatCalendarItemTime({ start: null }), '')
	})
})
