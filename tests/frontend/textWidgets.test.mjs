/*!
 * SPDX-FileCopyrightText: 2027 Nextcloud GmbH and Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

import assert from 'node:assert/strict'
import { describe, it } from 'node:test'
import { loadSfc, render } from './helpers/mountSfc.mjs'

const l10n = { translate: (app, text) => text }
const router = { generateUrl: url => '/index.php' + url, getRootUrl: () => '' }

const store = {
	tables: [],
	views: [],
	activeContextId: 7,
	getContext: () => ({ pages: { 3: { id: 3, slug: 'intake' } } }),
}
const banner = () => loadSfc('src/modules/grid/widgets/BannerWidget.vue', {
	pinia: { mapState: (useStore, keys) => Object.fromEntries(keys.map(key => [key, () => store[key]])) },
	'../../../store/store.js': { useTablesStore: () => store },
	'@nextcloud/l10n': l10n,
	'@nextcloud/router': router,
	'@nextcloud/vue': stub => ({ NcButton: stub('NcButton'), NcNoteCard: stub('NcNoteCard') }),
})
const find = (rendered, name) => rendered.find(entry => entry.name === name)?.props

describe('BannerWidget', () => {
	it('builds an app link through generateUrl and opens it in the same tab', async () => {
		const { component, rendered } = await banner()
		await render(component, { settings: { heading: 'Notice', linkUrl: '/apps/tables/#/table/1', variant: 'warning' } })
		const button = find(rendered, 'NcButton')
		assert.equal(button.href, '/index.php/apps/tables/#/table/1')
		assert.equal(button.target, undefined)
		assert.equal(find(rendered, 'NcNoteCard').type, 'warning')
	})

	it('opens a page chosen by its slug inside the application', async () => {
		const { component, rendered } = await banner()
		await render(component, { settings: { heading: 'Start', link: { kind: 'page', target: 'intake' }, linkUrl: 'https://example.org/ignored' } })
		const button = find(rendered, 'NcButton')
		assert.equal(button.to, '/application/7/page/3')
		assert.equal(button.href, undefined)
		assert.equal(button.target, undefined)
	})

	it('shows no button when the chosen page is gone or the link is broken', async () => {
		const { component, rendered } = await banner()
		await render(component, { settings: { heading: 'Start', link: { kind: 'page', target: 'other' } } })
		await render(component, { settings: { heading: 'Start', link: { kind: 'page', target: '', broken: true } } })
		assert.equal(find(rendered, 'NcButton'), undefined)
	})

	it('opens an external link in a new tab without the opener', async () => {
		const { component, rendered } = await banner()
		await render(component, { settings: { linkUrl: 'https://example.org/a' } })
		const button = find(rendered, 'NcButton')
		assert.equal(button.href, 'https://example.org/a')
		assert.equal(button.target, '_blank')
		assert.equal(button.rel, 'noopener noreferrer')
	})

	it('falls back to the info variant, an empty heading and no button', async () => {
		const { component, rendered } = await banner()
		const html = await render(component, { settings: { variant: 'purple', heading: '  ' } })
		const card = find(rendered, 'NcNoteCard')
		assert.equal(card.type, 'info')
		assert.equal(card.heading, '')
		assert.equal(find(rendered, 'NcButton'), undefined)
		assert.doesNotMatch(html, /banner-widget__text/)
	})

	it('names an untitled banner while editing and labels the button Open', async () => {
		const { component, rendered } = await banner()
		const html = await render(component, { editable: true, settings: { text: 'Body', linkUrl: '/apps/files' } })
		assert.equal(find(rendered, 'NcNoteCard').heading, 'Untitled banner')
		assert.match(html, />Open</)
		assert.match(html, /Body/)
	})
})

describe('DividerWidget', () => {
	const divider = () => loadSfc('src/modules/grid/widgets/DividerWidget.vue', { '@nextcloud/l10n': l10n })

	it('draws a solid line for an unknown style and line style', async () => {
		const { component } = await divider()
		const html = await render(component, { settings: { style: 'zigzag', lineStyle: 'wavy' } })
		assert.match(html, /divider-widget--solid/)
		assert.match(html, /<hr class="divider-widget__line">/)
	})

	it('shows a heading between two lines with its line style', async () => {
		const { component } = await divider()
		const html = await render(component, { settings: { style: 'heading', heading: 'Part two', lineStyle: 'dashed' } })
		assert.match(html, /divider-widget--dashed/)
		assert.match(html, /aria-label="Part two"/)
		assert.match(html, /divider-widget__heading-text">Part two</)
	})

	it('names an untitled heading only while editing', async () => {
		const { component } = await divider()
		assert.match(await render(component, { editable: true, settings: { style: 'heading' } }), /Untitled divider/)
		assert.doesNotMatch(await render(component, { settings: { style: 'heading' } }), /Untitled divider|heading-text/)
	})

	it('leaves space without a line', async () => {
		const { component } = await divider()
		const html = await render(component, { settings: { style: 'space' } })
		assert.match(html, /divider-widget__space/)
		assert.doesNotMatch(html, /<hr/)
	})
})

describe('LabelWidget', () => {
	const label = () => loadSfc('src/modules/grid/widgets/LabelWidget.vue', { '@nextcloud/l10n': l10n })

	it('falls back to the normal size and the start alignment', async () => {
		const { component } = await label()
		const html = await render(component, { settings: { text: 'Hello', size: 'huge', textAlign: 'left' } })
		assert.match(html, /label-widget--normal/)
		assert.match(html, /justify-content:flex-start/)
		assert.match(html, /label-widget__text">Hello</)
	})

	it('applies a large size, a centred alignment and the icon at its size', async () => {
		const { component, rendered } = await label()
		const html = await render(component, { icon: 'star', settings: { text: 'Hi', size: 'large', textAlign: 'center' } })
		assert.match(html, /label-widget--large/)
		assert.match(html, /justify-content:center/)
		assert.deepEqual({ name: rendered[0].props.name, size: rendered[0].props.size }, { name: 'star', size: 28 })
	})

	it('names an untitled label only while editing', async () => {
		const { component } = await label()
		assert.match(await render(component, { editable: true, settings: { text: ' ' } }), /Untitled label/)
		assert.match(await render(component, { settings: {} }), /label-widget__text"><\/span>/)
	})
})
