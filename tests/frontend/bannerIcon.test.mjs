/*!
 * SPDX-FileCopyrightText: 2027 Nextcloud GmbH and Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

import assert from 'node:assert/strict'
import { readFileSync } from 'node:fs'
import { describe, it } from 'node:test'
import { parse } from 'vue/compiler-sfc'

const sfc = (path) => parse(readFileSync(new URL(path, import.meta.url), 'utf8')).descriptor
const banner = sfc('../../src/modules/grid/widgets/BannerWidget.vue')
const gridWidget = sfc('../../src/modules/grid/GridWidget.vue')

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

describe('the icon of a banner without a title', () => {
	it('renders in the icon slot of the note card', () => {
		const card = find(banner.template.ast, node => node.tag === 'NcNoteCard')
		const slot = card.children.find(node => node.tag === 'template'
			&& node.props.some(prop => prop.name === 'slot' && prop.arg?.content === 'icon'))
		assert.ok(slot, 'the note card has an icon slot')
		assert.ok(find(slot, node => node.tag === 'NamedIcon'), 'the slot shows the named icon')
	})

	it('is passed by the grid widget only when no title shows it', () => {
		assert.match(gridWidget.script.content, /\[WIDGET_TYPE_LABEL, WIDGET_TYPE_BANNER\]\.includes\(this\.widget\.type\)[\s\S]{0,200}icon: this\.hasHeading \? null : this\.widget\.icon/)
	})
})
