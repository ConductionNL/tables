/**
 * SPDX-FileCopyrightText: 2026 Nextcloud GmbH and Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
import { useWidgetForm } from '../../../src/shared/adapter/useWidgetForm.js'

const widgetTypes = [
	{ type: 'header', hasSource: false, settings: { heading: { type: 'string', default: '' }, textAlign: { type: 'enum', default: 'start' } } },
	{ type: 'data', hasSource: true, settings: { pageSize: { type: 'enum', default: '50' } } },
	{ type: 'tabs', hasSource: false, settings: { tabs: { type: 'tabs', default: [] } } },
]

describe('useWidgetForm', () => {
	it('starts a type with its own defaults', () => {
		const form = useWidgetForm(widgetTypes)
		form.setType('header')
		expect(form.settings).to.deep.equal({ heading: '', textAlign: 'start' })
	})

	it('drops the fields of the previous type when the type switches', () => {
		const form = useWidgetForm(widgetTypes)
		form.setType('header')
		form.settings.heading = 'Welcome'
		form.setType('data')
		expect(form.settings).to.deep.equal({ pageSize: '50' })
	})

	it('drops the source when the new type has none', () => {
		const form = useWidgetForm(widgetTypes)
		form.setType('data')
		form.source = { nodeRelId: 3 }
		form.setType('header')
		expect(form.source).to.equal(null)
	})

	it('prefills a stored widget and keeps only the settings its type knows', () => {
		const form = useWidgetForm(widgetTypes)
		form.prefill({ type: 'data', title: 'Open items', source: { nodeRelId: 3 }, settings: { pageSize: '25', stale: true } })
		expect(form.toWidget()).to.deep.equal({ type: 'data', title: 'Open items', source: { nodeRelId: 3 }, settings: { pageSize: '25' } })
	})

	it('gives every form its own copy of a list default', () => {
		const first = useWidgetForm(widgetTypes)
		const second = useWidgetForm(widgetTypes)
		first.setType('tabs')
		second.setType('tabs')
		first.settings.tabs.push({ title: 'Overview' })
		expect(second.settings.tabs).to.deep.equal([])
		expect(widgetTypes[2].settings.tabs.default).to.deep.equal([])
	})

	it('edits a copy of a prefilled list, not the stored widget', () => {
		const stored = { type: 'tabs', settings: { tabs: [{ title: 'Overview' }] } }
		const form = useWidgetForm(widgetTypes)
		form.prefill(stored)
		form.settings.tabs.push({ title: 'History' })
		expect(stored.settings.tabs).to.deep.equal([{ title: 'Overview' }])
	})
})
