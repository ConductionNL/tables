/**
 * SPDX-FileCopyrightText: 2026 Nextcloud GmbH and Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

import { type APIRequestContext } from '@playwright/test'
import { test, expect } from '../support/fixtures'
import { ocsRequest, type TestUser } from '../support/api'

const API = '/ocs/v2.php/apps/tables/api/2'

async function createApplicationWithOrders(request: APIRequestContext, user: TestUser, name: string) {
	const table = await ocsRequest(request, user, { method: 'POST', url: `${API}/tables?format=json`, data: { title: name + ' orders' } })
	const tableId = (await table.json()).ocs.data.id
	const price = (await (await ocsRequest(request, user, { method: 'POST', url: `${API}/columns/number?format=json`, data: { baseNodeId: tableId, baseNodeType: 'table', title: 'Price' } })).json()).ocs.data.id
	const status = (await (await ocsRequest(request, user, { method: 'POST', url: `${API}/columns/text?format=json`, data: { baseNodeId: tableId, baseNodeType: 'table', title: 'Status', subtype: 'line' } })).json()).ocs.data.id
	for (const [value, state] of [[10, 'open'], [20, 'open'], [5, 'closed'], [7, 'open']]) {
		await ocsRequest(request, user, { method: 'POST', url: `${API}/tables/${tableId}/rows?format=json`, data: { data: { [price]: value, [status]: state } } })
	}
	const context = await ocsRequest(request, user, {
		method: 'POST',
		url: `${API}/contexts?format=json`,
		data: { name, iconName: 'star', description: '', nodes: [{ id: tableId, type: 0, permissions: 1 }] },
	})
	const contextId = (await context.json()).ocs.data.id
	const contextData = (await (await ocsRequest(request, user, { method: 'GET', url: `${API}/contexts/${contextId}?format=json` })).json()).ocs.data
	const page = await ocsRequest(request, user, { method: 'POST', url: `${API}/contexts/${contextId}/pages?format=json`, data: { title: 'Numbers' } })
	return { contextId, pageId: (await page.json()).ocs.data.id, nodeRelId: Number(Object.keys(contextData.nodes)[0]), price, status }
}

test.describe('Page filter', () => {
	test('A stat and a chart that follow the page filter show the filtered rows, kept for the viewer', async ({ userPage: { page, user } }) => {
		const ids = await createApplicationWithOrders(page.request, user, 'page filter')
		const saved = await ocsRequest(page.request, user, {
			method: 'PATCH',
			url: `${API}/contexts/${ids.contextId}/pages/${ids.pageId}?format=json`,
			data: {
				version: 0,
				widgets: [
					{ type: 'pagefilter', gridX: 0, gridY: 0, gridWidth: 12, gridHeight: 2, settings: { fields: String(ids.status) } },
					{ type: 'stat', title: 'Following', gridX: 0, gridY: 2, gridWidth: 4, gridHeight: 2, source: { nodeRelId: ids.nodeRelId }, settings: { aggregate: 'count', pageFilter: 'follow' } },
					{ type: 'stat', title: 'Own filter only', gridX: 4, gridY: 2, gridWidth: 4, gridHeight: 2, source: { nodeRelId: ids.nodeRelId }, settings: { aggregate: 'count' } },
					{ type: 'chart', title: 'Per status', gridX: 0, gridY: 4, gridWidth: 8, gridHeight: 5, source: { nodeRelId: ids.nodeRelId }, settings: { groupBy: String(ids.status), pageFilter: 'follow' } },
				],
			},
		})
		expect(saved.ok()).toBe(true)
		await page.goto(`/index.php/apps/tables/#/application/${ids.contextId}/page/${ids.pageId}`)
		const values = page.locator('[data-cy="statWidgetValue"]')
		const bars = page.locator('[data-cy="chartWidget"] .chart-widget__bar-label')
		await expect(values).toHaveText(['4', '4'], { timeout: 30000 })
		await expect(bars).toHaveText(['closed', 'open'])

		const filter = page.locator('[data-cy="pageFilterWidget"]')
		await filter.getByLabel('Status').fill('open')
		await filter.getByRole('button', { name: 'Apply' }).click()
		await expect(values).toHaveText(['3', '4'])
		await expect(bars).toHaveText(['open'])

		// kept for this viewer across a reload
		await page.reload()
		await expect(values).toHaveText(['3', '4'], { timeout: 30000 })

		await filter.getByRole('button', { name: 'Clear' }).click()
		await expect(values).toHaveText(['4', '4'])
	})

	test('A date column offers periods that stay relative to today', async ({ userPage: { page, user } }) => {
		const table = await ocsRequest(page.request, user, { method: 'POST', url: `${API}/tables?format=json`, data: { title: 'page filter dates' } })
		const tableId = (await table.json()).ocs.data.id
		const ordered = (await (await ocsRequest(page.request, user, { method: 'POST', url: `${API}/columns/datetime?format=json`, data: { baseNodeId: tableId, baseNodeType: 'table', title: 'Ordered', subtype: 'date' } })).json()).ocs.data.id
		const today = new Date().toISOString().slice(0, 10)
		for (const day of [today, today, '2020-01-15']) {
			await ocsRequest(page.request, user, { method: 'POST', url: `${API}/tables/${tableId}/rows?format=json`, data: { data: { [ordered]: day } } })
		}
		const contextId = (await (await ocsRequest(page.request, user, {
			method: 'POST',
			url: `${API}/contexts?format=json`,
			data: { name: 'page filter dates', iconName: 'star', description: '', nodes: [{ id: tableId, type: 0, permissions: 1 }] },
		})).json()).ocs.data.id
		const nodeRelId = Number(Object.keys((await (await ocsRequest(page.request, user, { method: 'GET', url: `${API}/contexts/${contextId}?format=json` })).json()).ocs.data.nodes)[0])
		const pageId = (await (await ocsRequest(page.request, user, { method: 'POST', url: `${API}/contexts/${contextId}/pages?format=json`, data: { title: 'Dates' } })).json()).ocs.data.id
		const saved = await ocsRequest(page.request, user, {
			method: 'PATCH',
			url: `${API}/contexts/${contextId}/pages/${pageId}?format=json`,
			data: {
				version: 0,
				widgets: [
					{ type: 'pagefilter', gridX: 0, gridY: 0, gridWidth: 12, gridHeight: 3, settings: {} },
					{ type: 'stat', title: 'Orders', gridX: 0, gridY: 3, gridWidth: 4, gridHeight: 2, source: { nodeRelId }, settings: { aggregate: 'count', pageFilter: 'follow' } },
				],
			},
		})
		expect(saved.ok()).toBe(true)
		await page.goto(`/index.php/apps/tables/#/application/${contextId}/page/${pageId}`)
		const value = page.locator('[data-cy="statWidgetValue"]')
		await expect(value).toHaveText('3', { timeout: 30000 })

		const period = page.locator('[data-cy="pageFilterPeriod"]')
		await period.getByText('This month', { exact: true }).click()
		await page.locator('[data-cy="pageFilterWidget"]').getByRole('button', { name: 'Apply' }).click()
		await expect(value).toHaveText('2')

		// kept as a period, not as the dates of this month
		const kept = await ocsRequest(page.request, user, { method: 'GET', url: `${API}/contexts/${contextId}/pages/${pageId}/filter?format=json` })
		expect((await kept.json()).ocs.data.map(filter => filter.value)).toEqual(['@period-start:month', '@period-end:month'])

		await page.reload()
		await expect(value).toHaveText('2', { timeout: 30000 })
		await expect(period.getByRole('radio', { name: 'This month' })).toBeChecked()
	})

	test('The page filter adds to the own filter of a widget that follows it', async ({ userPage: { page, user } }) => {
		const ids = await createApplicationWithOrders(page.request, user, 'page filter adds')
		const saved = await ocsRequest(page.request, user, {
			method: 'PATCH',
			url: `${API}/contexts/${ids.contextId}/pages/${ids.pageId}?format=json`,
			data: {
				version: 0,
				widgets: [
					{ type: 'pagefilter', gridX: 0, gridY: 0, gridWidth: 12, gridHeight: 2, settings: { fields: String(ids.status) } },
					{ type: 'stat', title: 'Open orders', gridX: 0, gridY: 2, gridWidth: 4, gridHeight: 2, source: { nodeRelId: ids.nodeRelId }, settings: { aggregate: 'count', filter: [{ field: String(ids.status), operator: 'is-equal', value: 'open' }], pageFilter: 'follow' } },
				],
			},
		})
		expect(saved.ok()).toBe(true)
		await page.goto(`/index.php/apps/tables/#/application/${ids.contextId}/page/${ids.pageId}`)
		const value = page.locator('[data-cy="statWidgetValue"]')
		await expect(value).toHaveText('3', { timeout: 30000 })

		const filter = page.locator('[data-cy="pageFilterWidget"]')
		await filter.getByLabel('Status').fill('closed')
		await filter.getByRole('button', { name: 'Apply' }).click()
		await expect(value).toHaveText('0')

		await filter.getByLabel('Status').fill('open')
		await filter.getByRole('button', { name: 'Apply' }).click()
		await expect(value).toHaveText('3')
	})

	test('The page filter route refuses an unknown column and a body without filters', async ({ userPage: { page, user } }) => {
		const ids = await createApplicationWithOrders(page.request, user, 'page filter checks')
		await ocsRequest(page.request, user, {
			method: 'PATCH',
			url: `${API}/contexts/${ids.contextId}/pages/${ids.pageId}?format=json`,
			data: { version: 0, widgets: [{ type: 'stat', gridX: 0, gridY: 0, gridWidth: 4, gridHeight: 2, source: { nodeRelId: ids.nodeRelId }, settings: { aggregate: 'count', pageFilter: 'follow' } }] },
		})
		const put = (data: object) => page.request.fetch(`${API}/contexts/${ids.contextId}/pages/${ids.pageId}/filter?format=json`, {
			method: 'PUT',
			headers: { 'OCS-APIRequest': 'true', 'Content-Type': 'application/json', Authorization: 'Basic ' + Buffer.from(`${user.userId}:${user.password}`).toString('base64') },
			data,
		})
		expect((await put({ filters: [{ field: String(ids.status), operator: 'is-equal', value: 'open' }] })).status()).toBe(200)
		expect((await put({ filters: [{ field: 'nosuch', operator: 'is-equal', value: 'open' }] })).status()).toBe(400)
		expect((await put({ filter: [] })).status()).toBe(400)
		const kept = await ocsRequest(page.request, user, { method: 'GET', url: `${API}/contexts/${ids.contextId}/pages/${ids.pageId}/filter?format=json` })
		expect((await kept.json()).ocs.data).toEqual([{ field: String(ids.status), operator: 'is-equal', value: 'open' }])
	})
})
