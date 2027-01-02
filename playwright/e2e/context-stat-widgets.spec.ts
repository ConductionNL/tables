/*!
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
	return page.locator('[data-cy="statWidget"]')
}

test.describe('Number widgets', () => {
	test('A stat counts the rows of its table', async ({ userPage: { page, user } }) => {
		const widget = await showWidget(page, user, 'stat count', () => ({ type: 'stat', title: 'Orders', settings: { aggregate: 'count' } }))
		await expect(widget.locator('[data-cy="statWidgetValue"]')).toHaveText('4', { timeout: 30000 })
	})

	test('A stat sums a column under its filter', async ({ userPage: { page, user } }) => {
		const widget = await showWidget(page, user, 'stat sum', ({ price, status }) => ({
			type: 'stat',
			settings: { aggregate: 'sum', field: String(price), filter: [{ field: String(status), operator: 'is-equal', value: 'open' }] },
		}))
		await expect(widget.locator('[data-cy="statWidgetValue"]')).toHaveText('37', { timeout: 30000 })
	})

	test('A gauge shows its value against the target', async ({ userPage: { page, user } }) => {
		const widget = await showWidget(page, user, 'gauge', ({ price }) => ({ type: 'gauge', settings: { aggregate: 'sum', field: String(price), target: 50 } }))
		await expect(widget.locator('[data-cy="statWidgetValue"]')).toHaveText('42', { timeout: 30000 })
		await expect(widget.getByText('of 50')).toBeVisible()
	})

	test('A delta compares this month with the one before', async ({ userPage: { page, user } }) => {
		const widget = await showWidget(page, user, 'delta', () => ({ type: 'delta', settings: { aggregate: 'count', period: 'month' } }))
		await expect(widget.locator('[data-cy="statWidgetValue"]')).toHaveText('4', { timeout: 30000 })
		await expect(widget.getByText('4 more than the period before')).toBeVisible()
	})

	test('A stats block shows each of its numbers with its label', async ({ userPage: { page, user } }) => {
		const widget = await showWidget(page, user, 'stats block', ({ price }) => ({
			type: 'statsblock',
			settings: { stats: [{ label: 'Lowest', aggregate: 'min', field: String(price) }, { label: 'Highest', aggregate: 'max', field: String(price) }] },
		}))
		// one NcStatsBlock per number, its label above its value
		await expect(widget.locator('[data-cy="statsBlockItem"]')).toHaveText([/^\s*Lowest\s*5\s*$/, /^\s*Highest\s*20\s*$/], { timeout: 30000 })
	})
})

test.describe('Number widget settings', () => {
	test('A builder picks the column from the source and gets the view filter editor', async ({ userPage: { page, user } }) => {
		const ids = await createApplicationWithOrders(page.request, user, 'stat picker')
		await page.goto(`/index.php/apps/tables/#/application/${ids.contextId}/page/${ids.pageId}`)
		await page.locator('[data-cy="gridPageEdit"]').click({ timeout: 30000 })
		await page.locator('[data-cy="gridPageAddWidget"]').click()
		const dialog = page.locator('[data-cy="addWidgetModal"]')
		const pick = async (scope: string, label: string, option: string) => {
			await dialog.locator(scope).getByRole('combobox', { name: label }).click()
			await page.getByRole('option', { name: option, exact: true }).click()
		}
		await pick('[data-cy="addWidgetType"]', 'Widget type', 'Number')
		await dialog.locator('[data-cy="addWidgetNode"] input').click()
		await page.getByRole('option', { name: 'stat picker orders', exact: true }).click()
		await pick('[data-cy="widgetFieldAggregate"]', 'Calculation', 'Sum')
		await pick('[data-cy="widgetFieldField"]', 'Column', 'Price')
		// the filter is the view filter editor over the columns of the source
		await expect(dialog.locator('[data-cy="widgetFieldFilter"] [data-cy="widgetFilterEditor"]')).toBeVisible()
		await page.locator('[data-cy="addWidgetSubmit"]').click()
		await expect(dialog).toBeHidden()
		const saved = page.waitForResponse(r => /\/pages\/\d+/.test(r.url()) && r.request().method() === 'PATCH')
		await page.locator('[data-cy="gridPageSave"]').click()
		expect((await saved).ok()).toBe(true)
		await expect(page.locator('[data-cy="statWidgetValue"]')).toHaveText('42', { timeout: 30000 })
	})
})

test.describe('Number widget filter groups', () => {
	test('Rows that match either group of the filter count, and a flat filter is read as one group', async ({ userPage: { page, user } }) => {
		const ids = await createApplicationWithOrders(page.request, user, 'stat groups')
		const saved = await ocsRequest(page.request, user, {
			method: 'PATCH',
			url: `${API}/contexts/${ids.contextId}/pages/${ids.pageId}?format=json`,
			data: {
				version: 0,
				widgets: [
					{ type: 'stat', title: 'Either', gridX: 0, gridY: 0, gridWidth: 4, gridHeight: 2, source: { nodeRelId: ids.nodeRelId }, settings: { aggregate: 'count', filter: [[{ columnId: ids.status, operator: 'is-equal', value: 'closed' }], [{ columnId: ids.price, operator: 'is-greater-than', value: '15' }]] } },
					{ type: 'stat', title: 'Flat', gridX: 4, gridY: 0, gridWidth: 4, gridHeight: 2, source: { nodeRelId: ids.nodeRelId }, settings: { aggregate: 'count', filter: [{ field: String(ids.status), operator: 'is-equal', value: 'open' }] } },
				],
			},
		})
		expect(saved.ok()).toBe(true)
		const widgets = (await saved.json()).ocs.data.widgets
		expect(widgets.find((widget: { title: string }) => widget.title === 'Flat').settings.filter).toEqual([[{ columnId: ids.status, operator: 'is-equal', value: 'open' }]])

		await page.goto(`/index.php/apps/tables/#/application/${ids.contextId}/page/${ids.pageId}`)
		await expect(page.locator('[data-cy="statWidgetValue"]')).toHaveText(['2', '3'], { timeout: 30000 })
	})

	test('A filter group on an operator its column lacks is refused, naming the widget', async ({ userPage: { page, user } }) => {
		const ids = await createApplicationWithOrders(page.request, user, 'stat bad group')
		const response = await page.request.fetch(`${API}/contexts/${ids.contextId}/pages/${ids.pageId}?format=json`, {
			method: 'PATCH',
			headers: { 'OCS-APIRequest': 'true', 'Content-Type': 'application/json', Authorization: 'Basic ' + Buffer.from(`${user.userId}:${user.password}`).toString('base64') },
			data: { version: 0, widgets: [{ type: 'stat', title: 'Broken', gridX: 0, gridY: 0, gridWidth: 4, gridHeight: 2, source: { nodeRelId: ids.nodeRelId }, settings: { aggregate: 'count', filter: [[{ columnId: ids.price, operator: 'begins-with', value: '1' }]] } }] },
		})
		expect(response.status()).toBe(400)
		expect(await response.text()).toContain('Broken')
	})
})
