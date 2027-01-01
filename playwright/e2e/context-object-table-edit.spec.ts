/*!
 * SPDX-FileCopyrightText: 2026 Nextcloud GmbH and Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

import type { APIRequestContext } from '@playwright/test'
import { test, expect } from '../support/fixtures'
import { createRandomUser, ocsRequest, type TestUser } from '../support/api'
import { login } from '../support/login'

const API = '/ocs/v2.php/apps/tables/api/2'

test.describe('Object table widget: edit and quick edit', () => {
	async function listPage(request: APIRequestContext, user: TestUser, permissions: number) {
		const tableId = (await (await ocsRequest(request, user, { method: 'POST', url: `${API}/tables?format=json`, data: { title: 'quick edit cases' } })).json()).ocs.data.id
		const column = async (title: string) => (await (await ocsRequest(request, user, { method: 'POST', url: `${API}/columns/text?format=json`, data: { baseNodeId: tableId, baseNodeType: 'table', title, subtype: 'line' } })).json()).ocs.data.id
		const title = await column('Title')
		const status = await column('Status')
		await ocsRequest(request, user, { method: 'POST', url: `${API}/tables/${tableId}/rows?format=json`, data: { data: { [title]: 'Broken street light', [status]: 'open' } } })
		const contextId = (await (await ocsRequest(request, user, {
			method: 'POST',
			url: `${API}/contexts?format=json`,
			data: { name: 'quick edit', iconName: 'star', description: '', nodes: [{ id: tableId, type: 0, permissions }] },
		})).json()).ocs.data.id
		const nodeRelId = Number(Object.keys((await (await ocsRequest(request, user, { method: 'GET', url: `${API}/contexts/${contextId}?format=json` })).json()).ocs.data.nodes)[0])
		const pageId = (await (await ocsRequest(request, user, { method: 'POST', url: `${API}/contexts/${contextId}/pages?format=json`, data: { title: 'Cases' } })).json()).ocs.data.id
		const saved = await ocsRequest(request, user, {
			method: 'PATCH',
			url: `${API}/contexts/${contextId}/pages/${pageId}?format=json`,
			data: {
				version: 0,
				widgets: [
					{ type: 'objecttable', gridX: 0, gridY: 0, gridWidth: 12, gridHeight: 8, source: { nodeRelId }, settings: { columns: `${title},${status}`, quickEditColumns: String(status) } },
				],
			},
		})
		expect(saved.ok()).toBe(true)
		return { contextId, pageId, title, status }
	}

	test('quick edits the configured field of a row and saves it through the row route', async ({ userPage: { page, user } }) => {
		const { contextId, pageId, title, status } = await listPage(page.request, user, 15)
		await page.goto(`/index.php/apps/tables/#/application/${contextId}/page/${pageId}`)

		const widget = page.locator('[data-cy="objectTableWidget"]')
		await expect(widget.locator('[data-cy="objectTableEdit"]')).toHaveCount(1)
		await widget.locator('[data-cy="objectTableQuickEdit"]').click()
		const dialog = page.locator('[data-cy="rowFormDialog"]')
		await expect(dialog.locator(`[data-cy="rowFormField-${title}"]`)).toHaveCount(0)
		const field = dialog.locator(`[data-cy="rowFormField-${status}"] input`)
		await field.fill('closed')
		await dialog.locator('[data-cy="rowFormSave"]').click()
		await expect(dialog).toHaveCount(0)
		await expect(widget).toContainText('closed')
	})

	test('a reader gets no Edit action and a read-only quick edit', async ({ userPage: { page, user }, browser, baseURL, request }) => {
		const reader = await createRandomUser(request)
		const { contextId, pageId, status } = await listPage(page.request, user, 1)
		await ocsRequest(page.request, user, {
			method: 'POST',
			url: '/index.php/apps/tables/api/1/shares',
			data: { nodeId: contextId, nodeType: 'context', receiver: reader.userId, receiverType: 'user', permissionRead: true, displayMode: 2 },
		})

		const context = await browser.newContext({ baseURL, viewport: { width: 1280, height: 800 } })
		const readerPage = await context.newPage()
		await login(readerPage, reader)
		await readerPage.goto(`/index.php/apps/tables/#/application/${contextId}/page/${pageId}`)
		const widget = readerPage.locator('[data-cy="objectTableWidget"]')
		await expect(widget).toContainText('open', { timeout: 30000 })
		await expect(widget.locator('[data-cy="objectTableEdit"]')).toHaveCount(0)
		await widget.locator('[data-cy="objectTableQuickEdit"]').click()
		const dialog = readerPage.locator('[data-cy="rowFormDialog"]')
		await expect(dialog.locator('[data-cy="rowFormReadOnly"]')).toBeVisible()
		await expect(dialog.locator(`[data-cy="rowFormField-${status}"]`)).toHaveCount(1)
		await expect(dialog.locator('[data-cy="rowFormSave"]')).toHaveCount(0)
		await context.close()
	})
})
