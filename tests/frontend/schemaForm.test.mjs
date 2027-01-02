/*!
 * SPDX-FileCopyrightText: 2027 Nextcloud GmbH and Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

import assert from 'node:assert/strict'
import { readFileSync } from 'node:fs'
import { describe, it } from 'node:test'
import { parse } from 'vue/compiler-sfc'

const sfc = (path) => parse(readFileSync(new URL(path, import.meta.url), 'utf8')).descriptor
const form = sfc('../../src/modules/grid/SchemaForm.vue')
const fileField = sfc('../../src/modules/grid/FileField.vue')

const findAll = (node, test, found = []) => {
	if (test(node)) {
		found.push(node)
	}
	for (const child of node.children ?? []) {
		findAll(child, test, found)
	}
	return found
}
const bound = (node, name) => (node.props ?? []).find(prop => prop.type === 7 && prop.name === 'bind' && prop.arg?.content === name)?.exp?.content ?? null
const condition = (node) => (node.props ?? []).find(prop => prop.type === 7 && (prop.name === 'if' || prop.name === 'else-if'))?.exp?.content ?? ''
// the body of a method of the component, up to the next member at the same indent
const method = (descriptor, name) => descriptor.script.content.match(new RegExp(`\\n\\t\\t(?:async )?${name}\\([^)]*\\) \\{\\n([\\s\\S]*?)\\n\\t\\t\\},?\\n`))?.[1] ?? ''

describe('the link address field of SchemaForm', () => {
	const urlField = findAll(form.template.ast, node => node.tag === 'NcTextField' && condition(node).includes("'url'"))[0]

	it('is a text input, so a path that starts with / is not marked invalid', () => {
		assert.ok(urlField)
		assert.doesNotMatch(bound(urlField, 'type') ?? '', /'url'/)
	})

	it('asks for the keyboard of an address, which has the slash', () => {
		assert.match(bound(urlField, 'inputmode') ?? '', /'url'/)
	})

	it('has no unused file actions style', () => {
		assert.doesNotMatch(form.styles.map(style => style.content).join('\n'), /&__file-actions/)
	})
})

describe('a required file field', () => {
	it('gets no star in its label text, so a screen reader does not read it', () => {
		const file = findAll(form.template.ast, node => node.tag === 'FileField')[0]
		assert.doesNotMatch(bound(file, 'label') ?? '', /\*/)
		assert.equal(bound(file, 'required'), '!!property.required')
	})

	it('marks the legend with a star that has an empty alternative text', () => {
		const style = fileField.styles.map(s => s.content).join('\n')
		assert.match(style, /content: ' \*' \/ ''/)
		const legend = findAll(fileField.template.ast, node => node.tag === 'legend')[0]
		assert.match(bound(legend, 'class') ?? '', /required/)
	})
})

describe('the fields spinner', () => {
	it('is settled by the newest request only', () => {
		const body = method(form, 'loadFields')
		assert.match(body, /loadLatest\(/)
		assert.doesNotMatch(body, /finally/)
	})
})
