/*!
 * SPDX-FileCopyrightText: 2027 Nextcloud GmbH and Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

import assert from 'node:assert/strict'
import { describe, it } from 'node:test'
import { showsDetailRow } from '../../src/modules/grid/widgets/detailRow.js'
import { loadSfc } from './helpers/mountSfc.mjs'

// the rows listing helpers build their URL from the page
globalThis.window = globalThis.window ?? { location: { protocol: 'https:', host: 'cloud.example' }, _oc_webroot: '' }
const { component } = await loadSfc('src/modules/grid/widgets/DataWidget.vue', {
	'@nextcloud/vue': stub => ({ NcEmptyContent: stub('NcEmptyContent'), NcLoadingIcon: stub('NcLoadingIcon') }),
	'vue-material-design-icons/TableOff.vue': stub => stub('TableOff'),
	pinia: { mapActions: () => ({}), mapState: () => ({}), storeToRefs: () => ({}) },
	'@nextcloud/event-bus': { emit: () => {} },
	'@nextcloud/dialogs': { showError: () => {} },
	'@nextcloud/l10n': { translate: (app, text) => text, translatePlural: (app, one) => one },
	'../../../store/store.js': { useTablesStore: () => ({}) },
	'../../../store/data.js': { useDataStore: () => ({}) },
	'../../../shared/components/ncTable/mixins/exportTableMixin.js': {},
	'../../../shared/components/ncTable/mixins/filter.js': { Filters: {} },
	'./rowChanges.js': { rowChangesOf: () => 0 },
})

/**
 * The data widget's state on a page, with the rows listing answered by the test.
 *
 * @param {object|null} detailRow the detail row of the page
 * @return {{widget: object, asked: Array}} the widget and the queries it sent
 */
function dataWidget(detailRow) {
	const asked = []
	const props = { target: { type: 'table', id: 4 }, settings: {} }
	const widget = { ...component.data.call(props), ...props, columns: [], viewSetting: null, pageSize: 10, pageRequest: 0, gridDetailRow: () => detailRow }
	for (const name of ['showsDetailRow', 'isView', 'targetId', 'targetKey', 'rows']) {
		Object.defineProperty(widget, name, { get: () => component.computed[name].call(widget) })
	}
	widget.fetchRowPage = async (query) => {
		asked.push(query)
		return { results: [{ id: 1, data: [] }, { id: 9, data: [] }], page: 1, pages: 1, total: 2 }
	}
	widget.loadPage = (page) => component.methods.loadPage.call(widget, page)
	return { widget, asked }
}

describe('showsDetailRow', () => {
	it('is true on the detail page of the table the widget shows', () => {
		assert.equal(showsDetailRow({ type: 'table', id: 4 }, { tableId: 4, rowId: 9 }), true)
	})

	it('is false for another table, a view, or a page without a detail row', () => {
		assert.equal(showsDetailRow({ type: 'table', id: 5 }, { tableId: 4, rowId: 9 }), false)
		assert.equal(showsDetailRow({ type: 'view', id: 4 }, { tableId: 4, rowId: 9 }), false)
		assert.equal(showsDetailRow({ type: 'table', id: 4 }, null), false)
		assert.equal(showsDetailRow(null, { tableId: 4, rowId: 9 }), false)
	})
})

describe('DataWidget on a detail page', () => {
	it('reads no page of rows while it shows the detail row', async () => {
		const { widget, asked } = dataWidget({ tableId: 4, rowId: 9 })
		await widget.loadPage(1)
		assert.deepEqual(asked, [])
	})

	it('reads the page of rows, unfiltered by the detail row, on another page', async () => {
		const { widget, asked } = dataWidget({ tableId: 5, rowId: 9 })
		await widget.loadPage(1)
		assert.equal(asked.length, 1)
		assert.deepEqual(widget.rows.map(row => row.id), [1, 9])
	})
})
