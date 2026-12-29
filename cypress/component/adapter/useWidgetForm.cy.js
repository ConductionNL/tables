/**
 * SPDX-FileCopyrightText: 2026 Nextcloud GmbH and Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
import { useWidgetForm } from '../../../src/shared/adapter/useWidgetForm.js'

const widgetTypes = [
	{ type: 'header', hasSource: false, settings: { heading: { type: 'string', default: '' }, textAlign: { type: 'enum', default: 'start' } } },
	{ type: 'data', hasSource: true, settings: { pageSize: { type: 'enum', default: '50' } } },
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
})
