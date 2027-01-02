/*!
 * SPDX-FileCopyrightText: 2027 Nextcloud GmbH and Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

import assert from 'node:assert/strict'
import { readFileSync } from 'node:fs'
import { describe, it } from 'node:test'
import { parse } from 'vue/compiler-sfc'

const source = readFileSync(new URL('../../src/shared/components/ncTable/partials/TableCellJson.vue', import.meta.url), 'utf8')
const { descriptor } = parse(source)

const findByClass = (node, className) => {
	if (node.props?.some(prop => prop.name === 'class' && prop.value?.content === className)) {
		return node
	}
	for (const child of node.children ?? []) {
		const found = findByClass(child, className)
		if (found) {
			return found
		}
	}
	return null
}

const keydownHandlers = (node) => node.props
	.filter(prop => prop.name === 'on' && prop.arg?.content === 'keydown')
	.map(prop => ({ modifiers: prop.modifiers.map(modifier => modifier.content ?? modifier), handler: prop.exp?.content }))

describe('TableCellJson keyboard', () => {
	const value = findByClass(descriptor.template.ast, 'cell-json__value')

	it('starts editing on Enter', () => {
		assert.ok(keydownHandlers(value).some(h => h.modifiers.includes('enter') && h.handler === 'startEditing'))
	})

	it('starts editing on Space, as a button does', () => {
		assert.ok(keydownHandlers(value).some(h => h.modifiers.includes('space') && h.handler === 'startEditing'))
	})
})
