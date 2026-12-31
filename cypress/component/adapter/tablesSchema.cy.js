/**
 * SPDX-FileCopyrightText: 2026 Nextcloud GmbH and Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
import { columnToProperty, columnsToSchema, objectName, titleColumn } from '../../../src/shared/adapter/tablesSchema.js'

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

	it('points a relation column at its target table or view', () => {
		const relation = { id: 10, title: 'Client', type: 'relation', subtype: '', customSettings: { relationType: 'table', targetId: 4, labelColumn: 12 } }
		expect(columnToProperty(relation)).to.include({ type: 'integer', $ref: 'table/4' })
		expect(columnToProperty({ ...relation, customSettings: JSON.stringify({ relationType: 'view', targetId: 6 }) })).to.include({ $ref: 'view/6' })
		expect(columnToProperty({ ...relation, customSettings: {} })).not.to.have.property('$ref')
	})

	it('lists the options of a selection with their ids and labels', () => {
		expect(columnToProperty(columns[4]).oneOf).to.deep.equal([{ const: 7, title: 'Open' }, { const: 8, title: 'Done' }])
	})
})

describe('titleColumn', () => {
	it('takes the card title source of the view', () => {
		expect(titleColumn(columns, { cardTitleSource: 3 })).to.equal(columns[2])
	})

	it('takes the second column without a source, or with a source that is not among the columns', () => {
		expect(titleColumn(columns)).to.equal(columns[1])
		expect(titleColumn(columns, { cardTitleSource: 99 })).to.equal(columns[1])
	})

	it('takes the only column of a one-column source, and none of an empty one', () => {
		expect(titleColumn([columns[0]])).to.equal(columns[0])
		expect(titleColumn([])).to.equal(null)
	})
})

describe('objectName', () => {
	// The default title column is the second one
	const named = [columns[6], columns[0]]

	it('reads the title column, trimmed', () => {
		expect(objectName({ id: 12, data: [{ columnId: 1, value: ' Invoice 4 ' }] }, named)).to.equal('Invoice 4')
	})

	it('reads the card title source of the view before the default column', () => {
		const row = { id: 12, data: [{ columnId: 1, value: 'Invoice 4' }, { columnId: 3, value: 250 }] }
		expect(objectName(row, columns, { cardTitleSource: 3 })).to.equal('250')
		expect(objectName(row, columns, { cardTitleSource: 1 })).to.equal('Invoice 4')
	})

	it('uses the display value of a parsed column, as the card does', () => {
		const status = { id: 5, getValueString: cell => (cell.value === 7 ? 'Open' : '') }
		expect(objectName({ id: 12, data: [{ columnId: 5, value: 7 }] }, [status])).to.equal('Open')
	})

	it('falls back to the row id without a value or without columns', () => {
		expect(objectName({ id: 12, data: [] }, named)).to.equal('12')
		expect(objectName({ id: 13, data: [{ columnId: 1, value: '  ' }] }, named)).to.equal('13')
		expect(objectName({ id: 14, data: [] }, [])).to.equal('14')
	})
})
