/*!
 * SPDX-FileCopyrightText: 2027 Nextcloud GmbH and Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

import assert from 'node:assert/strict'
import { describe, it } from 'node:test'
import { loadSfc } from './helpers/mountSfc.mjs'

const { component } = await loadSfc('src/modules/grid/WidgetFilterEditor.vue', {
	'@nextcloud/vue': stub => ({ NcNoteCard: stub('NcNoteCard') }),
	'@nextcloud/l10n': { t: (app, text) => text },
	'../../shared/components/ncTable/mixins/columnParser.js': { parseCol: column => column },
	'../../store/data.js': { useDataStore: () => ({ getColumnsFromBE: async () => [] }) },
})

const columns = [{ id: 7, technicalName: 'status' }, { id: 8, technicalName: 'owner' }]

/**
 * The editor state for a stored filter, with the columns of its source read.
 *
 * @param {Array|null} modelValue the stored filter
 * @return {object} the editor with its computed values
 */
function editor(modelValue) {
	const state = { ...component.data(), modelValue, columns }
	state.columnIdOf = field => component.methods.columnIdOf.call(state, field)
	for (const name of ['isFlat', 'unresolved', 'groups']) {
		Object.defineProperty(state, name, { get: () => component.computed[name].call(state) })
	}
	return state
}

describe('WidgetFilterEditor', () => {
	it('shows a flat filter as one group by column id, with meta fields and the default operator', () => {
		const state = editor([{ field: 'status', operator: 'is-equal', value: 'open' }, { field: 'createdBy', value: 'alice' }, { field: '8', operator: 'contains', value: 'bo' }])
		assert.equal(state.isFlat, true)
		assert.deepEqual(state.groups, [[
			{ columnId: 7, operator: 'is-equal', value: 'open' },
			{ columnId: -2, operator: 'is-equal', value: 'alice' },
			{ columnId: 8, operator: 'contains', value: 'bo' },
		]])
		assert.deepEqual(state.unresolved, [])
	})

	it('names the fields of a flat filter that are no column of the source and leaves them out of the group', () => {
		const state = editor([{ field: 'status', value: 'open' }, { field: 'deleted_column', value: 'x' }])
		assert.deepEqual(state.unresolved, ['deleted_column'])
		assert.deepEqual(state.groups, [[{ columnId: 7, operator: 'is-equal', value: 'open' }]])
		assert.deepEqual(editor([{ field: 'gone', value: 'x' }]).groups, [])
	})

	it('keeps a filter that already holds groups as it is', () => {
		const stored = [[{ columnId: 7, operator: 'is-equal', value: 'open' }]]
		const state = editor(stored)
		assert.equal(state.isFlat, false)
		assert.equal(state.groups, stored)
		assert.deepEqual(editor(null).groups, [])
	})
})
