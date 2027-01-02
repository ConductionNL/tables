/*!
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
	const nodes = Array.isArray(context.nodes) ? context.nodes : Object.values(context.nodes)
	return { contextId: context.id, nodeRelId: nodes[0].id }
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

	test('A row click in a data widget opens the detail page, and the edit dialog without one', async ({ userPage: { page, user } }) => {
		const { tableId } = await createTableWithRow(page.request, user, 'click tickets', 'Scanner is offline')
		const { contextId } = await createApplication(page.request, user, 'click helpdesk', tableId)

		await openApplication(page, contextId)
		await page.locator('tr', { hasText: 'Scanner is offline' }).getByText('Scanner is offline').click()
		await expect(page.locator('[data-cy="editRowModal"] input').first()).toHaveValue('Scanner is offline')
		await page.keyboard.press('Escape')
		await expect(page.locator('[data-cy="editRowModal"]')).toBeHidden()
		await openApplication(page, contextId)

		await page.locator('[data-cy="contextPageAdd"]').click()
		const dialog = page.locator('[data-cy="contextPageForm"]')
		await dialog.locator('[data-cy="contextPageTypeDetail"]').click()
		await dialog.locator('[data-cy="contextPageTable"] input').click()
		await page.getByRole('option').filter({ hasText: 'click tickets' }).click()
		await dialog.getByRole('textbox', { name: 'Title' }).fill('Ticket')
		await dialog.locator('[data-cy="contextPageSubmit"]').click()
		await expect(page).toHaveURL(/\/application\/\d+\/page\/\d+$/)

		await openApplication(page, contextId)
		await page.locator('tr', { hasText: 'Scanner is offline' }).getByText('Scanner is offline').click()
		await expect(page).toHaveURL(/#\/application\/\d+\/page\/\d+\/row\/\d+$/)
		await expect(page.locator('[data-cy="detailPageRowTitle"]')).toHaveText('Scanner is offline')
	})

	test('A detail page on a row that does not exist says so', async ({ userPage: { page, user } }) => {
		const { tableId } = await createTableWithRow(page.request, user, 'detail missing', 'Only row')
		const { contextId, nodeRelId } = await createApplication(page.request, user, 'detail missing app', tableId)
		const created = await ocsRequest(page.request, user, {
			method: 'POST',
			url: `${API}/applications/${contextId}/detail-pages?format=json`,
			data: { title: 'Item', nodeRelId },
		})
		const pageId = (await created.json()).ocs.data.id

		await openApplication(page, contextId, `/page/${pageId}/row/999999999`)

		await expect(page.getByText('This row could not be found')).toBeVisible()
		await expect(page.locator('[data-cy="detailPageHeader"]')).toHaveCount(0)
	})

	test('The metadata widget shows its five values at its default height', async ({ userPage: { page, user } }) => {
		const { tableId, rowId } = await createTableWithRow(page.request, user, 'detail metadata', 'Gutter')
		const { contextId, nodeRelId } = await createApplication(page.request, user, 'detail metadata app', tableId)
		const pageId = (await (await ocsRequest(page.request, user, { method: 'POST', url: `${API}/applications/${contextId}/detail-pages?format=json`, data: { title: 'Item', nodeRelId } })).json()).ocs.data.id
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

	test('The header has Back, status, Share, the more menu and the sidebar toggle, and a field changes in place', async ({ userPage: { page, user } }) => {
		const { tableId, rowId } = await createTableWithRow(page.request, user, 'detail header', 'Pothole')
		const status = (await (await ocsRequest(page.request, user, {
			method: 'POST',
			url: `${API}/columns/selection?format=json`,
			data: { baseNodeId: tableId, baseNodeType: 'table', title: 'Status', selectionOptions: JSON.stringify([{ id: 1, label: 'Open' }, { id: 2, label: 'Closed' }]) },
		})).json()).ocs.data.id
		await ocsRequest(page.request, user, { method: 'PUT', url: `${API}/tables/${tableId}/rows/${rowId}?format=json`, data: { data: { [status]: 1 } } })
		const { contextId, nodeRelId } = await createApplication(page.request, user, 'detail header app', tableId)
		const pageId = (await (await ocsRequest(page.request, user, { method: 'POST', url: `${API}/applications/${contextId}/detail-pages?format=json`, data: { title: 'Item', nodeRelId } })).json()).ocs.data.id
		await ocsRequest(page.request, user, {
			method: 'PATCH',
			url: `${API}/contexts/${contextId}/pages/${pageId}?format=json`,
			data: { version: 0, widgets: [{ type: 'row', title: 'Fields', gridX: 0, gridY: 0, gridWidth: 6, gridHeight: 5, settings: { part: 'fields' } }] },
		})

		await openApplication(page, contextId, `/page/${pageId}/row/${rowId}`)
		const header = page.locator('[data-cy="detailPageHeader"]')
		await expect(header.locator('[data-cy="detailPageRowTitle"]')).toHaveText('Pothole', { timeout: 30000 })
		await expect(header.locator('[data-cy="detailPageBack"]')).toBeVisible()
		await expect(header.locator('[data-cy="detailPageStatus"]')).toContainText('Open')
		await expect(header.locator('[data-cy="detailPageShare"]')).toBeVisible()
		await header.locator('[data-cy="detailPageMore"] button').first().click()
		await expect(page.locator('[data-cy="detailRowLockButton"]')).toBeVisible()
		await expect(page.locator('[data-cy="detailPageCopyLink"]')).toBeVisible()
		await expect(page.locator('[data-cy="detailPageDelete"]')).toBeVisible()
		await page.keyboard.press('Escape')
		await header.locator('[data-cy="detailPageActivity"]').click()
		await expect(page.locator('[data-cy="detailRowSidebar"]')).toBeVisible()
		await header.locator('[data-cy="detailPageActivity"]').click()
		await expect(page.locator('[data-cy="detailRowSidebar"]')).toHaveCount(0)

		const widget = page.locator('[data-cy="rowWidget"]')
		await widget.locator('[data-cy="rowWidgetValue"]', { hasText: 'Pothole' }).click()
		const input = widget.locator('[data-cy="rowWidgetEditor"] input').first()
		await input.fill('Pothole, deep')
		await input.press('Enter')
		await expect(widget.locator('[data-cy="rowWidgetValue"]', { hasText: 'Pothole, deep' })).toBeFocused()
		const saved = await ocsRequest(page.request, user, { method: 'GET', url: `${API}/tables/${tableId}/rows/${rowId}?format=json` })
		expect(JSON.stringify((await saved.json()).ocs.data)).toContain('Pothole, deep')

		await widget.locator('[data-cy="rowWidgetValue"]', { hasText: 'Pothole, deep' }).click()
		await widget.locator('[data-cy="rowWidgetEditor"] input').first().fill('Gone')
		await page.keyboard.press('Escape')
		await expect(widget.locator('[data-cy="rowWidgetValue"]', { hasText: 'Pothole, deep' })).toBeVisible()

		await header.locator('[data-cy="detailPageBack"]').click()
		await expect(page).not.toHaveURL(new RegExp(`/row/${rowId}$`))
	})
})
