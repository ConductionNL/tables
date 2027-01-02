/*!
 * SPDX-FileCopyrightText: 2027 Nextcloud GmbH and Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

import assert from 'node:assert/strict'
import { describe, it } from 'node:test'
import { loadSfc } from './helpers/mountSfc.mjs'

const row = id => ({ id, data: [] })

/**
 * A list widget whose rows listing the test answers: each call gets the answer for its page.
 *
 * @param {string} path the widget component
 * @param {object} answers the listing answer by page
 * @return {Promise<{widget: object, go: Function, asked: Array<number>}>} the widget state, its go method and the pages it asked for
 */
async function listWidget(path, answers) {
	const asked = []
	const { component } = await loadSfc(path, {
		'@nextcloud/vue': stub => ({ NcButton: stub('NcButton'), NcEmptyContent: stub('NcEmptyContent') }),
		'@nextcloud/l10n': { translate: (app, text) => text },
		'../../../shared/api/rowsListing.js': {
			fetchRowsPage: async (target, { page }) => {
				asked.push(page)
				return answers[page]
			},
		},
		'./listWidget.js': { cardOf: () => ({}), cellText: () => '', chosenColumns: () => [], fetchColumns: async () => [], openRow: () => {}, rowDestination: () => ({}) },
		'./rowChanges.js': { rowChangesOf: () => 0 },
	})
	const props = { target: { type: 'table', id: 3 }, settings: { pageSize: 2 } }
	const widget = { ...component.data.call(props), ...props }
	widget.go = page => component.methods.go.call(widget, page)
	return { widget, asked }
}

for (const path of ['src/modules/grid/widgets/CardGridWidget.vue', 'src/modules/grid/widgets/ObjectTableWidget.vue']) {
	describe(path.split('/').pop(), () => {
		it('reads the last page when the page it was on is past the end after rows were deleted', async () => {
			const { widget, asked } = await listWidget(path, {
				3: { rows: [], page: 3, pages: 2, total: 4 },
				2: { rows: [row(3), row(4)], page: 2, pages: 2, total: 4 },
			})
			await widget.go(3)
			assert.deepEqual(asked, [3, 2])
			assert.deepEqual([widget.page, widget.pages, widget.rows.map(r => r.id), widget.loading], [2, 2, [3, 4], false])
		})

		it('shows an empty first page without asking again', async () => {
			const { widget, asked } = await listWidget(path, { 1: { rows: [], page: 1, pages: 0, total: 0 } })
			await widget.go(1)
			assert.deepEqual(asked, [1])
			assert.deepEqual([widget.rows, widget.loading], [[], false])
		})

		it('reads the first page when every row is gone', async () => {
			const { widget, asked } = await listWidget(path, {
				2: { rows: [], page: 2, pages: 0, total: 0 },
				1: { rows: [], page: 1, pages: 0, total: 0 },
			})
			await widget.go(2)
			assert.deepEqual(asked, [2, 1])
			assert.equal(widget.page, 1)
		})
	})
}
