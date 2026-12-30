/*!
 * SPDX-FileCopyrightText: 2026 Nextcloud GmbH and Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

import { type APIRequestContext, type Page } from '@playwright/test'
import { test, expect } from '../support/fixtures'
import { ocsRequest, type TestUser } from '../support/api'

const API = '/ocs/v2.php/apps/tables/api/2'

async function createApplication(request: APIRequestContext, user: TestUser, name: string) {
	const table = await ocsRequest(request, user, { method: 'POST', url: `${API}/tables?format=json`, data: { title: name + ' orders' } })
	const tableId = (await table.json()).ocs.data.id
	const title = (await (await ocsRequest(request, user, { method: 'POST', url: `${API}/columns/text?format=json`, data: { baseNodeId: tableId, baseNodeType: 'table', title: 'Title', subtype: 'line' } })).json()).ocs.data.id
	const price = (await (await ocsRequest(request, user, { method: 'POST', url: `${API}/columns/number?format=json`, data: { baseNodeId: tableId, baseNodeType: 'table', title: 'Price' } })).json()).ocs.data.id
	const status = (await (await ocsRequest(request, user, { method: 'POST', url: `${API}/columns/text?format=json`, data: { baseNodeId: tableId, baseNodeType: 'table', title: 'Status', subtype: 'line' } })).json()).ocs.data.id
	for (const [label, value, state] of [['Alpha', 10, 'open'], ['Beta', 20, 'open'], ['Gamma', 5, 'closed']]) {
		await ocsRequest(request, user, { method: 'POST', url: `${API}/tables/${tableId}/rows?format=json`, data: { data: { [title]: label, [price]: value, [status]: state } } })
	}
	const context = await ocsRequest(request, user, {
		method: 'POST',
		url: `${API}/contexts?format=json`,
		data: { name, iconName: 'star', description: '', nodes: [{ id: tableId, type: 0, permissions: 1 }] },
	})
	const contextId = (await context.json()).ocs.data.id
	const contextData = (await (await ocsRequest(request, user, { method: 'GET', url: `${API}/contexts/${contextId}?format=json` })).json()).ocs.data
	const page = await ocsRequest(request, user, { method: 'POST', url: `${API}/contexts/${contextId}/pages?format=json`, data: { title: 'Overview' } })
	return { contextId, pageId: (await page.json()).ocs.data.id, nodeRelId: Number(Object.keys(contextData.nodes)[0]), tableId, title, price, status }
}

type Ids = Awaited<ReturnType<typeof createApplication>>

async function savePage(request: APIRequestContext, user: TestUser, ids: Ids, widgets: (ids: Ids) => object[]) {
	const source = { nodeRelId: ids.nodeRelId }
	const saved = await ocsRequest(request, user, {
		method: 'PATCH',
		url: `${API}/contexts/${ids.contextId}/pages/${ids.pageId}?format=json`,
		data: { version: 0, widgets: widgets(ids).map((widget, index) => ({ gridX: 0, gridY: index * 6, gridWidth: 12, gridHeight: 6, source, ...widget })) },
	})
	expect(saved.ok()).toBe(true)
}

/**
 * The table reads the page sends while it is open, by path and query.
 *
 * @param page the browser page
 */
function recordReads(page: Page): string[] {
	const reads: string[] = []
	page.on('request', request => {
		const url = new URL(request.url())
		if (request.method() === 'GET' && /\/apps\/tables\/(api\/1\/|api\/2\/|row\/)/.test(url.pathname) && /(aggregate|rows|columns|row\/table)/.test(url.pathname)) {
			reads.push(url.pathname.replace(/^.*\/apps\/tables/, '') + url.search)
		}
	})
	return reads
}

test.describe('Widget requests', () => {
	test('Every widget asks the server once when the page loads', async ({ userPage: { page, user } }) => {
		const ids = await createApplication(page.request, user, 'requests')
		await savePage(page.request, user, ids, ({ price, status }) => [
			{ type: 'stat', title: 'Open', settings: { aggregate: 'count', filter: [{ field: String(status), operator: 'is-equal', value: 'open' }] } },
			{ type: 'stat', title: 'Total', settings: { aggregate: 'sum', field: String(price) } },
			{ type: 'chart', title: 'Per status', settings: { chartType: 'pie', groupBy: String(status) } },
			{ type: 'objecttable', title: 'Orders', settings: { pageSize: '10' } },
			{ type: 'cardgrid', title: 'Cards', settings: { pageSize: '25' } },
		])
		const reads = recordReads(page)
		await page.goto(`/index.php/apps/tables/#/application/${ids.contextId}/page/${ids.pageId}`)
		await expect(page.locator('[data-cy="statWidgetValue"]')).toHaveText(['2', '35'], { timeout: 30000 })
		await expect(page.locator('[data-cy="chartWidgetPie"] path')).toHaveCount(2)
		await expect(page.locator('[data-cy="cardGridCard"]')).toHaveCount(3)
		await page.waitForTimeout(2000)

		const aggregates = reads.filter(read => read.includes('/aggregate'))
		expect(aggregates).toHaveLength(3)
		expect(new Set(aggregates).size).toBe(3)
		const rows = reads.filter(read => /\/rows\?/.test(read))
		expect(rows).toHaveLength(2)
		expect(new Set(rows).size).toBe(2)
		const columns = reads.filter(read => read.includes('/columns'))
		expect(columns.every(read => read.startsWith('/api/2/'))).toBe(true)
		expect(columns).toHaveLength(1)
	})
})

test.describe('Reads through api/2', () => {
	test('The page and the table view read columns and rows through api/2 only, each once', async ({ userPage: { page, user } }) => {
		const ids = await createApplication(page.request, user, 'api2')
		await savePage(page.request, user, ids, () => [
			{ type: 'data', title: 'First' },
			{ type: 'data', title: 'Second' },
			{ type: 'stat', title: 'Count', settings: { aggregate: 'count' } },
		])
		const reads = recordReads(page)
		await page.goto(`/index.php/apps/tables/#/application/${ids.contextId}/page/${ids.pageId}`)
		await expect(page.locator('[data-cy="statWidgetValue"]')).toHaveText('3', { timeout: 30000 })
		await expect(page.locator('.data-widget').nth(1).getByText('Gamma')).toBeVisible({ timeout: 30000 })
		await page.waitForTimeout(2000)

		expect(reads.filter(read => !read.startsWith('/api/2/'))).toEqual([])
		const pageColumns = reads.filter(read => read.includes('/columns'))
		expect(pageColumns).toHaveLength(new Set(pageColumns).size)

		reads.length = 0
		await page.goto(`/index.php/apps/tables/#/table/${ids.tableId}`)
		await expect(page.locator('.custom-table table').getByText('Gamma')).toBeVisible({ timeout: 30000 })
		await page.waitForTimeout(2000)

		expect(reads.filter(read => !read.startsWith('/api/2/'))).toEqual([])
		expect(reads.filter(read => read.includes('/columns'))).toEqual([`/api/2/columns/table/${ids.tableId}`])
		expect(reads.filter(read => /\/rows(\?|$)/.test(read))).toHaveLength(1)
	})
})

test.describe('Rows changed through a widget', () => {
	test('A row created or edited in a data widget shows in every widget on its table', async ({ userPage: { page, user } }) => {
		const ids = await createApplication(page.request, user, 'refresh')
		await savePage(page.request, user, ids, () => [
			{ type: 'data', title: 'First' },
			{ type: 'data', title: 'Second' },
			{ type: 'stat', title: 'Count', settings: { aggregate: 'count' } },
		])
		await page.goto(`/index.php/apps/tables/#/application/${ids.contextId}/page/${ids.pageId}`)
		const count = page.locator('[data-cy="statWidgetValue"]')
		await expect(count).toHaveText('3', { timeout: 30000 })
		const widgets = page.locator('.data-widget')
		await expect(widgets.nth(1).getByText('Gamma')).toBeVisible({ timeout: 30000 })

		await ocsRequest(page.request, user, { method: 'POST', url: `${API}/tables/${ids.tableId}/rows?format=json`, data: { data: { [ids.title]: 'Delta', [ids.price]: 1, [ids.status]: 'open' } } })
		await widgets.first().getByRole('button', { name: 'Create row' }).click()
		const dialog = page.getByRole('dialog')
		await dialog.locator('input').first().fill('Epsilon')
		await dialog.getByRole('button', { name: 'Save' }).click()
		await expect(widgets.nth(0).getByText('Epsilon')).toBeVisible({ timeout: 30000 })
		await expect(widgets.nth(1).getByText('Epsilon')).toBeVisible({ timeout: 30000 })
		await expect(count).toHaveText('5', { timeout: 30000 })
	})
})
