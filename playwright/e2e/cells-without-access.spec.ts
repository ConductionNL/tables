/*!
 * SPDX-FileCopyrightText: 2026 Nextcloud GmbH and Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

import { request as apiRequest, type APIRequestContext } from '@playwright/test'
import { test, expect } from '../support/fixtures'
import { createRandomUser, ocsRequest, uploadFile, type TestUser } from '../support/api'
import { login } from '../support/login'
import { openContextEditModal } from '../support/commands'

const API = '/ocs/v2.php/apps/tables/api/2'

async function json(request: APIRequestContext, user: TestUser, options: Parameters<typeof ocsRequest>[2]) {
	return (await (await ocsRequest(request, user, options)).json()).ocs.data
}

async function putContact(request: APIRequestContext, user: TestUser, uid: string, name: string) {
	const res = await request.put(`/remote.php/dav/addressbooks/users/${user.userId}/contacts/${uid}.vcf`, {
		headers: { 'Content-Type': 'text/vcard; charset=utf-8', Authorization: 'Basic ' + Buffer.from(`${user.userId}:${user.password}`).toString('base64') },
		data: ['BEGIN:VCARD', 'VERSION:3.0', `UID:${uid}`, `FN:${name}`, 'END:VCARD', ''].join('\r\n'),
	})
	expect(res.status(), await res.text()).toBeLessThan(300)
}

async function fileIdOf(request: APIRequestContext, user: TestUser, fileName: string): Promise<number> {
	const res = await request.fetch(`/remote.php/dav/files/${user.userId}/${fileName}`, {
		method: 'PROPFIND',
		headers: { Authorization: 'Basic ' + Buffer.from(`${user.userId}:${user.password}`).toString('base64'), Depth: '0', 'Content-Type': 'application/xml' },
		data: '<?xml version="1.0"?><d:propfind xmlns:d="DAV:" xmlns:oc="http://owncloud.org/ns"><d:prop><oc:fileid/></d:prop></d:propfind>',
	})
	const id = /<oc:fileid>(\d+)<\/oc:fileid>/.exec(await res.text())?.[1]
	expect(id).toBeTruthy()
	return Number(id)
}

/**
 * An application whose one table holds a row with a file and a contact of its owner, with a
 * page that lists the table and a detail page, shared read only with the reader.
 */
async function createSharedCase(request: APIRequestContext, owner: TestUser, reader: TestUser, permissionUpdate = false) {
	await uploadFile(request, owner, 'private-scan.txt', 'text/plain', 'only the owner sees this')
	const fileId = await fileIdOf(request, owner, 'private-scan.txt')
	const uid = 'pw-no-access-' + Date.now()
	await putContact(request, owner, uid, 'Private Person')
	const table = await json(request, owner, { method: 'POST', url: `${API}/tables?format=json`, data: { title: 'no access cases' } })
	const title = await json(request, owner, { method: 'POST', url: `${API}/columns/text?format=json`, data: { baseNodeId: table.id, baseNodeType: 'table', title: 'Title', subtype: 'line' } })
	const document = await json(request, owner, { method: 'POST', url: `${API}/columns/file?format=json`, data: { baseNodeId: table.id, baseNodeType: 'table', title: 'Document' } })
	const party = await json(request, owner, { method: 'POST', url: `${API}/columns/text?format=json`, data: { baseNodeId: table.id, baseNodeType: 'table', title: 'Party', subtype: 'contact' } })
	const row = await json(request, owner, { method: 'POST', url: `${API}/tables/${table.id}/rows?format=json`, data: { data: { [title.id]: 'Leaking roof', [document.id]: fileId, [party.id]: uid } } })
	const context = await json(request, owner, { method: 'POST', url: `${API}/contexts?format=json`, data: { name: 'no access app', iconName: 'star', description: '', nodes: [{ id: table.id, type: 0, permissions: permissionUpdate ? 5 : 1 }] } })
	const nodes = (await json(request, owner, { method: 'GET', url: `${API}/contexts/${context.id}?format=json` })).nodes
	const nodeRelId = Number(Object.keys(nodes)[0])
	const listPage = await json(request, owner, { method: 'POST', url: `${API}/contexts/${context.id}/pages?format=json`, data: { title: 'List' } })
	await json(request, owner, {
		method: 'PATCH',
		url: `${API}/contexts/${context.id}/pages/${listPage.id}?format=json`,
		data: { version: 0, widgets: [{ type: 'data', gridX: 0, gridY: 0, gridWidth: 12, gridHeight: 6, source: { nodeRelId } }] },
	})
	const detail = await json(request, owner, { method: 'POST', url: `${API}/applications/${context.id}/detail-pages?format=json`, data: { title: 'Case', nodeRelId } })
	await json(request, owner, {
		method: 'PATCH',
		url: `${API}/contexts/${context.id}/pages/${detail.id}?format=json`,
		data: { version: 0, widgets: [{ type: 'data', gridX: 0, gridY: 0, gridWidth: 12, gridHeight: 6, source: { nodeRelId } }] },
	})
	const share = await request.post('/index.php/apps/tables/api/1/shares', {
		headers: { Authorization: 'Basic ' + Buffer.from(`${owner.userId}:${owner.password}`).toString('base64') },
		data: { nodeId: context.id, nodeType: 'context', receiver: reader.userId, receiverType: 'user', permissionRead: true, permissionCreate: false, permissionUpdate, permissionDelete: false, permissionManage: false },
	})
	expect(share.status()).toBe(200)
	return { tableId: table.id, rowId: row.id, documentId: document.id, partyId: party.id, contextId: context.id, listPageId: listPage.id, detailId: detail.id, fileId }
}

test.describe('A cell whose file or contact the reader may not see', () => {
	test('says No access in a table, on the detail page and in the API, without name or id', async ({ browser, baseURL, userPage: { page, user: owner } }) => {
		const adminRequest = await apiRequest.newContext({ baseURL })
		const reader = await createRandomUser(adminRequest)
		await adminRequest.dispose()
		const shared = await createSharedCase(page.request, owner, reader)

		const readerContext = await browser.newContext({ baseURL })
		const readerPage = await readerContext.newPage()
		await login(readerPage, reader)

		const row = await json(readerPage.request, reader, { method: 'GET', url: `${API}/tables/${shared.tableId}/rows/${shared.rowId}?format=json` })
		const documentCell = row.data.find(cell => cell.columnId === shared.documentId)
		expect(documentCell.value).toEqual({ accessible: false })
		expect(JSON.stringify(row)).not.toContain('private-scan')
		expect(JSON.stringify(documentCell)).not.toContain(String(shared.fileId))

		await readerPage.goto(`/index.php/apps/tables/#/application/${shared.contextId}/page/${shared.listPageId}`)
		const table = readerPage.locator('[data-cy="gridWidget"]')
		await expect(table.getByText('Leaking roof')).toBeVisible({ timeout: 30000 })
		await expect(table.locator('[data-cy="cellNoAccess"]')).toHaveCount(2)
		await expect(table).not.toContainText('private-scan')
		await expect(table).not.toContainText('Private Person')

		await readerPage.goto(`/index.php/apps/tables/#/application/${shared.contextId}/page/${shared.detailId}/row/${shared.rowId}`)
		const fields = readerPage.locator('[data-cy="rowWidget"]').first()
		await expect(fields).toContainText('Leaking roof', { timeout: 30000 })
		await expect(fields).toContainText('No access')
		await expect(fields.locator('[data-cy="cellNoAccess"]')).toHaveCount(1)
		await expect(fields).not.toContainText('private-scan')
		await expect(fields).not.toContainText('Private Person')

		const audit = await json(readerPage.request, reader, { method: 'GET', url: `${API}/tables/${shared.tableId}/rows/${shared.rowId}/audit?format=json` })
		const fileChange = audit.results.flatMap(entry => entry.changes).find(change => change.columnId === shared.documentId)
		expect(fileChange.new).toEqual({ accessible: false })
		expect(JSON.stringify(audit)).not.toContain('private-scan')
		expect(JSON.stringify(fileChange)).not.toContain(String(shared.fileId))

		await readerPage.locator('[data-cy="detailPageActivity"]').click()
		const activity = readerPage.locator('[data-cy="detailRowSidebar"] [data-cy="rowActivity"]')
		await expect(activity).toContainText('Leaking roof', { timeout: 30000 })
		await expect(activity).toContainText('No access')
		await expect(activity).not.toContainText('private-scan')
		await expect(activity).not.toContainText(String(shared.fileId))
		await readerContext.close()

		const ownerRow = await json(page.request, owner, { method: 'GET', url: `${API}/tables/${shared.tableId}/rows/${shared.rowId}?format=json` })
		expect(ownerRow.data.find(cell => cell.columnId === shared.documentId).value.name).toBe('private-scan.txt')
	})

	test('the application dialog warns that files in rows need their own share', async ({ baseURL, userPage: { page, user: owner } }) => {
		const adminRequest = await apiRequest.newContext({ baseURL })
		const reader = await createRandomUser(adminRequest)
		await adminRequest.dispose()
		await createSharedCase(page.request, owner, reader)

		await page.goto('/index.php/apps/tables/')
		await openContextEditModal(page, 'no access app')
		await expect(page.locator('[data-cy="contextResourceFileNote"]')).toContainText('does not share the files in its rows')
	})

	test('the row form of an editor says No access for a file they may not open', async ({ browser, baseURL, userPage: { page, user: owner } }) => {
		const adminRequest = await apiRequest.newContext({ baseURL })
		const editor = await createRandomUser(adminRequest)
		await adminRequest.dispose()
		const shared = await createSharedCase(page.request, owner, editor, true)

		const editorContext = await browser.newContext({ baseURL })
		const editorPage = await editorContext.newPage()
		await login(editorPage, editor)
		await editorPage.goto(`/index.php/apps/tables/#/application/${shared.contextId}/page/${shared.listPageId}`)
		const row = editorPage.locator('[data-cy="gridWidget"] tr', { hasText: 'Leaking roof' })
		await expect(row).toBeVisible({ timeout: 30000 })
		await row.locator('[data-cy="rowActionMenu"] button').click()
		await editorPage.locator('[data-cy="editRowBtn"]').click()
		const dialog = editorPage.locator('[data-cy="editRowModal"]')
		await expect(dialog).toBeVisible()
		await expect(dialog.locator('.file-row-form [data-cy="cellNoAccess"]')).toContainText('No access')
		await expect(dialog).not.toContainText('No file chosen')
		await expect(dialog).not.toContainText('private-scan')
		await editorContext.close()
	})
})
