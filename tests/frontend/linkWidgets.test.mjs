/*!
 * SPDX-FileCopyrightText: 2027 Nextcloud GmbH and Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

import assert from 'node:assert/strict'
import { describe, it } from 'node:test'
import { loadSfc, render } from './helpers/mountSfc.mjs'

const GONE = 'What this link opened is gone. Choose what it opens now.'

const store = {
	activeContextId: 3,
	getContext: () => ({ pages: { 8: { id: 8, slug: 'requests', title: 'Requests' }, 9: { id: 9, slug: 'start', title: '' } } }),
	tables: [{ id: 11, title: 'Clients', emoji: '👥' }],
	views: [{ id: 12, title: 'Open clients', emoji: '' }],
}

const stubs = {
	'@nextcloud/l10n': { translate: (app, text) => text },
	'@nextcloud/vue': stub => Object.fromEntries(['NcButton', 'NcIconSvgWrapper', 'NcListItem', 'NcSelect', 'NcTextField'].map(name => [name, stub(name)])),
	pinia: { mapState: (useStore, keys) => Object.fromEntries(keys.map(key => [key, () => store[key]])) },
	'../../../store/store.js': { useTablesStore: () => store },
	'../../store/store.js': { useTablesStore: () => store },
	'../../../shared/components/ncIconPicker/mixins/svgHelper.js': { default: { methods: { getContextIcon: async () => null } } },
	'../../../shared/components/ncVue/NcCard.vue': stub => stub('NcCard'),
}

const broken = { kind: 'table', target: '21', broken: true }
const props = (rendered, name) => rendered.filter(entry => entry.name === name).map(entry => entry.props)

describe('TileWidget', () => {
	it('renders through the NcCard copy with label, description, icon and link', async () => {
		const { component, rendered } = await loadSfc('src/modules/grid/widgets/TileWidget.vue', stubs)
		await render(component, { settings: { heading: 'Clients', text: 'Everyone we work for', link: { kind: 'table', target: '11' } } })
		const [card] = props(rendered, 'NcCard')
		assert.equal(card.label, 'Clients')
		assert.equal(card.description, 'Everyone we work for')
		assert.deepEqual(card.to, '/table/11')
		assert.equal(card.href, undefined)
	})

	it('opens a web address in a new tab', async () => {
		const { component, rendered } = await loadSfc('src/modules/grid/widgets/TileWidget.vue', stubs)
		await render(component, { settings: { heading: 'Site', link: { kind: 'url', target: 'https://example.org' } } })
		const [card] = props(rendered, 'NcCard')
		assert.equal(card.href, 'https://example.org/')
		assert.equal(card.target, '_blank')
	})

	it('says a broken link is gone while the page is edited', async () => {
		const { component } = await loadSfc('src/modules/grid/widgets/TileWidget.vue', stubs)
		assert.match(await render(component, { editable: true, settings: { heading: 'Old', link: broken } }), new RegExp(GONE))
		assert.doesNotMatch(await render(component, { settings: { heading: 'Old', link: broken } }), /gone/)
	})
})

describe('LinksWidget and QuickLinksWidget', () => {
	for (const [path, name] of [['src/modules/grid/widgets/LinksWidget.vue', 'NcListItem'], ['src/modules/grid/widgets/QuickLinksWidget.vue', 'NcButton']]) {
		it(`marks a broken item in edit mode and leaves it out otherwise: ${path}`, async () => {
			const items = [{ label: 'Clients', link: { kind: 'table', target: '11' } }, { label: 'Removed', link: broken }]
			const edited = await loadSfc(path, stubs)
			const html = await render(edited.component, { editable: true, settings: { items } })
			assert.equal(props(edited.rendered, name).length, 1)
			assert.match(html, new RegExp('Removed</span> ' + GONE))

			const viewed = await loadSfc(path, stubs)
			const viewedHtml = await render(viewed.component, { settings: { items } })
			assert.equal(props(viewed.rendered, name).length, 1)
			assert.doesNotMatch(viewedHtml, /Removed|gone/)
		})
	}
})

describe('LinkEditor', () => {
	/**
	 * @param {object} link the link the editor edits
	 * @return {Promise<{html: string, selects: Array, fields: Array, emitted: Array}>} what it rendered and emits
	 */
	async function editor(link) {
		const { component, rendered } = await loadSfc('src/modules/grid/LinkEditor.vue', stubs)
		const emitted = []
		const html = await render(component, { label: 'Opens', modelValue: link, 'onUpdate:modelValue': value => emitted.push(value) })
		return { html, selects: props(rendered, 'NcSelect'), fields: props(rendered, 'NcTextField'), emitted }
	}

	it('clears the target when the kind changes and offers a page picker', async () => {
		const { selects, emitted } = await editor({ kind: 'url', target: 'https://example.org' })
		selects[0]['onUpdate:modelValue']({ value: 'page' })
		assert.deepEqual(emitted, [{ kind: 'page', target: '' }])

		const page = await editor({ kind: 'page', target: '' })
		assert.equal(page.fields.length, 0)
		assert.deepEqual(page.selects[1].options, [{ value: 'requests', label: 'Requests' }, { value: 'start', label: 'start' }])
		assert.equal(page.selects[1].modelValue, null)
		page.selects[1]['onUpdate:modelValue']({ value: 'requests' })
		assert.deepEqual(page.emitted, [{ kind: 'page', target: 'requests' }])
	})

	it('picks a table or a view by id and keeps a stored target it does not know', async () => {
		const table = await editor({ kind: 'table', target: 11 })
		assert.deepEqual(table.selects[1].options, [{ value: '11', label: '👥 Clients' }])
		assert.deepEqual(table.selects[1].modelValue, { value: '11', label: '👥 Clients' })

		const view = await editor({ kind: 'view', target: '99' })
		assert.deepEqual(view.selects[1].options, [{ value: '12', label: 'Open clients' }])
		assert.deepEqual(view.selects[1].modelValue, { value: '99', label: '99' })
	})

	it('types a web address', async () => {
		const { fields, emitted } = await editor({ kind: 'url', target: 'https://example.org' })
		assert.equal(fields[0].type, 'url')
		fields[0]['onUpdate:modelValue']('https://example.com')
		assert.deepEqual(emitted, [{ kind: 'url', target: 'https://example.com' }])
	})

	it('says a broken link is gone until another target is chosen', async () => {
		const { html, selects, emitted } = await editor(broken)
		assert.match(html, new RegExp(GONE))
		selects[1]['onUpdate:modelValue']({ value: '11' })
		assert.deepEqual(emitted, [{ kind: 'table', target: '11' }])
	})
})
