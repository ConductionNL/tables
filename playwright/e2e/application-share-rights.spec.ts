/*!
 * SPDX-FileCopyrightText: 2027 Nextcloud GmbH and Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

import { APIRequestContext, request } from '@playwright/test'
import { test, expect } from '../support/fixtures'
import { createRandomUser, TestUser } from '../support/api'

// A context of its own per user: the shared one keeps the admin session cookie
// createRandomUser leaves behind, and that session would answer every call.
async function apiAs(baseURL: string | undefined, user: TestUser) {
	return request.newContext({
		baseURL,
		extraHTTPHeaders: {
			'OCS-APIRequest': 'true',
			Authorization: 'Basic ' + Buffer.from(`${user.userId}:${user.password}`).toString('base64'),
			Accept: 'application/json',
			'Content-Type': 'application/json',
		},
	})
}

async function statusOf(api: APIRequestContext, method: string, url: string, data?: object) {
	return (await api.fetch(url, { method, data })).status()
}

async function json(api: APIRequestContext, method: string, url: string, data?: object) {
	const res = await api.fetch(url, { method, data })
	expect(res.ok(), `${method} ${url}: ${await res.text()}`).toBe(true)
	return res.json()
}

test.describe('Rights per recipient of an application', () => {
	test('each recipient can do what its own rights allow', async ({ userPage: { page, user: builder }, request: setupRequest, baseURL }) => {
		const reader = await createRandomUser(setupRequest)
		const editor = await createRandomUser(setupRequest)
		const newcomer = await createRandomUser(setupRequest)
		const asBuilder = await apiAs(baseURL, builder)
		const asReader = await apiAs(baseURL, reader)
		const asEditor = await apiAs(baseURL, editor)
		const asNewcomer = await apiAs(baseURL, newcomer)

		const table = (await json(asBuilder, 'POST', '/ocs/v2.php/apps/tables/api/2/tables', { title: 'Rights', emoji: 'x', template: 'custom' })).ocs.data
		const column = await json(asBuilder, 'POST', `/index.php/apps/tables/api/1/tables/${table.id}/columns`, { title: 'name', type: 'text', subtype: 'line', mandatory: false, textMultiline: false })
		// a node the builder lets manage: a read-only recipient still only reads it
		const managedTable = (await json(asBuilder, 'POST', '/ocs/v2.php/apps/tables/api/2/tables', { title: 'Managed', emoji: 'x', template: 'custom' })).ocs.data
		const application = (await json(asBuilder, 'POST', '/ocs/v2.php/apps/tables/api/2/contexts', {
			name: 'Rights application',
			iconName: 'equalizer',
			description: '',
			nodes: [{ id: table.id, type: 0, permissions: 15 }, { id: managedTable.id, type: 0, permissions: 31 }],
		})).ocs.data

		const share = (recipient: TestUser, flags: object) => json(asBuilder, 'POST', '/index.php/apps/tables/share', {
			nodeType: 'context',
			nodeId: application.id,
			receiver: recipient.userId,
			receiverType: 'user',
			...flags,
		})
		const readerShare = await share(reader, { permissionRead: true })
		const editorShare = await share(editor, { permissionRead: true, permissionCreate: true, permissionUpdate: true })
		expect([readerShare.permissionCreate, readerShare.permissionUpdate, readerShare.permissionDelete, readerShare.permissionManage]).toEqual([false, false, false, false])
		expect([editorShare.permissionCreate, editorShare.permissionUpdate, editorShare.permissionDelete]).toEqual([true, true, false])

		// an application share never carries manage, on any route
		expect(await statusOf(asBuilder, 'POST', '/index.php/apps/tables/share', { nodeType: 'context', nodeId: application.id, receiver: newcomer.userId, receiverType: 'user', permissionRead: true, permissionManage: true })).toBe(403)
		expect(await statusOf(asBuilder, 'PUT', `/index.php/apps/tables/share/${readerShare.id}/permission`, { permission: 'manage', value: true })).toBe(403)
		expect(await statusOf(asBuilder, 'PUT', `/index.php/apps/tables/api/1/shares/${readerShare.id}`, { permissionType: 'manage', permissionValue: true })).toBe(403)

		const rows = `/index.php/apps/tables/api/1/tables/${table.id}/rows`
		const columns = `/index.php/apps/tables/api/1/tables/${table.id}/columns`
		const firstRow = await json(asBuilder, 'POST', rows, { data: { [column.id]: 'first' } })

		expect(await statusOf(asReader, 'GET', rows)).toBe(200)
		expect(await statusOf(asReader, 'POST', rows, { data: { [column.id]: 'reader' } })).toBe(403)
		expect(await statusOf(asReader, 'PUT', `/index.php/apps/tables/api/1/rows/${firstRow.id}`, { data: { [column.id]: 'changed' } })).toBe(403)
		expect(await statusOf(asReader, 'DELETE', `/index.php/apps/tables/api/1/rows/${firstRow.id}`)).toBe(403)
		expect(await statusOf(asReader, 'POST', columns, { title: 'x', type: 'text', subtype: 'line' })).toBe(403)

		expect(await statusOf(asReader, 'PUT', `/ocs/v2.php/apps/tables/api/2/tables/${managedTable.id}`, { title: 'renamed by the reader' })).toBe(403)
		expect(await statusOf(asReader, 'POST', `/index.php/apps/tables/api/1/tables/${managedTable.id}/columns`, { title: 'x', type: 'text', subtype: 'line' })).toBe(403)
		expect(await statusOf(asReader, 'POST', '/index.php/apps/tables/share', { nodeType: 'table', nodeId: managedTable.id, receiver: reader.userId, receiverType: 'user', permissionRead: true, permissionCreate: true, permissionUpdate: true, permissionDelete: true })).toBe(403)
		expect(await statusOf(asReader, 'DELETE', `/ocs/v2.php/apps/tables/api/2/tables/${managedTable.id}`)).toBe(403)

		expect(await statusOf(asEditor, 'GET', rows)).toBe(200)
		expect(await statusOf(asEditor, 'POST', rows, { data: { [column.id]: 'editor' } })).toBe(200)
		expect(await statusOf(asEditor, 'PUT', `/index.php/apps/tables/api/1/rows/${firstRow.id}`, { data: { [column.id]: 'changed' } })).toBe(200)
		expect(await statusOf(asEditor, 'DELETE', `/index.php/apps/tables/api/1/rows/${firstRow.id}`)).toBe(403)
		expect(await statusOf(asEditor, 'PUT', `/index.php/apps/tables/share/${editorShare.id}/permission`, { permission: 'delete', value: true })).toBe(403)

		// the builder lifts the reader to editing and adds a read-only recipient in the application dialog
		const shareRequests: { method: string, url: string, body: string | null }[] = []
		page.on('request', r => {
			if (r.url().includes('/apps/tables/share')) {
				shareRequests.push({ method: r.method(), url: r.url(), body: r.postData() })
			}
		})
		await page.goto('/index.php/apps/tables')
		const item = page.locator('[data-cy="navigationContextItem"]').filter({ hasText: 'Rights application' })
		await item.hover()
		await item.locator('button').first().click()
		await page.locator('[data-cy="navigationContextEditBtn"]').click()

		await page.getByRole('combobox', { name: `Rights of ${reader.userId}` }).click()
		await page.locator('.vs__dropdown-option', { hasText: 'Read and edit rows' }).first().click()

		const sharees = page.locator('[data-cy="contextResourceShare"] input').first()
		await sharees.click()
		await sharees.fill(newcomer.userId)
		await page.locator('.vs__dropdown-menu li').filter({ hasText: newcomer.userId }).first().click()
		await page.getByRole('combobox', { name: `Rights of ${newcomer.userId}` }).click()
		await page.locator('.vs__dropdown-option', { hasText: 'Read only' }).first().click()

		await page.getByRole('button', { name: 'Save', exact: true }).click()
		await expect(page.locator('.modal__content')).toBeHidden()

		expect(await statusOf(asReader, 'POST', rows, { data: { [column.id]: 'reader' } })).toBe(200)
		expect(await statusOf(asReader, 'DELETE', `/index.php/apps/tables/api/1/rows/${firstRow.id}`)).toBe(403)

		expect(await statusOf(asNewcomer, 'GET', rows)).toBe(200)
		expect(await statusOf(asNewcomer, 'POST', rows, { data: { [column.id]: 'newcomer' } })).toBe(403)

		// each share is written in one request: the new one with its rights, the changed one with all of them
		const created = shareRequests.filter(r => r.method === 'POST' && r.body?.includes(newcomer.userId))
		expect(created).toHaveLength(1)
		expect(JSON.parse(created[0].body ?? '{}')).toMatchObject({ receiver: newcomer.userId, permissionRead: true, permissionCreate: false, permissionUpdate: false, permissionDelete: false })
		expect(shareRequests.filter(r => r.url.includes('/permission') && !r.url.includes('/permissions'))).toHaveLength(0)
		expect(shareRequests.filter(r => r.url.includes(`/share/${readerShare.id}/permissions`))).toHaveLength(1)

		await Promise.all([asBuilder, asReader, asEditor, asNewcomer].map(api => api.dispose()))
	})
})
