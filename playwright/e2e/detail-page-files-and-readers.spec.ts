/*!
 * SPDX-FileCopyrightText: 2026 Nextcloud GmbH and Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

import { request as apiRequest, type APIRequestContext } from '@playwright/test'
import { test, expect } from '../support/fixtures'
import { createRandomUser, ocsRequest, uploadFile, type TestUser } from '../support/api'
import { login } from '../support/login'

const API = '/ocs/v2.php/apps/tables/api/2'

async function fileId(request: APIRequestContext, user: TestUser, fileName: string): Promise<number> {
	const res = await request.fetch(`/remote.php/dav/files/${user.userId}/${fileName}`, {
		method: 'PROPFIND',
		headers: { Authorization: 'Basic ' + Buffer.from(`${user.userId}:${user.password}`).toString('base64'), Depth: '0', 'Content-Type': 'application/xml' },
		data: '<?xml version="1.0"?><d:propfind xmlns:d="DAV:" xmlns:oc="http://owncloud.org/ns"><d:prop><oc:fileid/></d:prop></d:propfind>',
	})
	const id = /<oc:fileid>(\d+)<\/oc:fileid>/.exec(await res.text())?.[1]
	if (!id) {
		throw new Error('No file id for ' + fileName)
	}
	return Number(id)
}

const json = async (response: { json: () => Promise<{ ocs: { data: unknown } }> }) => (await response.json()).ocs.data as Record<string, unknown> & { id: number }

test.describe('Detail page files and activity', () => {
	test('The sidebar has a Files tab with the file of the row, and Activity shows labels and names', async ({ userPage: { page, user } }) => {
		await uploadFile(page.request, user, 'contract.txt', 'text/plain', 'the signed contract')
		const file = await fileId(page.request, user, 'contract.txt')
		const table = await json(await ocsRequest(page.request, user, { method: 'POST', url: `${API}/tables?format=json`, data: { title: 'files cases' } }))
		const title = await json(await ocsRequest(page.request, user, { method: 'POST', url: `${API}/columns/text?format=json`, data: { baseNodeId: table.id, baseNodeType: 'table', title: 'Title', subtype: 'line' } }))
		const status = await json(await ocsRequest(page.request, user, {
			method: 'POST',
			url: `${API}/columns/selection?format=json`,
			data: { baseNodeId: table.id, baseNodeType: 'table', title: 'Status', selectionOptions: JSON.stringify([{ id: 1, label: 'Open' }, { id: 2, label: 'Closed' }]) },
		}))
		const attachment = await json(await ocsRequest(page.request, user, { method: 'POST', url: `${API}/columns/file?format=json`, data: { baseNodeId: table.id, baseNodeType: 'table', title: 'Attachment' } }))
		const row = await json(await ocsRequest(page.request, user, { method: 'POST', url: `${API}/tables/${table.id}/rows?format=json`, data: { data: { [title.id]: 'Roof', [status.id]: 1 } } }))
		await ocsRequest(page.request, user, { method: 'PUT', url: `${API}/tables/${table.id}/rows/${row.id}?format=json`, data: { data: [{ columnId: status.id, value: 2 }, { columnId: attachment.id, value: file }] } })
		const context = await json(await ocsRequest(page.request, user, { method: 'POST', url: `${API}/contexts?format=json`, data: { name: 'files app', iconName: 'star', description: '', nodes: [{ id: table.id, type: 0, permissions: 15 }] } }))
		const nodes = (await json(await ocsRequest(page.request, user, { method: 'GET', url: `${API}/contexts/${context.id}?format=json` }))).nodes as Record<string, unknown>
		const detail = await json(await ocsRequest(page.request, user, { method: 'POST', url: `${API}/applications/${context.id}/detail-pages?format=json`, data: { title: 'Case', nodeRelId: Number(Object.keys(nodes)[0]) } }))

		await page.goto(`/index.php/apps/tables/#/application/${context.id}/page/${detail.id}/row/${row.id}`)
		await expect(page.locator('[data-cy="detailPageRowTitle"]')).toHaveText('Roof', { timeout: 30000 })
		await page.locator('[data-cy="detailPageActivity"]').click()
		const sidebar = page.locator('[data-cy="detailRowSidebar"]')
		await sidebar.getByRole('tab', { name: 'Files' }).click()
		const shown = sidebar.locator('[data-cy="rowFile"]')
		await expect(shown).toHaveCount(1)
		await expect(shown).toContainText('contract.txt')
		await expect(shown.locator('a')).toHaveAttribute('href', new RegExp(`/f/${file}$`))

		await sidebar.getByRole('tab', { name: 'Activity' }).click()
		const activity = sidebar.locator('[data-cy="rowActivity"]')
		await expect(activity).toContainText('Open', { timeout: 30000 })
		await expect(activity).toContainText('Closed')
		await expect(activity).toContainText('contract.txt')
		await expect(activity).not.toContainText(String(file))
	})

	test('A reader opens a row of a list as values, without a form', async ({ browser, baseURL, userPage: { page, user: owner } }) => {
		const adminRequest = await apiRequest.newContext({ baseURL })
		const reader = await createRandomUser(adminRequest)
		await adminRequest.dispose()
		const table = await json(await ocsRequest(page.request, owner, { method: 'POST', url: `${API}/tables?format=json`, data: { title: 'reader cases' } }))
		const title = await json(await ocsRequest(page.request, owner, { method: 'POST', url: `${API}/columns/text?format=json`, data: { baseNodeId: table.id, baseNodeType: 'table', title: 'Title', subtype: 'line' } }))
		await ocsRequest(page.request, owner, { method: 'POST', url: `${API}/tables/${table.id}/rows?format=json`, data: { data: { [title.id]: 'Broken window' } } })
		const context = await json(await ocsRequest(page.request, owner, { method: 'POST', url: `${API}/contexts?format=json`, data: { name: 'reader app', iconName: 'star', description: '', nodes: [{ id: table.id, type: 0, permissions: 1 }] } }))
		const nodes = (await json(await ocsRequest(page.request, owner, { method: 'GET', url: `${API}/contexts/${context.id}?format=json` }))).nodes as Record<string, unknown>
		const listPage = await json(await ocsRequest(page.request, owner, { method: 'POST', url: `${API}/contexts/${context.id}/pages?format=json`, data: { title: 'List' } }))
		await ocsRequest(page.request, owner, {
			method: 'PATCH',
			url: `${API}/contexts/${context.id}/pages/${listPage.id}?format=json`,
			data: { version: 0, widgets: [{ type: 'objecttable', gridX: 0, gridY: 0, gridWidth: 12, gridHeight: 6, source: { nodeRelId: Number(Object.keys(nodes)[0]) }, settings: { columns: String(title.id) } }] },
		})
		const share = await page.request.post('/index.php/apps/tables/api/1/shares', {
			headers: { Authorization: 'Basic ' + Buffer.from(`${owner.userId}:${owner.password}`).toString('base64') },
			data: { nodeId: context.id, nodeType: 'context', receiver: reader.userId, receiverType: 'user', permissionRead: true, permissionCreate: false, permissionUpdate: false, permissionDelete: false, permissionManage: false },
		})
		expect(share.status()).toBe(200)

		const readerContext = await browser.newContext({ baseURL })
		const readerPage = await readerContext.newPage()
		await login(readerPage, reader)
		await readerPage.goto(`/index.php/apps/tables/#/application/${context.id}/page/${listPage.id}`)
		const row = readerPage.locator('[data-cy="objectTableRow"]').first()
		await expect(row).toContainText('Broken window', { timeout: 30000 })
		await row.focus()
		await readerPage.keyboard.press('Enter')
		const dialog = readerPage.locator('[data-cy="editRowModal"]')
		await expect(dialog.getByRole('heading', { name: 'Row', exact: true })).toBeVisible()
		await expect(dialog.locator('[data-cy="rowReadOnly"]')).toContainText('Broken window')
		await expect(dialog.getByRole('textbox')).toHaveCount(0)
		await readerContext.close()
	})
})
