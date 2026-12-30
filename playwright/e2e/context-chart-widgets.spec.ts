/**
 * SPDX-FileCopyrightText: 2026 Nextcloud GmbH and Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

import { type APIRequestContext, type Page } from '@playwright/test'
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

async function showWidget(page: Page, user: TestUser, name: string, widget: (ids: { nodeRelId: number, price: number, status: number }) => object) {
	const ids = await createApplicationWithOrders(page.request, user, name)
	const saved = await ocsRequest(page.request, user, {
		method: 'PATCH',
		url: `${API}/contexts/${ids.contextId}/pages/${ids.pageId}?format=json`,
		data: { version: 0, widgets: [{ gridX: 0, gridY: 0, gridWidth: 6, gridHeight: 3, source: { nodeRelId: ids.nodeRelId }, ...widget(ids) }] },
	})
	expect(saved.ok()).toBe(true)
	await page.goto(`/index.php/apps/tables/#/application/${ids.contextId}/page/${ids.pageId}`)
	return page.locator('[data-cy="chartWidget"]')
}

test.describe('Chart widgets', () => {
	test('A chart sums a column per status, with a table of the values', async ({ userPage: { page, user } }) => {
		const widget = await showWidget(page, user, 'chart', ({ price, status }) => ({ type: 'chart', settings: { chartType: 'bar', groupBy: String(status), aggregate: 'sum', field: String(price) } }))
		await expect(widget.locator('.chart-widget__bar-label', { hasText: 'open' })).toBeVisible({ timeout: 30000 })
		await widget.getByRole('radio', { name: 'Table' }).check({ force: true })
		const table = widget.locator('[data-cy="chartWidgetTable"]')
		await expect(table.getByRole('row', { name: 'open 37' })).toBeVisible()
		await expect(table.getByRole('row', { name: 'closed 5' })).toBeVisible()
	})

	test('A stacked bar counts the rows per month and status', async ({ userPage: { page, user } }) => {
		const widget = await showWidget(page, user, 'stacked bar', ({ status }) => ({ type: 'stackedbar', settings: { groupBy: 'createdAt', stackBy: String(status), bucket: 'month' } }))
		const table = widget.locator('[data-cy="chartWidgetTable"]')
		await expect(table.getByRole('columnheader', { name: 'open' })).toBeAttached({ timeout: 30000 })
		const month = new Date().toISOString().slice(0, 7)
		await expect(table.getByRole('row', { name: new RegExp('^' + month) })).toHaveText(new RegExp('^' + month + '\\s*1\\s*3$'))

		// every part of a bar stands out against a white page at 3:1 at least
		const ratios = await widget.locator('.chart-widget__segment').evaluateAll(segments => segments.map(segment => {
			const channel = (value: number) => {
				const c = value / 255
				return c <= 0.03928 ? c / 12.92 : ((c + 0.055) / 1.055) ** 2.4
			}
			const luminance = (color: string) => {
				const [r, g, b] = (color.match(/\d+(\.\d+)?/g) ?? ['0', '0', '0']).map(Number)
				return 0.2126 * channel(r) + 0.7152 * channel(g) + 0.0722 * channel(b)
			}
			const background = 1
			const part = luminance(getComputedStyle(segment).backgroundColor)
			return (Math.max(background, part) + 0.05) / (Math.min(background, part) + 0.05)
		}))
		expect(ratios.length).toBeGreaterThan(1)
		for (const ratio of ratios) {
			expect(ratio).toBeGreaterThanOrEqual(3)
		}
	})

	test('A line chart draws the groups as one line in SVG', async ({ userPage: { page, user } }) => {
		const widget = await showWidget(page, user, 'line', ({ status }) => ({ type: 'chart', settings: { chartType: 'line', groupBy: String(status) } }))
		await expect(widget.locator('[data-cy="chartWidgetLine"] polyline')).toHaveCount(1, { timeout: 30000 })
		await expect(widget.locator('.chart-widget__bar-label')).toHaveCount(0)
		await expect(widget.locator('.chart-widget__line-labels li')).toHaveText(['closed', 'open'])
	})

	test('A pie chart draws one slice per group in SVG, with a legend', async ({ userPage: { page, user } }) => {
		const widget = await showWidget(page, user, 'pie', ({ status }) => ({ type: 'chart', settings: { chartType: 'pie', groupBy: String(status) } }))
		await expect(widget.locator('[data-cy="chartWidgetPie"] path')).toHaveCount(2, { timeout: 30000 })
		await expect(widget.locator('.chart-widget__legend li')).toHaveText(['closed', 'open'])
	})

	test('A line chart draws the groups as one line in SVG', async ({ userPage: { page, user } }) => {
		const widget = await showWidget(page, user, 'line', ({ status }) => ({ type: 'chart', settings: { chartType: 'line', groupBy: String(status) } }))
		await expect(widget.locator('[data-cy="chartWidgetLine"] polyline')).toHaveCount(1, { timeout: 30000 })
		await expect(widget.locator('.chart-widget__bar-label')).toHaveCount(0)
		await expect(widget.locator('.chart-widget__line-labels li')).toHaveText(['closed', 'open'])
	})

	test('A pie chart draws one slice per group in SVG, with a legend', async ({ userPage: { page, user } }) => {
		const widget = await showWidget(page, user, 'pie', ({ status }) => ({ type: 'chart', settings: { chartType: 'pie', groupBy: String(status) } }))
		await expect(widget.locator('[data-cy="chartWidgetPie"] path')).toHaveCount(2, { timeout: 30000 })
		await expect(widget.locator('.chart-widget__legend li')).toHaveText(['closed', 'open'])
	})
})
