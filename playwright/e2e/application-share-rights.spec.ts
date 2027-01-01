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
		const asBuilder = await apiAs(baseURL, builder)
		const asReader = await apiAs(baseURL, reader)
		const asEditor = await apiAs(baseURL, editor)

		const table = (await json(asBuilder, 'POST', '/ocs/v2.php/apps/tables/api/2/tables', { title: 'Rights', emoji: 'x', template: 'custom' })).ocs.data
		const column = await json(asBuilder, 'POST', `/index.php/apps/tables/api/1/tables/${table.id}/columns`, { title: 'name', type: 'text', subtype: 'line', mandatory: false, textMultiline: false })
		const application = (await json(asBuilder, 'POST', '/ocs/v2.php/apps/tables/api/2/contexts', {
			name: 'Rights application',
			iconName: 'equalizer',
			description: '',
			nodes: [{ id: table.id, type: 0, permissions: 31 }],
		})).ocs.data

		const shares: Record<string, { id: number }> = {}
		for (const recipient of [reader, editor]) {
			shares[recipient.userId] = await json(asBuilder, 'POST', '/index.php/apps/tables/share', {
				nodeType: 'context',
				nodeId: application.id,
				receiver: recipient.userId,
				receiverType: 'user',
			})
		}
		const setRight = (recipient: TestUser, permission: string, value: boolean) => json(asBuilder, 'PUT', `/index.php/apps/tables/share/${shares[recipient.userId].id}/permission`, { permission, value })
		for (const permission of ['create', 'update', 'delete', 'manage']) {
			await setRight(reader, permission, false)
		}
		for (const permission of ['delete', 'manage']) {
			await setRight(editor, permission, false)
		}

		const rows = `/index.php/apps/tables/api/1/tables/${table.id}/rows`
		const columns = `/index.php/apps/tables/api/1/tables/${table.id}/columns`
		const firstRow = await json(asBuilder, 'POST', rows, { data: { [column.id]: 'first' } })

		expect(await statusOf(asReader, 'GET', rows)).toBe(200)
		expect(await statusOf(asReader, 'POST', rows, { data: { [column.id]: 'reader' } })).toBe(403)
		expect(await statusOf(asReader, 'PUT', `/index.php/apps/tables/api/1/rows/${firstRow.id}`, { data: { [column.id]: 'changed' } })).toBe(403)
		expect(await statusOf(asReader, 'DELETE', `/index.php/apps/tables/api/1/rows/${firstRow.id}`)).toBe(403)
		expect(await statusOf(asReader, 'POST', columns, { title: 'x', type: 'text', subtype: 'line' })).toBe(403)

		expect(await statusOf(asEditor, 'GET', rows)).toBe(200)
		expect(await statusOf(asEditor, 'POST', rows, { data: { [column.id]: 'editor' } })).toBe(200)
		expect(await statusOf(asEditor, 'PUT', `/index.php/apps/tables/api/1/rows/${firstRow.id}`, { data: { [column.id]: 'changed' } })).toBe(200)
		expect(await statusOf(asEditor, 'DELETE', `/index.php/apps/tables/api/1/rows/${firstRow.id}`)).toBe(403)
		expect(await statusOf(asEditor, 'PUT', `/index.php/apps/tables/share/${shares[editor.userId].id}/permission`, { permission: 'delete', value: true })).toBe(403)

		// the builder lifts the reader to editing in the application dialog
		await page.goto('/index.php/apps/tables')
		const item = page.locator('[data-cy="navigationContextItem"]').filter({ hasText: 'Rights application' })
		await item.hover()
		await item.locator('button').first().click()
		await page.locator('[data-cy="navigationContextEditBtn"]').click()

		await page.getByRole('combobox', { name: `Rights of ${reader.userId}` }).click()
		await page.locator('.vs__dropdown-option', { hasText: 'Read and edit rows' }).first().click()
		await page.getByRole('button', { name: 'Save' }).click()
		await expect(page.locator('.modal__content')).toBeHidden()

		expect(await statusOf(asReader, 'POST', rows, { data: { [column.id]: 'reader' } })).toBe(200)
		expect(await statusOf(asReader, 'DELETE', `/index.php/apps/tables/api/1/rows/${firstRow.id}`)).toBe(403)

		await Promise.all([asBuilder, asReader, asEditor].map(api => api.dispose()))
	})
})
