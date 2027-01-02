/*!
 * SPDX-FileCopyrightText: 2026 Nextcloud GmbH and Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

import assert from 'node:assert/strict'
import { describe, it } from 'node:test'
import { activityValueText } from '../../src/modules/detail/rowValues.js'

const file = { id: 9, type: 'file', subtype: '' }

describe('activityValueText of a file column', () => {
	it('shows the name of a file the reader may open', () => {
		assert.equal(activityValueText({ id: 717, name: 'contract.pdf', mimetype: 'application/pdf' }, file), 'contract.pdf')
	})

	it('says no access for a file the reader may not open', () => {
		assert.equal(activityValueText({ accessible: false }, file), 'No access')
	})

	it('never shows a node id', () => {
		assert.ok(!activityValueText(717, file).includes('717'))
		assert.ok(!activityValueText({ id: 717 }, file).includes('717'))
	})
})

describe('activityValueText of a calendar item or contact column', () => {
	const contact = { id: 11, type: 'text', subtype: 'contact' }
	const calendar = { id: 12, type: 'text', subtype: 'calendar' }

	it('shows the name or title of an item the reader may see', () => {
		assert.equal(activityValueText({ uid: 'c-2', available: true, displayName: 'Jan' }, contact), 'Jan')
		assert.equal(activityValueText({ uid: 'h-1', available: true, title: 'Hearing' }, calendar), 'Hearing')
	})

	it('says no access for an item the reader may not see, never its UID', () => {
		assert.equal(activityValueText({ available: false }, contact), 'No access')
		assert.equal(activityValueText({ available: false }, calendar), 'No access')
		assert.equal(activityValueText('c-secret', contact), 'No access')
	})
})
