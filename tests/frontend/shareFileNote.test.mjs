/*!
 * SPDX-FileCopyrightText: 2027 Nextcloud GmbH and Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

import assert from 'node:assert/strict'
import { readFileSync } from 'node:fs'
import { describe, it } from 'node:test'
import { parse } from 'vue/compiler-sfc'
import { hasFileColumn } from '../../src/shared/utils/columnUtils.js'

const templateOf = (path) => parse(readFileSync(new URL(path, import.meta.url), 'utf8')).descriptor.template.ast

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

describe('hasFileColumn', () => {
	it('finds a file column among others', () => {
		assert.equal(hasFileColumn([{ type: 'text' }, { type: 'file' }]), true)
	})

	it('answers false without a file column or without columns', () => {
		assert.equal(hasFileColumn([{ type: 'text' }, { type: 'number' }]), false)
		assert.equal(hasFileColumn([]), false)
		assert.equal(hasFileColumn(null), false)
	})
})

describe('the share sidebar of a table or view', () => {
	const note = find(templateOf('../../src/modules/sidebar/sections/SidebarSharing.vue'), node => node.tag === 'NcNoteCard')

	it('shows the note that sharing does not share the files', () => {
		assert.ok(note, 'SidebarSharing renders a note card')
		assert.match(note.props.find(prop => prop.name === 'if')?.exp?.content ?? '', /FileColumn/)
		assert.match(JSON.stringify(note.children), /does not share the files/)
	})
})
