/**
 * SPDX-FileCopyrightText: 2026 Nextcloud GmbH and Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

import { type APIRequestContext, type Page } from '@playwright/test'
import { test, expect } from '../support/fixtures'
import { ocsRequest, type TestUser } from '../support/api'

const API = '/ocs/v2.php/apps/tables/api/2'

async function createTableWithRow(request: APIRequestContext, user: TestUser, title: string, name: string): Promise<{ tableId: number, rowId: number }> {
	const table = await ocsRequest(request, user, { method: 'POST', url: '/index.php/apps/tables/api/1/tables', data: { title } })
	const tableId = (await table.json()).id
	const column = await ocsRequest(request, user, {
		method: 'POST',
		url: `/index.php/apps/tables/api/1/tables/${tableId}/columns`,
		data: { title: 'Name', type: 'text', subtype: 'line', mandatory: false },
	})
	const columnId = (await column.json()).id
	const row = await ocsRequest(request, user, {
		method: 'POST',
		url: `/index.php/apps/tables/api/1/tables/${tableId}/rows`,
		data: { data: { [columnId]: name } },
	})
	return { tableId, rowId: (await row.json()).id }
}

async function createApplication(request: APIRequestContext, user: TestUser, name: string, tableId: number): Promise<{ contextId: number, nodeRelId: number }> {
	const res = await ocsRequest(request, user, {
		method: 'POST',
		url: `${API}/contexts?format=json`,
		data: { name, iconName: 'equalizer', description: '', nodes: [{ id: tableId, type: 0, permissions: 1 }] },
	})
	const context = (await res.json()).ocs.data
	return { contextId: context.id, nodeRelId: context.nodes[0].id }
}

async function openApplication(page: Page, contextId: number, path = '') {
	await page.goto(`/index.php/apps/tables/#/application/${contextId}${path}`)
	await expect(page.locator('[data-cy="contextPageBar"]')).toBeVisible({ timeout: 30000 })
}

test.describe('Detail pages of an application', () => {
	test('A detail page is added from the page dialog and a row opens on it', async ({ userPage: { page, user } }) => {
		const { tableId } = await createTableWithRow(page.request, user, 'detail tickets', 'Printer is jammed')
		const { contextId } = await createApplication(page.request, user, 'detail helpdesk', tableId)

		await openApplication(page, contextId)
		await page.locator('[data-cy="contextPageAdd"]').click()
		const dialog = page.locator('[data-cy="contextPageForm"]')
		await dialog.locator('[data-cy="contextPageTypeDetail"]').click()
		await dialog.locator('[data-cy="contextPageTable"] input').click()
		await page.getByRole('option', { name: 'detail tickets' }).click()
		await dialog.getByRole('textbox', { name: 'Title' }).fill('Ticket')
		await dialog.locator('[data-cy="contextPageSubmit"]').click()
		await expect(page).toHaveURL(/\/application\/\d+\/page\/\d+$/)
		await expect(page.locator('[data-cy="contextPageBar"]').getByText('Ticket')).toBeVisible()

		await openApplication(page, contextId)
		const row = page.locator('tr', { hasText: 'Printer is jammed' })
		await row.locator('[data-cy="rowActionMenu"] button').click()
		await page.locator('[data-cy="openRowBtn"]').click()

		await expect(page).toHaveURL(/#\/application\/\d+\/page\/\d+\/row\/\d+$/)
		await expect(page.locator('[data-cy="detailPageRowTitle"]')).toHaveText('Printer is jammed')
	})

	test('A detail page on a row that does not exist says so', async ({ userPage: { page, user } }) => {
		const { tableId } = await createTableWithRow(page.request, user, 'detail missing', 'Only row')
		const { contextId, nodeRelId } = await createApplication(page.request, user, 'detail missing app', tableId)
		const created = await ocsRequest(page.request, user, {
			method: 'POST',
			url: `${API}/contexts/${contextId}/detail-pages?format=json`,
			data: { title: 'Item', nodeRelId },
		})
		const pageId = (await created.json()).ocs.data.id

		await openApplication(page, contextId, `/page/${pageId}/row/999999999`)

		await expect(page.getByText('This row could not be found')).toBeVisible()
		await expect(page.locator('[data-cy="detailPageBreadcrumbs"]')).toHaveCount(0)
	})

	test('The metadata widget shows its five values at its default height', async ({ userPage: { page, user } }) => {
		const { tableId, rowId } = await createTableWithRow(page.request, user, 'detail metadata', 'Gutter')
		const { contextId, nodeRelId } = await createApplication(page.request, user, 'detail metadata app', tableId)
		const pageId = (await (await ocsRequest(page.request, user, { method: 'POST', url: `${API}/contexts/${contextId}/detail-pages?format=json`, data: { title: 'Item', nodeRelId } })).json()).ocs.data.id
		const types = (await (await ocsRequest(page.request, user, { method: 'GET', url: `${API}/widget-types?format=json` })).json()).ocs.data
		const rowType = (Array.isArray(types) ? types : Object.values(types)).find((type: { type: string }) => type.type === 'row') as { defaultWidth: number, defaultHeight: number }
		await ocsRequest(page.request, user, {
			method: 'PATCH',
			url: `${API}/contexts/${contextId}/pages/${pageId}?format=json`,
			data: { version: 0, widgets: [{ type: 'row', title: 'About', gridX: 0, gridY: 0, gridWidth: rowType.defaultWidth, gridHeight: rowType.defaultHeight, settings: { part: 'metadata' } }] },
		})

		await openApplication(page, contextId, `/page/${pageId}/row/${rowId}`)
		const widget = page.locator('[data-cy="rowWidget"]')
		await expect(widget.locator('dt')).toHaveText(['ID', 'Created by', 'Created at', 'Last edited by', 'Last edited at'], { timeout: 30000 })
		expect(await widget.evaluate(element => element.scrollHeight <= element.clientHeight)).toBe(true)
	})
})
