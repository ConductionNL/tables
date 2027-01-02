/*!
 * SPDX-FileCopyrightText: 2027 Nextcloud GmbH and Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

import assert from 'node:assert/strict'
import { describe, it } from 'node:test'
import { loadSfc, render } from './helpers/mountSfc.mjs'

const fields = [
	{ id: 4, technicalName: 'status', title: 'Status' },
	{ id: 5, technicalName: '', title: 'Due' },
]

/**
 * Renders the form with one property and answers the child it rendered for it, with the
 * value the form emits when that child reports a new value.
 *
 * @param {object} property the schema of the property
 * @param {*} stored the stored value of the property
 * @param {object} options the columns and source of the form
 * @return {Promise<{child: object, emitted: Function}>} the child's props and the emit probe
 */
async function field(property, stored, { columns = [], source = null, name = 'setting' } = {}) {
	const { component, rendered } = await loadSfc('src/modules/grid/SchemaForm.vue', {
		'@nextcloud/l10n': { translate: (app, text) => text },
		'@nextcloud/vue': stub => ({ NcSelect: stub('NcSelect'), NcTextArea: stub('NcTextArea'), NcTextField: stub('NcTextField') }),
		'../../shared/adapter/tablesSchema.js': { listFields: async () => fields },
	})
	const withFields = { ...component, data() { return { ...component.data.call(this), fields: source ? fields : [] } } }
	const emits = []
	await render(withFields, {
		properties: { [name]: property },
		modelValue: { other: 'kept', [name]: stored },
		columns,
		source,
		'onUpdate:modelValue': value => emits.push(value),
	})
	const child = rendered.find(entry => !['SelectOptionLabel'].includes(entry.name)).props
	return {
		child,
		emitted(input) {
			child['onUpdate:modelValue'](input)
			const value = emits.at(-1)
			assert.equal(value.other, 'kept')
			return value[name]
		},
	}
}

describe('SchemaForm field types', () => {
	it('maps a string, url and icon setting to a text field', async () => {
		for (const type of ['string', 'url', 'icon']) {
			const { child, emitted } = await field({ type, title: 'Title' }, 'a')
			assert.equal(child.type, type === 'url' ? 'url' : 'text')
			assert.equal(child.modelValue, 'a')
			assert.equal(emitted('b'), 'b')
		}
	})

	it('maps a text setting to a text area', async () => {
		const { child, emitted } = await field({ type: 'text', title: 'Body' }, 'a')
		assert.equal(child.modelValue, 'a')
		assert.equal(emitted('long'), 'long')
	})

	it('maps an enum to its option and back, falling back to the default', async () => {
		const options = [{ value: 'info', label: 'Info' }, { value: 'error', label: 'Error' }]
		const { child, emitted } = await field({ type: 'enum', options, default: 'info' }, 'gone')
		assert.deepEqual(child.modelValue, options[0])
		assert.equal(emitted(options[1]), 'error')
		assert.equal(emitted(null), 'info')
	})

	it('maps a column setting to the column id, offering only columns of its type', async () => {
		const columns = [{ id: 1, title: 'A', type: 'number' }, { id: 2, title: 'B', type: 'text' }, { id: 3, title: 'C', type: 'number', subtype: 'stars' }]
		const { child, emitted } = await field({ type: 'column', columnType: 'number' }, 1, { columns })
		assert.deepEqual(child.options, [{ id: 1, label: 'A' }])
		assert.deepEqual(child.modelValue, { id: 1, label: 'A' })
		assert.equal(emitted(null), null)
	})

	it('maps a field setting to the column id as a string', async () => {
		const { child, emitted } = await field({ type: 'field' }, '5', { source: { type: 'table', id: 1 } })
		assert.deepEqual(child.modelValue, { value: '5', label: 'Due' })
		assert.equal(emitted({ value: '4' }), '4')
		assert.equal(emitted(null), '')
	})

	it('maps a field name setting to the technical name, else the id, with the row dates for a date', async () => {
		const { child, emitted } = await field({ type: 'string' }, 4, { source: { type: 'table', id: 1 }, name: 'dateField' })
		assert.deepEqual(child.modelValue, { value: 'status', label: 'Status' })
		assert.deepEqual(child.options.map(option => option.value), ['status', '5', 'createdAt', 'updatedAt'])
		assert.equal(emitted(null), '')
	})

	it('maps a number setting to a number, and an empty field to null', async () => {
		const { child, emitted } = await field({ type: 'number' }, 3)
		assert.equal(child.modelValue, '3')
		assert.equal(emitted('12'), 12)
		assert.equal(emitted(''), null)
	})

	it('passes the list settings through with an empty list as the default', async () => {
		for (const type of ['tabs', 'filter', 'stats', 'links', 'filterGroups']) {
			const { child, emitted } = await field({ type, title: 'List' }, undefined)
			assert.deepEqual(child.modelValue, [], type)
			assert.deepEqual(emitted([{ a: 1 }]), [{ a: 1 }], type)
		}
	})

	it('offers translated operators and the source columns in a filter', async () => {
		const { child } = await field({ type: 'filter' }, [], { source: { type: 'table', id: 1 } })
		const [column, operator] = child.fields
		assert.deepEqual(column.options, [{ value: 'status', label: 'Status' }, { value: '5', label: 'Due' }])
		assert.equal(operator.options.find(option => option.value === 'is-equal').label, 'Is equal')
	})

	it('maps a file setting to the file id with an empty string as the default', async () => {
		const { child, emitted } = await field({ type: 'file', title: 'Poster', required: true, mimeTypes: ['image/png'] }, undefined)
		assert.equal(child.modelValue, '')
		assert.equal(child.label, 'Poster *')
		assert.deepEqual(child.mimeTypes, ['image/png'])
		assert.equal(emitted(77), 77)
	})

	it('passes a link and a text table through, with null as the default of a table', async () => {
		const link = await field({ type: 'link' }, { kind: 'url', url: 'https://example.org' })
		assert.deepEqual(link.child.modelValue, { kind: 'url', url: 'https://example.org' })
		assert.deepEqual(link.emitted({ kind: 'table', id: 2 }), { kind: 'table', id: 2 })
		const table = await field({ type: 'table' }, undefined)
		assert.equal(table.child.modelValue, null)
		assert.deepEqual(table.emitted({ rows: [] }), { rows: [] })
	})
})
