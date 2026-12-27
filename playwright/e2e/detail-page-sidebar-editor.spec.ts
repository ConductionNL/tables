/**
 * SPDX-FileCopyrightText: 2026 Nextcloud GmbH and Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

import { request as apiRequest } from '@playwright/test'
import { test, expect } from '../support/fixtures'
import type { TestUser } from '../support/api'

async function call(baseURL: string | undefined, user: TestUser, method: string, path: string, data?: unknown, ocs = true) {
	const context = await apiRequest.newContext({ baseURL })
	const res = await context.fetch(path, {
		method,
		headers: {
			...(ocs ? { 'OCS-APIRequest': 'true' } : {}),
			Accept: 'application/json',
			Authorization: 'Basic ' + Buffer.from(`${user.userId}:${user.password}`).toString('base64'),
		},
		data,
	})
	const body = await res.json()
	await context.dispose()
	return ocs ? body.ocs.data : body
}

test.describe('Detail page sidebar: the tabs a manager chooses', () => {
	test('a manager hides the activity tab and puts related rows first, with the keyboard', async ({ baseURL, userPage: { page, user } }) => {
		const api = '/ocs/v2.php/apps/tables/api/2'
		const ocs = (method: string, path: string, data?: unknown) => call(baseURL, user, method, api + path, data)

		const cases = await ocs('POST', '/tables', { title: 'Cases' })
		const subject = await ocs('POST', '/columns/text', { baseNodeId: cases.id, baseNodeType: 'table', title: 'Subject', subtype: 'line' })
		const light = await ocs('POST', `/tables/${cases.id}/rows`, { data: { [subject.id]: 'Broken street light' } })
		const documents = await ocs('POST', '/tables', { title: 'Documents' })
		const name = await ocs('POST', '/columns/text', { baseNodeId: documents.id, baseNodeType: 'table', title: 'Name', subtype: 'line' })
		const relation = await call(baseURL, user, 'POST', '/index.php/apps/tables/api/1/columns', {
			tableId: documents.id, title: 'Case', type: 'relation', mandatory: false, customSettings: { relationType: 'table', targetId: cases.id, labelColumn: subject.id },
		}, false)
		await ocs('POST', `/tables/${documents.id}/rows`, { data: { [name.id]: 'Photo of the light', [relation.id]: light.id } })
		const context = await ocs('POST', '/contexts', { name: 'Case app', iconName: 'equalizer', nodes: [{ id: cases.id, type: 0, permissions: 15 }, { id: documents.id, type: 0, permissions: 15 }] })
		const nodes = Object.values((await ocs('GET', `/contexts/${context.id}`)).nodes) as { id: number, node_id: number }[]
		const casePage = await ocs('POST', `/contexts/${context.id}/detail-pages`, { title: 'Case', nodeRelId: nodes.find(node => node.node_id === cases.id)!.id })

		await page.goto(`/index.php/apps/tables/#/application/${context.id}/page/${casePage.id}/row/${light.id}`)
		await page.locator('[data-cy="detailPageSidebarEditor"]').click()
		const editor = page.locator('[data-cy="detailSidebarEditor"]')
		await editor.getByRole('button', { name: 'Move Related rows up' }).focus()
		await page.keyboard.press('Enter')
		// The switch's input is visually hidden behind its label, so the label is what a user clicks.
		await editor.getByText('Activity', { exact: true }).click()
		await expect(editor.getByRole('checkbox', { name: 'Activity' })).not.toBeChecked()
		await editor.locator('[data-cy="detailSidebarSave"]').click()
		await expect(editor).toHaveCount(0)

		const saved = await ocs('GET', `/contexts/${context.id}/pages/${casePage.id}`)
		expect(saved.sidebar.map((tab: { tab: string, visible: boolean }) => [tab.tab, tab.visible])).toEqual([['relations', true], ['files', true], ['activity', false]])

		await page.locator('[data-cy="detailPageActivity"]').click()
		const sidebar = page.locator('[data-cy="detailRowSidebar"]')
		await expect(sidebar.locator('[data-cy="rowRelation"]')).toHaveText(['Photo of the light'])
		await expect(sidebar.getByRole('tab', { name: 'Activity' })).toHaveCount(0)
	})

	test('a tab may only read columns of the table of the page', async ({ baseURL, userPage: { user } }) => {
		const api = '/ocs/v2.php/apps/tables/api/2'
		const table = await call(baseURL, user, 'POST', api + '/tables', { title: 'Items' })
		const other = await call(baseURL, user, 'POST', api + '/tables', { title: 'Other' })
		const foreign = await call(baseURL, user, 'POST', api + '/columns/text', { baseNodeId: other.id, baseNodeType: 'table', title: 'Elsewhere', subtype: 'line' })
		const context = await call(baseURL, user, 'POST', api + '/contexts', { name: 'Items app', iconName: 'equalizer', nodes: [{ id: table.id, type: 0, permissions: 15 }] })
		const nodes = Object.values((await call(baseURL, user, 'GET', api + `/contexts/${context.id}`)).nodes) as { id: number }[]
		const detailPage = await call(baseURL, user, 'POST', api + `/contexts/${context.id}/detail-pages`, { title: 'Item', nodeRelId: nodes[0].id })

		const requestContext = await apiRequest.newContext({ baseURL })
		const res = await requestContext.fetch(api + `/contexts/${context.id}/pages/${detailPage.id}/sidebar`, {
			method: 'PUT',
			headers: { 'OCS-APIRequest': 'true', Accept: 'application/json', Authorization: 'Basic ' + Buffer.from(`${user.userId}:${user.password}`).toString('base64') },
			data: { tabs: [{ tab: 'relations', columnIds: [foreign.id] }] },
		})
		expect(res.status()).toBe(400)
		await requestContext.dispose()
	})
})
