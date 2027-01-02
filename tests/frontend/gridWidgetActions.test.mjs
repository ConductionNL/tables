/*!
 * SPDX-FileCopyrightText: 2027 Nextcloud GmbH and Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

import assert from 'node:assert/strict'
import { readFileSync } from 'node:fs'
import { describe, it } from 'node:test'
import { parse } from 'vue/compiler-sfc'

const template = parse(readFileSync(new URL('../../src/modules/grid/GridWidget.vue', import.meta.url), 'utf8')).descriptor.template.ast

const findAll = (node, test, found = []) => {
	if (test(node)) {
		found.push(node)
	}
	for (const child of node.children ?? []) {
		findAll(child, test, found)
	}
	return found
}
const directive = (node, name) => node.props?.find(prop => prop.type === 7 && prop.name === name)?.exp?.content ?? null

describe('GridWidget actions menu', () => {
	it('renders the arrange steps once, for edit mode and for the hide menu alike', () => {
		const steps = findAll(template, node => node.tag === 'NcActionButton' && /layoutSteps/.test(directive(node, 'for') ?? ''))
		assert.equal(steps.length, 1)
	})

	it('offers "Hide for me" only outside edit mode', () => {
		const hide = findAll(template, node => node.tag === 'NcActionButton'
			&& node.props.some(prop => prop.name === 'data-cy' && prop.value?.content === 'gridWidgetHide'))
		assert.equal(hide.length, 1)
		assert.equal(directive(hide[0], 'if'), '!editable')
	})
})
