/*!
 * SPDX-FileCopyrightText: 2026 Nextcloud GmbH and Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

import { test, expect } from '../support/fixtures'
import { ocsRequest } from '../support/api'

const API = '/ocs/v2.php/apps/tables/api/2'

test.describe('Related rows widget', () => {
	test('Lists the rows pointing at the open row, adds and removes a relation by keyboard', async ({ userPage: { page, user } }) => {
		const json = async (options: Parameters<typeof ocsRequest>[2]) => (await (await ocsRequest(page.request, user, options)).json())
		const table = async (title: string) => (await json({ method: 'POST', url: `${API}/tables?format=json`, data: { title } })).ocs.data.id
		const textColumn = async (tableId: number, title: string) => (await json({ method: 'POST', url: `${API}/columns/text?format=json`, data: { baseNodeId: tableId, baseNodeType: 'table', title, subtype: 'line' } })).ocs.data.id
		const row = async (tableId: number, data: Record<string, unknown>) => (await json({ method: 'POST', url: `${API}/tables/${tableId}/rows?format=json`, data: { data } })).ocs.data.id

		const customers = await table('customers')
		const customerName = await textColumn(customers, 'Name')
		const acme = await row(customers, { [customerName]: 'Acme' })
		const orders = await table('orders')
		const orderName = await textColumn(orders, 'Order')
		const created = await page.request.post('/index.php/apps/tables/api/1/columns', {
			headers: { Authorization: 'Basic ' + Buffer.from(`${user.userId}:${user.password}`).toString('base64') },
			data: { tableId: orders, title: 'Customer', type: 'relation', mandatory: false, customSettings: { relationType: 'table', targetId: customers, labelColumn: customerName } },
		})
		expect(created.ok()).toBe(true)
		const customer = (await created.json()).id
		await row(orders, { [orderName]: 'O-1', [customer]: acme })
		await row(orders, { [orderName]: 'O-2' })

		const contextId = (await json({
			method: 'POST',
			url: `${API}/contexts?format=json`,
			data: { name: 'crm', iconName: 'star', description: '', nodes: [{ id: orders, type: 0, permissions: 15 }, { id: customers, type: 0, permissions: 15 }] },
		})).ocs.data.id
		const nodes = (await json({ method: 'GET', url: `${API}/contexts/${contextId}?format=json` })).ocs.data.nodes
		const ordersNode = Number(Object.keys(nodes).find(key => nodes[key].node_id === orders && nodes[key].node_type === 0))
		const pageId = (await json({ method: 'POST', url: `${API}/contexts/${contextId}/pages?format=json`, data: { title: 'Customer' } })).ocs.data.id
		await json({
			method: 'PATCH',
			url: `${API}/contexts/${contextId}/pages/${pageId}?format=json`,
			data: {
				version: 0,
				widgets: [
					{ type: 'relatedrows', gridX: 0, gridY: 0, gridWidth: 12, gridHeight: 8, source: { nodeRelId: ordersNode }, settings: { relationField: String(customer), direction: 'in', titleField: String(orderName) } },
				],
			},
		})

		await page.goto(`/index.php/apps/tables/#/application/${contextId}/page/${pageId}/row/${acme}`)
		const widget = page.locator('[data-cy="relatedRowsWidget"]')
		await expect(widget.locator('[data-cy="relatedRow"]')).toHaveText(['O-1'], { timeout: 30000 })
		await page.keyboard.press('Escape')

		const picker = widget.locator('[data-cy="relatedRowPicker"]')
		await picker.locator('input').focus()
		await page.keyboard.type('O-2')
		await expect(page.getByRole('option', { name: 'O-2' })).toBeVisible()
		await page.keyboard.press('Enter')
		await expect(widget.locator('[data-cy="relatedRow"]')).toHaveText(['O-1', 'O-2'])
		await expect(widget.locator('[data-cy="relatedRowsCount"]')).toHaveText('2 related rows')

		await widget.getByRole('button', { name: 'Remove relation to O-1' }).focus()
		await page.keyboard.press('Enter')
		await expect(widget.locator('[data-cy="relatedRow"]')).toHaveText(['O-2'])

		const rowsLeft = (await json({ method: 'GET', url: `${API}/tables/${orders}/rows?format=json` })).ocs.data.total
		expect(rowsLeft).toBe(2)
	})

	test('Lists the row the open row points at, removes and sets it again', async ({ userPage: { page, user } }) => {
		const json = async (options: Parameters<typeof ocsRequest>[2]) => (await (await ocsRequest(page.request, user, options)).json())
		const table = async (title: string) => (await json({ method: 'POST', url: `${API}/tables?format=json`, data: { title } })).ocs.data.id
		const textColumn = async (tableId: number, title: string) => (await json({ method: 'POST', url: `${API}/columns/text?format=json`, data: { baseNodeId: tableId, baseNodeType: 'table', title, subtype: 'line' } })).ocs.data.id
		const row = async (tableId: number, data: Record<string, unknown>) => (await json({ method: 'POST', url: `${API}/tables/${tableId}/rows?format=json`, data: { data } })).ocs.data.id

		const customers = await table('customers')
		const customerName = await textColumn(customers, 'Name')
		const acme = await row(customers, { [customerName]: 'Acme' })
		await row(customers, { [customerName]: 'Globex' })
		const orders = await table('orders')
		const orderName = await textColumn(orders, 'Order')
		const created = await page.request.post('/index.php/apps/tables/api/1/columns', {
			headers: { Authorization: 'Basic ' + Buffer.from(`${user.userId}:${user.password}`).toString('base64') },
			data: { tableId: orders, title: 'Customer', type: 'relation', mandatory: false, customSettings: { relationType: 'table', targetId: customers, labelColumn: customerName } },
		})
		expect(created.ok()).toBe(true)
		const customer = (await created.json()).id
		const order = await row(orders, { [orderName]: 'O-1', [customer]: acme })

		const contextId = (await json({
			method: 'POST',
			url: `${API}/contexts?format=json`,
			data: { name: 'crm', iconName: 'star', description: '', nodes: [{ id: orders, type: 0, permissions: 15 }, { id: customers, type: 0, permissions: 15 }] },
		})).ocs.data.id
		const nodes = (await json({ method: 'GET', url: `${API}/contexts/${contextId}?format=json` })).ocs.data.nodes
		const customersNode = Number(Object.keys(nodes).find(key => nodes[key].node_id === customers && nodes[key].node_type === 0))
		const pageId = (await json({ method: 'POST', url: `${API}/contexts/${contextId}/pages?format=json`, data: { title: 'Order' } })).ocs.data.id
		await json({
			method: 'PATCH',
			url: `${API}/contexts/${contextId}/pages/${pageId}?format=json`,
			data: {
				version: 0,
				widgets: [
					{ type: 'relatedrows', gridX: 0, gridY: 0, gridWidth: 12, gridHeight: 8, source: { nodeRelId: customersNode }, settings: { relationField: String(customer), direction: 'out', titleField: String(customerName) } },
				],
			},
		})

		await page.goto(`/index.php/apps/tables/#/application/${contextId}/page/${pageId}/row/${order}`)
		const widget = page.locator('[data-cy="relatedRowsWidget"]')
		await expect(widget.locator('[data-cy="relatedRow"]')).toHaveText(['Acme'], { timeout: 30000 })
		await page.keyboard.press('Escape')

		await widget.getByRole('button', { name: 'Remove relation to Acme' }).focus()
		await page.keyboard.press('Enter')
		await expect(widget.locator('[data-cy="relatedRow"]')).toHaveCount(0)
		await expect(widget.locator('[data-cy="relatedRowsCount"]')).toHaveText('0 related rows')

		const picker = widget.locator('[data-cy="relatedRowPicker"]')
		await picker.locator('input').focus()
		await page.keyboard.type('Globex')
		await expect(page.getByRole('option', { name: 'Globex' })).toBeVisible()
		await page.keyboard.press('Enter')
		await expect(widget.locator('[data-cy="relatedRow"]')).toHaveText(['Globex'])
	})
})
