/*!
 * SPDX-FileCopyrightText: 2027 Nextcloud GmbH and Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

import assert from 'node:assert/strict'
import { describe, it } from 'node:test'
import { loadSfc } from './helpers/mountSfc.mjs'

const l10n = { translate: (app, text) => text, translatePlural: (app, one, many, count) => (count === 1 ? one : many).replace('%n', count), isRTL: () => false }
// GridPage uses the global t() and n() that Nextcloud provides on every page
globalThis.t = l10n.translate
globalThis.n = l10n.translatePlural

const vueComponents = stub => new Proxy({}, { get: (target, name) => stub(String(name)) })
const icon = stub => stub('Icon')

/**
 * GridPage with the confirmation dialog answered by the test.
 *
 * @param {Function} showConfirmation answers the confirmation
 * @return {Promise<object>} the component
 */
async function gridPage(showConfirmation) {
	const icons = Object.fromEntries(['Check', 'PencilOutline', 'Plus', 'TextBoxEditOutline', 'TrashCanOutline', 'ViewDashboardOutline'].map(name => [`vue-material-design-icons/${name}.vue`, icon]))
	const { component } = await loadSfc('src/modules/grid/GridPage.vue', {
		...icons,
		'@nextcloud/vue': vueComponents,
		'@nextcloud/dialogs': { showConfirmation, showError: () => {}, showSuccess: () => {} },
		'@nextcloud/axios': { default: {} },
		'@nextcloud/router': { generateOcsUrl: url => url },
		'@nextcloud/l10n': l10n,
		'vue-router': { onBeforeRouteLeave: () => {}, onBeforeRouteUpdate: () => {} },
		pinia: { mapActions: () => ({}), mapState: () => ({}) },
		'../../store/store.js': { useTablesStore: () => ({}) },
		'./widgetRegistry.js': { WIDGET_TYPE_DATA: 'data', WIDGET_TYPE_PAGE_FILTER: 'pagefilter' },
	})
	return component
}

/**
 * Removes the container w1, which holds w2, from a draft that also has w3 on the page.
 *
 * @param {Function} showConfirmation answers the confirmation
 * @return {Promise<{keys: Array<string>, asked: number}>} the widgets left in the draft and how often it asked
 */
async function removeContainer(showConfirmation) {
	let asked = 0
	const component = await gridPage(async (options) => {
		asked++
		assert.equal(options.text, 'The widget inside it is removed too.')
		return showConfirmation()
	})
	const item = (widgetId, gridY) => ({ widgetId, gridX: 0, gridY, gridWidth: 6, gridHeight: 1 })
	const page = {
		draftGrid: {
			widgets: [{ key: 'w1', type: 'container' }, { key: 'w2', type: 'text', parentKey: 'w1' }, { key: 'w3', type: 'text' }],
			layout: [item('w1', 0), item('w2', 0), item('w3', 4)],
		},
		focusLater: () => {},
		$refs: {},
	}
	for (const [name, method] of Object.entries(component.methods)) {
		page[name] ??= method.bind(page)
	}
	await page.removeWidget(page.draftGrid.widgets[0])
	return { keys: page.draftGrid.widgets.map(widget => widget.key), layout: page.draftGrid.layout.map(entry => entry.widgetId), asked }
}

describe('GridPage removing a container that holds widgets', () => {
	it('removes the container with its widgets when the user confirms', async () => {
		const { keys, layout, asked } = await removeContainer(async () => true)
		assert.equal(asked, 1)
		assert.deepEqual(keys, ['w3'])
		assert.deepEqual(layout, ['w3'])
	})

	it('keeps everything when the user declines', async () => {
		const { keys, layout } = await removeContainer(async () => false)
		assert.deepEqual(keys, ['w1', 'w2', 'w3'])
		assert.deepEqual(layout, ['w1', 'w2', 'w3'])
	})

	it('keeps everything when the user closes the dialog', async () => {
		const { keys } = await removeContainer(async () => { throw new Error('closed') })
		assert.deepEqual(keys, ['w1', 'w2', 'w3'])
	})
})

describe('AddWidget Escape', () => {
	/**
	 * @param {object} event the key press
	 * @return {Promise<Array>} what the dialog emitted
	 */
	async function escape(event) {
		const { component } = await loadSfc('src/modules/modals/AddWidget.vue', {
			'@nextcloud/vue': vueComponents,
			'@nextcloud/l10n': l10n,
			pinia: { mapActions: () => ({}), mapState: () => ({}) },
			'vue-material-design-icons/Check.vue': icon,
			'../../store/store.js': { useTablesStore: () => ({}) },
			'../../store/data.js': { useDataStore: () => ({}) },
			'../grid/widgetRegistry.js': { WIDGET_TYPE_CONTAINER: 'container', WIDGET_TYPE_ROW: 'row', WIDGET_TYPE_TABS: 'tabs', getWidgetComponent: () => null },
		})
		const emitted = []
		component.methods.onEscape.call({ $emit: (...args) => emitted.push(args) }, event)
		return emitted
	}
	const inside = expanded => ({ closest: selector => (expanded && selector === '[aria-expanded="true"]' ? {} : null) })

	it('lets an open list close first and keeps the dialog', async () => {
		assert.deepEqual(await escape({ defaultPrevented: false, target: inside(true) }), [])
	})

	it('keeps the dialog when a field already handled the key', async () => {
		assert.deepEqual(await escape({ defaultPrevented: true, target: inside(false) }), [])
	})

	it('discards the draft from a text field or a closed list', async () => {
		assert.deepEqual(await escape({ defaultPrevented: false, target: inside(false) }), [['close']])
	})
})
