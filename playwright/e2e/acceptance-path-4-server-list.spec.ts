/*!
 * SPDX-FileCopyrightText: 2026 Nextcloud GmbH and Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

import { type APIRequestContext } from '@playwright/test'
import { test, expect } from '../support/fixtures'
import { createRandomUser, ocsRequest, type TestUser } from '../support/api'
import { login } from '../support/login'

// Acceptance path 4: a list filters, sorts, searches and pages on the server, and a page
// shows counts and sums. Each test seeds its own table of 30 orders and its own application.

const API = '/ocs/v2.php/apps/tables/api/2'
const ORDERS = 30

type Seeded = { tableId: number, contextId: number, pageId: number, price: number, status: number }

function basicAuth(user: TestUser) {
	return 'Basic ' + Buffer.from(`${user.userId}:${user.password}`).toString('base64')
}

async function data(request: APIRequestContext, user: TestUser, method: string, url: string, body?: Record<string, unknown>) {
	const res = await ocsRequest(request, user, { method, url: `${API}${url}${url.includes('?') ? '&' : '?'}format=json`, data: body })
	return (await res.json()).ocs.data
}

// Order n costs n; even orders are open, odd ones closed
async function seedOrdersApplication(request: APIRequestContext, user: TestUser, name: string): Promise<Seeded> {
	const tableId = (await data(request, user, 'POST', '/tables', { title: name + ' orders' })).id
	const price = (await data(request, user, 'POST', '/columns/number', { baseNodeId: tableId, baseNodeType: 'table', title: 'Price' })).id
	const status = (await data(request, user, 'POST', '/columns/text', { baseNodeId: tableId, baseNodeType: 'table', title: 'Status', subtype: 'line' })).id
	for (let n = 1; n <= ORDERS; n++) {
		await data(request, user, 'POST', `/tables/${tableId}/rows`, { data: { [price]: n, [status]: n % 2 === 0 ? 'open' : 'closed' } })
	}
	const contextId = (await data(request, user, 'POST', '/contexts', { name, iconName: 'star', description: '', nodes: [{ id: tableId, type: 0, permissions: 1 }] })).id
	const nodeRelId = Number(Object.keys((await data(request, user, 'GET', `/contexts/${contextId}`)).nodes)[0])
	const pageId = (await data(request, user, 'POST', `/contexts/${contextId}/pages`, { title: 'Orders' })).id
	await data(request, user, 'PATCH', `/contexts/${contextId}/pages/${pageId}`, {
		version: 0,
		widgets: [
			{ type: 'stat', title: 'All orders', gridX: 0, gridY: 0, gridWidth: 4, gridHeight: 2, source: { nodeRelId }, settings: { aggregate: 'count' } },
			{ type: 'stat', title: 'Open revenue', gridX: 4, gridY: 0, gridWidth: 4, gridHeight: 2, source: { nodeRelId }, settings: { aggregate: 'sum', field: String(price), filter: [{ field: String(status), operator: 'is-equal', value: 'open' }] } },
			{ type: 'data', title: 'Order list', gridX: 0, gridY: 2, gridWidth: 12, gridHeight: 6, source: { nodeRelId }, settings: { pageSize: '10' } },
		],
	})
	return { tableId, contextId, pageId, price, status }
}

function prices(listing: { results: Array<{ data: Array<{ columnId: number, value: unknown }> }> }, price: number) {
	return listing.results.map(row => Number(row.data.find(cell => cell.columnId === price)?.value))
}

// 2 + 4 + ... + 30
const OPEN_REVENUE = 240

test.describe('Acceptance path 4: a list on the server, with counts and sums on a page', () => {
	test('The rows listing filters, sorts, searches and pages on the server', async ({ userPage: { page, user } }) => {
		const { tableId, price, status } = await seedOrdersApplication(page.request, user, 'path4 listing')
		const rows = `/tables/${tableId}/rows`

		const sorted = await data(page.request, user, 'GET', `${rows}?sort=-${price}&limit=10`)
		expect(sorted.total).toBe(ORDERS)
		expect(sorted.pages).toBe(3)
		expect(prices(sorted, price)).toEqual([30, 29, 28, 27, 26, 25, 24, 23, 22, 21])

		const second = await data(page.request, user, 'GET', `${rows}?sort=${price}&limit=10&page=2`)
		expect(second.page).toBe(2)
		expect(prices(second, price)).toEqual([11, 12, 13, 14, 15, 16, 17, 18, 19, 20])

		const open = await data(page.request, user, 'GET', `${rows}?filter[${status}]=open&filter[${price}][is-greater-than]=20&sort=${price}`)
		expect(open.total).toBe(5)
		expect(prices(open, price)).toEqual([22, 24, 26, 28, 30])

		const searched = await data(page.request, user, 'GET', `${rows}?search=clos&limit=5`)
		expect(searched.total).toBe(ORDERS / 2)
		expect(searched.results).toHaveLength(5)
	})

	test('A page shows the count and the sum, and its list pages through the server', async ({ userPage: { page, user } }) => {
		const { contextId, pageId } = await seedOrdersApplication(page.request, user, 'path4 page')
		await page.goto(`/index.php/apps/tables/#/application/${contextId}/page/${pageId}`)

		const values = page.locator('[data-cy="statWidgetValue"]')
		await expect(values).toHaveText([String(ORDERS), String(OPEN_REVENUE)], { timeout: 30000 })

		const pager = page.locator('[data-cy="dataWidgetPager"]')
		await expect(pager).toContainText('Page 1 of 3, 30 rows', { timeout: 30000 })
		const nextPage = page.waitForRequest(request => /\/api\/2\/(tables|views)\/\d+\/rows\?/.test(request.url()) && new URL(request.url()).searchParams.get('page') === '2')
		await pager.getByRole('button', { name: 'Next page' }).click()
		const request = await nextPage
		expect(new URL(request.url()).searchParams.get('limit')).toBe('10')
		await expect(pager).toContainText('Page 2 of 3, 30 rows')
	})

	test('A reader sees the same numbers and every write is refused', async ({ userPage: { page, user }, browser, baseURL, request }) => {
		const reader = await createRandomUser(request)
		const { tableId, contextId, pageId, price } = await seedOrdersApplication(page.request, user, 'path4 reader')
		await ocsRequest(page.request, user, {
			method: 'POST',
			url: '/index.php/apps/tables/api/1/shares',
			data: { nodeId: contextId, nodeType: 'context', receiver: reader.userId, receiverType: 'user', permissionRead: true, displayMode: 2 },
		})

		const readerContext = await browser.newContext({ baseURL, viewport: { width: 1280, height: 900 } })
		const readerPage = await readerContext.newPage()
		await login(readerPage, reader)
		await readerPage.goto(`/index.php/apps/tables/#/application/${contextId}/page/${pageId}`)
		await expect(readerPage.locator('[data-cy="statWidgetValue"]')).toHaveText([String(ORDERS), String(OPEN_REVENUE)], { timeout: 30000 })
		await expect(readerPage.locator('[data-cy="dataWidgetPager"]')).toContainText('Page 1 of 3, 30 rows', { timeout: 30000 })

		const listing = await readerPage.request.get(`${API}/tables/${tableId}/rows?format=json&limit=1`, { headers: { 'OCS-APIRequest': 'true', Authorization: basicAuth(reader) } })
		expect(listing.status()).toBe(200)
		const firstRow = (await listing.json()).ocs.data.results[0].id
		const rowBefore = await data(page.request, user, 'GET', `/tables/${tableId}/rows/${firstRow}`)
		const widgetsBefore = (await data(page.request, user, 'GET', `/contexts/${contextId}/pages/${pageId}`)).widgets

		const writes: Array<{ method: string, url: string, data: Record<string, unknown> }> = [
			{ method: 'POST', url: `${API}/tables/${tableId}/rows?format=json`, data: { data: { [price]: 99 } } },
			{ method: 'PUT', url: `${API}/tables/${tableId}/rows/${firstRow}?format=json`, data: { data: { [price]: 99 } } },
			{ method: 'DELETE', url: `${API}/tables/${tableId}/rows/${firstRow}?format=json`, data: {} },
			{ method: 'PATCH', url: `${API}/contexts/${contextId}/pages/${pageId}?format=json`, data: { widgets: [] } },
		]
		for (const write of writes) {
			const response = await readerPage.request.fetch(write.url, {
				method: write.method,
				headers: { 'OCS-APIRequest': 'true', 'Content-Type': 'application/json', Authorization: basicAuth(reader) },
				data: write.data,
			})
			expect(response.status(), `${write.method} ${write.url} as a reader`).toBe(403)
		}

		const after = await data(page.request, user, 'GET', `/tables/${tableId}/rows?limit=1`)
		expect(after.total).toBe(ORDERS)
		// The row the reader tried to change and the widgets of the page are as they were
		expect(await data(page.request, user, 'GET', `/tables/${tableId}/rows/${firstRow}`)).toEqual(rowBefore)
		expect((await data(page.request, user, 'GET', `/contexts/${contextId}/pages/${pageId}`)).widgets).toEqual(widgetsBefore)
		await readerContext.close()
	})
})
