/*!
 * SPDX-FileCopyrightText: 2027 Nextcloud GmbH and Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

import assert from 'node:assert/strict'
import { readFileSync } from 'node:fs'
import { describe, it } from 'node:test'
import { parse } from 'vue/compiler-sfc'

const source = readFileSync(new URL('../../src/modules/main/partials/ColumnTypeSelection.vue', import.meta.url), 'utf8')
const { descriptor } = parse(source)
const select = descriptor.template.ast.children.find(node => node.tag === 'NcSelect')

const slot = (name) => select.children.find(node => node.tag === 'template'
	&& node.props.some(prop => prop.name === 'slot' && prop.arg?.content === name))

// the column type ids a slot renders an icon for, read from its v-if="props.id === '…'" conditions
const iconIds = (node) => {
	const ids = []
	const visit = (child) => {
		const condition = child.props?.find(prop => prop.name === 'if')?.exp?.content ?? ''
		const match = condition.match(/props\.id === '([^']+)'/)
		if (match && /Icon$/.test(child.tag)) {
			ids.push(match[1])
		}
		for (const grandChild of child.children ?? []) {
			visit(grandChild)
		}
	}
	visit(node)
	return ids.sort()
}

describe('ColumnTypeSelection icons', () => {
	it('shows the same icon for the selected type as for its option', () => {
		assert.deepEqual(iconIds(slot('selected-option')), iconIds(slot('option')))
	})

	it('shows the contact icon for a selected contact column type', () => {
		assert.ok(iconIds(slot('selected-option')).includes('text-contact'))
	})
})
