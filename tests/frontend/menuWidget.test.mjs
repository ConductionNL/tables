/*!
 * SPDX-FileCopyrightText: 2027 Nextcloud GmbH and Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

import assert from 'node:assert/strict'
import { describe, it } from 'node:test'
import { loadSfc, render } from './helpers/mountSfc.mjs'

/**
 * The menu widget with the menu request answered by the test.
 *
 * @param {Function} get answers the menu request
 * @return {Promise<{component: object, rendered: Array}>} the component and the children it renders
 */
async function menuWidget(get) {
	return loadSfc('src/modules/grid/widgets/MenuWidget.vue', {
		'@nextcloud/axios': { default: { get } },
		'@nextcloud/router': { generateOcsUrl: url => url },
		'@nextcloud/l10n': { translate: (app, text) => text },
		'@nextcloud/vue': stub => Object.fromEntries(['NcActionButton', 'NcActionLink', 'NcActionRouter', 'NcActions', 'NcButton', 'NcEmptyContent', 'NcListItem'].map(name => [name, stub(name)])),
		'vue-material-design-icons/AccountGroupOutline.vue': stub => stub('AccountGroupOutline'),
		pinia: { mapState: () => ({ activeContextId: () => 7 }) },
		'../../../store/store.js': { useTablesStore: () => ({}) },
	})
}

/**
 * Runs the widget's load on a plain state and renders the widget in that state.
 *
 * @param {object} component the menu widget
 * @return {Promise<object>} the state after the load
 */
async function loaded(component) {
	const state = { ...component.data(), activeContextId: 7 }
	await component.methods.load.call(state)
	return state
}

const item = (id, displayTitle, parentId = null) => ({ id, displayTitle, parentId, target: parentId === null ? null : { pageId: id } })
const MENU_OF_GROUPS = [
	item(1, 'Registers'),
	item(2, 'Clients', 1),
	item(3, 'Projects', 1),
	item(4, 'Other'),
	item(5, 'Reports', 4),
]

describe('MenuWidget', () => {
	it('says the menu could not be loaded when the request fails, and logs the error', async () => {
		const failure = new Error('offline')
		const { component, rendered } = await menuWidget(async () => { throw failure })
		const logged = []
		const error = console.error
		console.error = (...args) => logged.push(args)
		try {
			const state = await loaded(component)
			assert.equal(state.failed, true)
			const withState = { ...component, data: () => state }
			await render(withState, { settings: {} })
			assert.deepEqual(rendered.map(child => child.props.name), ['The menu could not be loaded'])
		} finally {
			console.error = error
		}
		assert.ok(logged.some(args => args.includes(failure)))
	})

	it('still says an application without menu items has no menu', async () => {
		const { component, rendered } = await menuWidget(async () => ({ data: { ocs: { data: [] } } }))
		const state = await loaded(component)
		assert.equal(state.failed, false)
		await render({ ...component, data: () => state }, { settings: {} })
		assert.deepEqual(rendered.map(child => child.props.name), ['This application has no menu yet'])
	})
	it('shows a group with its items and keeps the menu when it is made only of groups', async () => {
		const { component, rendered } = await menuWidget(async () => ({ data: { ocs: { data: MENU_OF_GROUPS } } }))
		const state = await loaded(component)
		await render({ ...component, data: () => state }, { settings: {} })
		assert.deepEqual(rendered.map(child => child.props.name), ['Clients', 'Projects', 'Reports'])
	})

	it('shows only the group picked in the settings', async () => {
		const { component, rendered } = await menuWidget(async () => ({ data: { ocs: { data: MENU_OF_GROUPS } } }))
		const state = await loaded(component)
		await render({ ...component, data: () => state }, { settings: { group: 'Registers' } })
		assert.deepEqual(rendered.map(child => child.props.name), ['Clients', 'Projects'])
	})
})
