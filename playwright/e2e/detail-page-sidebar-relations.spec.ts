/*!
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

test.describe('Detail page sidebar: related rows', () => {
	test('lists the rows that relate to the open row and opens one on its detail page', async ({ baseURL, userPage: { page, user } }) => {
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
		const photo = await ocs('POST', `/tables/${documents.id}/rows`, { data: { [name.id]: 'Photo of the light', [relation.id]: light.id } })
		await ocs('POST', `/tables/${documents.id}/rows`, { data: { [name.id]: 'Unrelated' } })

		const context = await ocs('POST', '/contexts', { name: 'Case app', iconName: 'equalizer', nodes: [{ id: cases.id, type: 0, permissions: 15 }, { id: documents.id, type: 0, permissions: 15 }] })
		const nodes = Object.values((await ocs('GET', `/contexts/${context.id}`)).nodes) as { id: number, node_id: number }[]
		const relOf = (tableId: number) => nodes.find(node => node.node_id === tableId)!.id
		const casePage = await ocs('POST', `/contexts/${context.id}/detail-pages`, { title: 'Case', nodeRelId: relOf(cases.id) })
		const documentPage = await ocs('POST', `/contexts/${context.id}/detail-pages`, { title: 'Document', nodeRelId: relOf(documents.id) })

		await page.goto(`/index.php/apps/tables/#/application/${context.id}/page/${casePage.id}/row/${light.id}`)
		await page.locator('[data-cy="detailPageActivity"]').click()
		const sidebar = page.locator('[data-cy="detailRowSidebar"]')
		await sidebar.getByRole('tab', { name: 'Related rows' }).click()
		await expect(sidebar.locator('[data-cy="rowRelationGroup"]')).toContainText('Case in Documents')
		await expect(sidebar.locator('[data-cy="rowRelation"]')).toHaveText(['Photo of the light'])

		await sidebar.locator('[data-cy="rowRelation"] a').first().click()
		await expect(page).toHaveURL(new RegExp(`/page/${documentPage.id}/row/${photo.id}$`))
	})

	test('hides the tab when the row has no related rows', async ({ baseURL, userPage: { page, user } }) => {
		const api = '/ocs/v2.php/apps/tables/api/2'
		const ocs = (method: string, path: string, data?: unknown) => call(baseURL, user, method, api + path, data)
		const table = await ocs('POST', '/tables', { title: 'Lonely' })
		const column = await ocs('POST', '/columns/text', { baseNodeId: table.id, baseNodeType: 'table', title: 'Title', subtype: 'line' })
		const row = await ocs('POST', `/tables/${table.id}/rows`, { data: { [column.id]: 'Alone' } })
		const context = await ocs('POST', '/contexts', { name: 'Lonely app', iconName: 'equalizer', nodes: [{ id: table.id, type: 0, permissions: 15 }] })
		const nodes = Object.values((await ocs('GET', `/contexts/${context.id}`)).nodes) as { id: number }[]
		const detailPage = await ocs('POST', `/contexts/${context.id}/detail-pages`, { title: 'Item', nodeRelId: nodes[0].id })

		await page.goto(`/index.php/apps/tables/#/application/${context.id}/page/${detailPage.id}/row/${row.id}`)
		await page.locator('[data-cy="detailPageActivity"]').click()
		const sidebar = page.locator('[data-cy="detailRowSidebar"]')
		await expect(sidebar.locator('[data-cy="rowActivity"]')).toBeVisible()
		await expect(sidebar.getByRole('tab', { name: 'Related rows' })).toHaveCount(0)
	})

	test('lists a row that points at the open row through a view of its table', async ({ baseURL, userPage: { page, user } }) => {
		const api = '/ocs/v2.php/apps/tables/api/2'
		const ocs = (method: string, path: string, data?: unknown) => call(baseURL, user, method, api + path, data)
		const v1 = (method: string, path: string, data?: unknown) => call(baseURL, user, method, '/index.php/apps/tables/api/1' + path, data, false)

		const cases = await ocs('POST', '/tables', { title: 'Cases' })
		const subject = await ocs('POST', '/columns/text', { baseNodeId: cases.id, baseNodeType: 'table', title: 'Subject', subtype: 'line' })
		const light = await ocs('POST', `/tables/${cases.id}/rows`, { data: { [subject.id]: 'Broken street light' } })
		const openCases = await v1('POST', `/tables/${cases.id}/views`, { title: 'Open cases' })
		await v1('PUT', `/views/${openCases.id}`, { data: { columns: JSON.stringify([subject.id]) } })
		const notes = await ocs('POST', '/tables', { title: 'Notes' })
		const text = await ocs('POST', '/columns/text', { baseNodeId: notes.id, baseNodeType: 'table', title: 'Note', subtype: 'line' })
		const relation = await v1('POST', '/columns', {
			tableId: notes.id, title: 'Open case', type: 'relation', mandatory: false, customSettings: { relationType: 'view', targetId: openCases.id, labelColumn: subject.id },
		})
		await ocs('POST', `/tables/${notes.id}/rows`, { data: { [text.id]: 'Called the council', [relation.id]: light.id } })

		const context = await ocs('POST', '/contexts', { name: 'Notes app', iconName: 'equalizer', nodes: [{ id: cases.id, type: 0, permissions: 15 }, { id: notes.id, type: 0, permissions: 15 }] })
		const nodes = Object.values((await ocs('GET', `/contexts/${context.id}`)).nodes) as { id: number, node_id: number }[]
		const casePage = await ocs('POST', `/contexts/${context.id}/detail-pages`, { title: 'Case', nodeRelId: nodes.find(node => node.node_id === cases.id)!.id })

		await page.goto(`/index.php/apps/tables/#/application/${context.id}/page/${casePage.id}/row/${light.id}`)
		await page.locator('[data-cy="detailPageActivity"]').click()
		const sidebar = page.locator('[data-cy="detailRowSidebar"]')
		await sidebar.getByRole('tab', { name: 'Related rows' }).click()
		await expect(sidebar.locator('[data-cy="rowRelationGroup"]')).toContainText('Open case in Notes')
		await expect(sidebar.locator('[data-cy="rowRelation"]')).toHaveText(['Called the council'])
	})
})
