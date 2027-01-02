/*!
 * SPDX-FileCopyrightText: 2027 Nextcloud GmbH and Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

import assert from 'node:assert/strict'
import { readFileSync } from 'node:fs'
import { describe, it } from 'node:test'
import { parse } from 'vue/compiler-sfc'

const template = parse(readFileSync(new URL('../../src/modules/grid/widgets/DividerWidget.vue', import.meta.url), 'utf8')).descriptor.template.ast

const find = (node, test) => {
	if (test(node)) {
		return node
	}
	for (const child of node.children ?? []) {
		const found = find(child, test)
		if (found) {
			return found
		}
	}
	return null
}
const attribute = (node, name) => (node.props ?? []).find(prop => prop.type === 6 && prop.name === name)?.value?.content ?? null

describe('a divider with the empty space style', () => {
	const space = find(template, node => attribute(node, 'class') === 'divider-widget__space')

	it('is hidden from assistive technology', () => {
		assert.equal(attribute(space, 'aria-hidden'), 'true')
	})

	it('is not announced as a separator', () => {
		assert.equal(attribute(space, 'role'), null)
		assert.equal(attribute(space, 'aria-orientation'), null)
	})
})
