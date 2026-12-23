/**
 * SPDX-FileCopyrightText: 2026 Nextcloud GmbH and Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

// The export that tests/unit/JsonSchema/TableSchemaExporterTest.php produces for its fixture table,
// and the rows of that table as the object shape returns them (tests/unit/JsonSchema/TableSchemaRowsTest.php).

import assert from 'node:assert/strict'
import { readFileSync } from 'node:fs'
import { describe, it } from 'node:test'
import Ajv2020 from 'ajv/dist/2020.js'

const schema = JSON.parse(readFileSync(new URL('../formats/table-schema-export.json', import.meta.url), 'utf8'))
const serializedRows = JSON.parse(readFileSync(new URL('../formats/table-schema-rows.json', import.meta.url), 'utf8'))
// x-tables-* keywords are annotations, and formats such as nl.bsn are not JSON Schema's to check
const ajv = new Ajv2020({ strict: false, validateFormats: false })

const row = {
	name: 'Jane Doe',
	email: 'jane@example.org',
	website: { title: 'Example', url: 'https://example.org', providerId: 'url' },
	revenue: 1250.5,
	employees: 12,
	rating: 4,
	status: 2,
	sectors: [1, 2],
	active: true,
	last_contact: '2026-10-16T14:30:00+02:00',
	since: '2026-01-01',
	call_at: '09:30',
	owner: [{ id: 'alice', type: 0 }],
	contact: 5,
	nickname: 'JD',
}

describe('exported table schema', () => {
	it('is valid against the JSON Schema 2020-12 meta-schema', () => {
		assert.equal(ajv.validateSchema(schema), true, JSON.stringify(ajv.errors))
	})

	it('accepts every row the object shape returns, with its metadata', () => {
		const validate = ajv.compile(schema)
		for (const serialized of serializedRows) {
			assert.equal(validate(serialized), true, JSON.stringify(validate.errors))
		}
	})

	it('describes the metadata as read-only and does not require it', () => {
		assert.equal(schema.properties['@self'].readOnly, true)
		assert.equal(schema.required.includes('@self'), false)
	})

	it('refuses a relation given as a uuid instead of a row id', () => {
		assert.equal(ajv.compile(schema)({ ...row, contact: '0192a6e4-0000-7000-8000-000000000001' }), false)
	})

	it('accepts a row with a value for every column', () => {
		const validate = ajv.compile(schema)
		assert.equal(validate(row), true, JSON.stringify(validate.errors))
	})

	it('accepts null for a column that is not mandatory', () => {
		const validate = ajv.compile(schema)
		const empty = { ...row, notes: null, website: null, revenue: null, status: null, sectors: null, active: null, since: null, owner: null, contact: null, nickname: null }
		assert.equal(validate(empty), true, JSON.stringify(validate.errors))
	})

	it('refuses null for a mandatory column', () => {
		assert.equal(ajv.compile(schema)({ ...row, email: null }), false)
	})

	it('refuses an option id that is not in the column', () => {
		assert.equal(ajv.compile(schema)({ ...row, status: 9 }), false)
	})

	it('refuses a property that is no column', () => {
		assert.equal(ajv.compile(schema)({ ...row, alias: 'J' }), false)
	})

	it('refuses a row without a mandatory value', () => {
		const { email, ...withoutEmail } = row
		assert.equal(ajv.compile(schema)(withoutEmail), false)
	})
})
