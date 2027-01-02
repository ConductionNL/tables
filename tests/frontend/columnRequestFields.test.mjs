/*!
 * SPDX-FileCopyrightText: 2027 Nextcloud GmbH and Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

import assert from 'node:assert/strict'
import { describe, it } from 'node:test'
import { columnRequestFields } from '../../src/shared/adapter/columnRequestFields.js'

describe('the fields a column save sends', () => {
	it('sends selection options and defaults and a usergroup default as JSON text', () => {
		assert.deepEqual(columnRequestFields({
			title: 'Status',
			selectionOptions: [{ id: 1, label: 'Open' }],
			selectionDefault: 1,
			usergroupDefault: [{ id: 'alice', type: 0 }],
		}), {
			title: 'Status',
			selectionOptions: '[{"id":1,"label":"Open"}]',
			selectionDefault: '1',
			usergroupDefault: '[{"id":"alice","type":0}]',
		})
	})

	it('leaves text and null as they are', () => {
		assert.deepEqual(columnRequestFields({ selectionDefault: '["1"]', usergroupDefault: null }), { selectionDefault: '["1"]', usergroupDefault: null })
	})
})
