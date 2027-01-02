/*!
 * SPDX-FileCopyrightText: 2027 Nextcloud GmbH and Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

import assert from 'node:assert/strict'
import { describe, it } from 'node:test'
import { pageCreateRequest } from '../../src/shared/utils/pageCreateRequest.js'

const fields = { title: 'Overview' }

describe('pageCreateRequest', () => {
	it('sends a roadmap page to the roadmap route', () => {
		assert.deepEqual(pageCreateRequest('roadmap', fields), { path: '/apps/tables/api/2/applications/{contextId}/roadmap-pages', body: fields })
	})

	it('tells the pages route that a page is a settings page', () => {
		assert.deepEqual(pageCreateRequest('settings', fields), { path: '/apps/tables/api/2/applications/{contextId}/pages', body: { title: 'Overview', pageType: 'settings' } })
	})

	it('sends a detail, form and list page to their own routes', () => {
		for (const type of ['detail', 'form', 'list']) {
			assert.equal(pageCreateRequest(type, fields).path, `/apps/tables/api/2/applications/{contextId}/${type}-pages`)
		}
	})

	it('makes a grid page without a type', () => {
		assert.deepEqual(pageCreateRequest(undefined, fields), { path: '/apps/tables/api/2/applications/{contextId}/pages', body: fields })
	})
})
