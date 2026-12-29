/**
 * SPDX-FileCopyrightText: 2026 Nextcloud GmbH and Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
import { columnToProperty, columnsToSchema, objectName } from '../../../src/shared/adapter/tablesSchema.js'

const columns = [
	{ id: 1, title: 'Name', type: 'text', subtype: 'line', mandatory: true },
	{ id: 2, title: 'Notes', type: 'text', subtype: 'rich', mandatory: false },
	{ id: 3, title: 'Amount', type: 'number', subtype: '', numberMin: 0, numberMax: null, mandatory: false },
	{ id: 4, title: 'Due', type: 'datetime', subtype: 'date', mandatory: false },
	{ id: 5, title: 'Status', type: 'selection', subtype: '', selectionOptions: [{ id: 7, label: 'Open' }, { id: 8, label: 'Done' }], mandatory: true },
	{ id: 6, title: 'Done', type: 'selection', subtype: 'check', mandatory: false },
	{ id: 9, title: 'Rating', type: 'number', subtype: 'stars', mandatory: false },
]

describe('columnsToSchema', () => {
	it('gives one property per column, keyed by its id, with the mandatory ones required', () => {
		const schema = columnsToSchema(columns)
		expect(Object.keys(schema.properties)).to.deep.equal(['1', '2', '3', '4', '5', '6', '9'])
		expect(schema.required).to.deep.equal(['1', '5'])
	})

	it('maps types and formats from the column type and subtype', () => {
		expect(columnToProperty(columns[0])).to.include({ type: 'string', title: 'Name' })
		expect(columnToProperty(columns[0])).not.to.have.property('format')
		expect(columnToProperty(columns[1])).to.include({ type: 'string', format: 'html' })
		expect(columnToProperty(columns[2])).to.include({ type: 'number', minimum: 0 })
		expect(columnToProperty(columns[2])).not.to.have.property('maximum')
		expect(columnToProperty(columns[3])).to.include({ type: 'string', format: 'date' })
		expect(columnToProperty(columns[5])).to.include({ type: 'boolean' })
		expect(columnToProperty(columns[6])).to.include({ type: 'integer', minimum: 0, maximum: 5 })
	})

	it('lists the options of a selection with their ids and labels', () => {
		expect(columnToProperty(columns[4]).oneOf).to.deep.equal([{ const: 7, title: 'Open' }, { const: 8, title: 'Done' }])
	})
})

describe('objectName', () => {
	it('reads the first one-line text column', () => {
		expect(objectName({ id: 12, data: [{ columnId: 1, value: ' Invoice 4 ' }] }, columns)).to.equal('Invoice 4')
	})

	it('falls back to the row id without a value or without a text column', () => {
		expect(objectName({ id: 12, data: [] }, columns)).to.equal('12')
		expect(objectName({ id: 13, data: [{ columnId: 3, value: 5 }] }, [columns[2]])).to.equal('13')
	})
})
