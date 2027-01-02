/*!
 * SPDX-FileCopyrightText: 2027 Nextcloud GmbH and Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

import assert from 'node:assert/strict'
import { describe, it } from 'node:test'
import { changedSettingNames, changesSettingsSchema } from '../../src/modules/modals/schemeSettings.js'

describe('scheme settings preview', () => {
	it('names the settings a scheme changes, adds or removes', () => {
		const from = { schema: {}, values: { city: 'Utrecht', max: 3, kept: true } }
		const to = { schema: {}, values: { city: 'Zuiddrecht', kept: true, contact: 'desk' } }
		assert.deepEqual(changedSettingNames(from, to), ['city', 'contact', 'max'])
	})

	it('names nothing for the same settings, also when the application has none', () => {
		assert.deepEqual(changedSettingNames({ values: { a: [1] } }, { values: { a: [1] } }), [])
		assert.deepEqual(changedSettingNames(null, { values: {} }), [])
	})

	it('tells whether the schema changes', () => {
		assert.equal(changesSettingsSchema({ schema: { type: 'object' } }, { schema: { type: 'object' } }), false)
		assert.equal(changesSettingsSchema({ schema: {} }, { schema: { type: 'object' } }), true)
	})
})
