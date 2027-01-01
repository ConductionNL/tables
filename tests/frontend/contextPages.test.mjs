/*!
 * SPDX-FileCopyrightText: 2026 Nextcloud GmbH and Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

import assert from 'node:assert/strict'
import { describe, it } from 'node:test'
import { contextPages } from '../../src/modules/grid/gridLayout.js'

describe('contextPages', () => {
	it('lists the start page first, then the grid and index pages in the order they were made', () => {
		const context = {
			pages: {
				7: { id: 7, page_type: 'index' },
				3: { id: 3, page_type: 'grid' },
				1: { id: 1, page_type: 'startpage' },
				9: { id: 9, page_type: 'unknown' },
			},
		}
		assert.deepEqual(contextPages(context).map(page => page.id), [1, 3, 7])
	})

	it('lists nothing for an application without pages', () => {
		assert.deepEqual(contextPages({}), [])
	})
})
