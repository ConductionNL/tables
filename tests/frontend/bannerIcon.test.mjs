/*!
 * SPDX-FileCopyrightText: 2027 Nextcloud GmbH and Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

import assert from 'node:assert/strict'
import { readFileSync } from 'node:fs'
import { describe, it } from 'node:test'
import { parse } from 'vue/compiler-sfc'
import { loadSfc } from './helpers/mountSfc.mjs'

const sfc = (path) => parse(readFileSync(new URL(path, import.meta.url), 'utf8')).descriptor
const banner = sfc('../../src/modules/grid/widgets/BannerWidget.vue')

// the layout helpers build URLs from the page
globalThis.window = globalThis.window ?? { location: { protocol: 'https:', host: 'cloud.example' }, _oc_webroot: '' }
const registry = Object.fromEntries(['BANNER', 'CARD_GRID', 'CONTAINER', 'DATA', 'LABEL', 'MAP', 'OBJECT_TABLE', 'RELATED_ROWS', 'STAGES', 'TABLES', 'TABS']
	.map(name => ['WIDGET_TYPE_' + name, name.toLowerCase()]))
const { component: gridWidget } = await loadSfc('src/modules/grid/GridWidget.vue', {
	'@nextcloud/l10n': { isRTL: () => false, translate: (app, text) => text },
	'@nextcloud/vue': stub => ({ NcActionButton: stub('NcActionButton'), NcActions: stub('NcActions'), NcActionSeparator: stub('NcActionSeparator') }),
	pinia: { mapActions: () => ({}), mapState: () => ({}) },
	'../../store/store.js': { useTablesStore: () => ({}) },
	'./widgetRegistry.js': { ...registry, AGGREGATE_WIDGET_TYPES: ['stat', 'chart'], getWidgetComponent: () => null },
})

/**
 * The props the grid widget hands to the component of a widget.
 *
 * @param {object} widget the widget
 * @return {object} the props
 */
function propsOf(widget) {
	const state = { widget, editable: false, nodes: {} }
	for (const name of ['hasHeading', 'sourceTitle']) {
		Object.defineProperty(state, name, { get: () => gridWidget.computed[name].call(state) })
	}
	return gridWidget.computed.componentProps.call(state)
}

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
		for (const type of ['banner', 'label']) {
			assert.equal(propsOf({ type, title: '', icon: 'star', settings: {} }).icon, 'star', type)
			assert.equal(propsOf({ type, title: 'Notice', icon: 'star', settings: {} }).icon, null, type)
		}
		assert.equal('icon' in propsOf({ type: 'text', title: '', icon: 'star', settings: {} }), false)
	})
})
