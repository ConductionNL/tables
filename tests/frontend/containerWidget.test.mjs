/*!
 * SPDX-FileCopyrightText: 2027 Nextcloud GmbH and Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

import assert from 'node:assert/strict'
import { describe, it } from 'node:test'
import { loadSfc, render } from './helpers/mountSfc.mjs'

/**
 * Renders a container whose grid holds the given layout items.
 *
 * @param {Array} layout the layout items inside the container
 * @param {boolean} editable whether the page is edited
 * @return {Promise<{html: string, rendered: Array, added: Array}>} what it rendered and the add calls
 */
async function container(layout, editable) {
	const { component, rendered } = await loadSfc('src/modules/grid/widgets/ContainerWidget.vue', {
		'@nextcloud/l10n': { translate: (app, text) => text },
		'@nextcloud/vue': stub => ({ NcButton: stub('NcButton'), NcEmptyContent: stub('NcEmptyContent') }),
		'vue-material-design-icons/Plus.vue': stub => stub('Plus'),
	})
	const added = []
	const grid = { shownLayout: () => layout, addToTab: (widget, tab) => added.push([widget.key, tab]) }
	const app = { ...component, provide() { return { ...component.provide.call(this) } } }
	const html = await render({ components: { Container: app }, provide: { gridLevel: grid }, template: '<Container :widget="widget" :editable="editable" />', data: () => ({ widget: { key: 'w1' }, editable }) }, {})
	return { html, rendered, added }
}

const names = rendered => rendered.map(entry => entry.name)

describe('ContainerWidget', () => {
	it('shows the empty state with an add button in its action slot while edited', async () => {
		const { rendered, added } = await container([], true)
		assert.deepEqual(names(rendered), ['NcEmptyContent', 'NcButton', 'Plus'])
		assert.equal(rendered[0].props.name, 'Add widgets to this container.')
		rendered[1].props.onClick()
		assert.deepEqual(added, [['w1', null]])
	})

	it('shows the empty state without a button when viewed', async () => {
		const { rendered } = await container([], false)
		assert.deepEqual(names(rendered), ['NcEmptyContent'])
		assert.equal(rendered[0].props.name, 'This container is empty.')
	})

	it('shows only its grid when filled, with no add button taking a row', async () => {
		for (const editable of [true, false]) {
			const { rendered } = await container([{ widgetId: 'w2' }], editable)
			assert.deepEqual(names(rendered), ['GridLevel'], String(editable))
			assert.equal(rendered[0].props.parentKey, 'w1')
		}
	})
})
