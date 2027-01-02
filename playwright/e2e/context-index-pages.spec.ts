/*!
 * SPDX-FileCopyrightText: 2026 Nextcloud GmbH and Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

import { type APIRequestContext, type Page } from '@playwright/test'
import { test, expect } from '../support/fixtures'
import { ocsRequest, type TestUser } from '../support/api'

const API = '/ocs/v2.php/apps/tables/api/2'
const ROW_COUNT = 60
const PAGE_SIZE = 25

async function createTableWithRows(request: APIRequestContext, user: TestUser, title: string, rowCount: number): Promise<number> {
	const table = await ocsRequest(request, user, { method: 'POST', url: '/index.php/apps/tables/api/1/tables', data: { title } })
	const tableId = (await table.json()).id
	const column = await ocsRequest(request, user, {
		method: 'POST',
		url: `/index.php/apps/tables/api/1/tables/${tableId}/columns`,
		data: { title: 'Name', type: 'text', subtype: 'line', mandatory: false },
	})
	const columnId = (await column.json()).id
	for (let number = 1; number <= rowCount; number++) {
		await ocsRequest(request, user, {
			method: 'POST',
			url: `/index.php/apps/tables/api/1/tables/${tableId}/rows`,
			data: { data: { [columnId]: `row ${String(number).padStart(2, '0')}` } },
		})
	}
	return tableId
}

async function createApplication(request: APIRequestContext, user: TestUser, name: string, tableId: number): Promise<number> {
	const res = await ocsRequest(request, user, {
		method: 'POST',
		url: `${API}/contexts?format=json`,
		data: { name, iconName: 'equalizer', description: '', nodes: [{ id: tableId, type: 0, permissions: 1 }] },
	})
	return (await res.json()).ocs.data.id
}

async function createIndexPage(request: APIRequestContext, user: TestUser, contextId: number, title: string, tableId: number): Promise<void> {
	const application = await ocsRequest(request, user, { method: 'GET', url: `${API}/contexts/${contextId}?format=json` })
	const nodes = (await application.json()).ocs.data.nodes as Record<string, { node_id: number, node_type: number }>
	const nodeRelId = Number(Object.keys(nodes).find(key => Number(nodes[key].node_id) === tableId && Number(nodes[key].node_type) === 0))
	await ocsRequest(request, user, {
		method: 'POST',
		url: `${API}/contexts/${contextId}/index-pages?format=json`,
		data: { title, nodeRelId, settings: { limit: PAGE_SIZE } },
	})
}

async function openIndexPage(page: Page, contextId: number, title: string) {
	await page.goto(`/index.php/apps/tables/#/application/${contextId}`)
	await page.getByRole('tab', { name: title }).click()
	await expect(page.locator('[data-cy="indexPage"]')).toBeVisible({ timeout: 30000 })
}

test.describe('Index pages of an application', () => {
	test('An index page lists the rows of its table page by page', async ({ userPage: { page, user } }) => {
		const tableId = await createTableWithRows(page.request, user, 'index page table', ROW_COUNT)
		const contextId = await createApplication(page.request, user, 'index page app', tableId)
		await createIndexPage(page.request, user, contextId, 'All rows', tableId)

		await openIndexPage(page, contextId, 'All rows')

		const position = page.locator('[data-cy="indexPagePosition"]')
		await expect(position).toHaveText('Page 1 of 3', { timeout: 30000 })
		await expect(page.locator('.index-page__table tbody tr')).toHaveCount(PAGE_SIZE)
		await expect(page.locator('[data-cy="indexPagePrevious"]')).toBeDisabled()

		await page.locator('[data-cy="indexPageNext"]').click()
		await expect(position).toHaveText('Page 2 of 3')
		await page.locator('[data-cy="indexPageNext"]').click()
		await expect(position).toHaveText('Page 3 of 3')
		await expect(page.locator('.index-page__table tbody tr')).toHaveCount(ROW_COUNT - 2 * PAGE_SIZE)
		await expect(page.locator('[data-cy="indexPageNext"]')).toBeDisabled()
	})
	test('An index page renders each cell by the type of its column', async ({ userPage: { page, user } }) => {
		const table = await ocsRequest(page.request, user, { method: 'POST', url: '/index.php/apps/tables/api/1/tables', data: { title: 'typed cells table' } })
		const tableId = (await table.json()).id
		const addColumn = async (data: Record<string, unknown>): Promise<number> => {
			const res = await ocsRequest(page.request, user, { method: 'POST', url: `/index.php/apps/tables/api/1/tables/${tableId}/columns`, data: { mandatory: false, ...data } })
			return (await res.json()).id
		}
		const nameId = await addColumn({ title: 'Name', type: 'text', subtype: 'line' })
		const amountId = await addColumn({ title: 'Amount', type: 'number', numberDecimals: 2 })
		const dayId = await addColumn({ title: 'Day', type: 'datetime', subtype: 'date' })
		const stateColumn = await ocsRequest(page.request, user, {
			method: 'POST',
			url: `/index.php/apps/tables/api/1/tables/${tableId}/columns`,
			data: { title: 'State', type: 'selection', mandatory: false, selectionOptions: JSON.stringify([{ id: 1, label: 'Open' }, { id: 2, label: 'Done' }]) },
		})
		const stateId = (await stateColumn.json()).id
		await ocsRequest(page.request, user, {
			method: 'POST',
			url: `/index.php/apps/tables/api/1/tables/${tableId}/rows`,
			data: { data: { [nameId]: 'Invoice', [amountId]: 1234.5, [dayId]: '2026-03-05', [stateId]: 2 } },
		})
		const contextId = await createApplication(page.request, user, 'typed cells app', tableId)
		await createIndexPage(page.request, user, contextId, 'Typed', tableId)

		await openIndexPage(page, contextId, 'Typed')

		const row = page.locator('.index-page__table tbody tr').first()
		await expect(row).toContainText('Invoice', { timeout: 30000 })
		await expect(row).toContainText('1,234.50')
		await expect(row).toContainText('Mar 5, 2026')
		await expect(row).toContainText('Done')
		await expect(row).not.toContainText('2026-03-05')
	})
	test('A relation cell shows the title of the row it points at', async ({ userPage: { page, user } }) => {
		const target = await ocsRequest(page.request, user, { method: 'POST', url: '/index.php/apps/tables/api/1/tables', data: { title: 'customers table' } })
		const targetId = (await target.json()).id
		const targetName = await ocsRequest(page.request, user, {
			method: 'POST',
			url: `/index.php/apps/tables/api/1/tables/${targetId}/columns`,
			data: { title: 'Name', type: 'text', subtype: 'line', mandatory: false },
		})
		const targetNameId = (await targetName.json()).id
		const customer = await ocsRequest(page.request, user, {
			method: 'POST',
			url: `/index.php/apps/tables/api/1/tables/${targetId}/rows`,
			data: { data: { [targetNameId]: 'Acme Corporation' } },
		})
		const customerId = (await customer.json()).id

		const table = await ocsRequest(page.request, user, { method: 'POST', url: '/index.php/apps/tables/api/1/tables', data: { title: 'orders table' } })
		const tableId = (await table.json()).id
		const title = await ocsRequest(page.request, user, {
			method: 'POST',
			url: `/index.php/apps/tables/api/1/tables/${tableId}/columns`,
			data: { title: 'Order', type: 'text', subtype: 'line', mandatory: false },
		})
		const titleId = (await title.json()).id
		const relation = await ocsRequest(page.request, user, {
			method: 'POST',
			url: `/index.php/apps/tables/api/1/tables/${tableId}/columns`,
			data: {
				title: 'Customer',
				type: 'relation',
				mandatory: false,
				customSettings: { relationType: 'table', targetId, labelColumn: targetNameId },
			},
		})
		expect(relation.ok()).toBeTruthy()
		const relationId = (await relation.json()).id
		await ocsRequest(page.request, user, {
			method: 'POST',
			url: `/index.php/apps/tables/api/1/tables/${tableId}/rows`,
			data: { data: { [titleId]: 'Order 1', [relationId]: customerId } },
		})
		const contextId = await createApplication(page.request, user, 'relation cells app', tableId)
		await createIndexPage(page.request, user, contextId, 'Orders', tableId)

		await openIndexPage(page, contextId, 'Orders')

		const row = page.locator('.index-page__table tbody tr').first()
		await expect(row).toContainText('Order 1', { timeout: 30000 })
		await expect(row).toContainText('Acme Corporation')
		await expect(row).not.toContainText('Not accessible')
	})
	test('A row has a menu on right click and a sidebar on click', async ({ userPage: { page, user } }) => {
		const table = await ocsRequest(page.request, user, { method: 'POST', url: '/index.php/apps/tables/api/1/tables', data: { title: 'row menu table' } })
		const tableId = (await table.json()).id
		const column = await ocsRequest(page.request, user, {
			method: 'POST',
			url: `/index.php/apps/tables/api/1/tables/${tableId}/columns`,
			data: { title: 'Name', type: 'text', subtype: 'line', mandatory: false },
		})
		const columnId = (await column.json()).id
		await ocsRequest(page.request, user, {
			method: 'POST',
			url: `/index.php/apps/tables/api/1/tables/${tableId}/rows`,
			data: { data: { [columnId]: 'Menu row' } },
		})
		const contextId = await createApplication(page.request, user, 'row menu app', tableId)
		await createIndexPage(page.request, user, contextId, 'Menu', tableId)

		await openIndexPage(page, contextId, 'Menu')

		const row = page.locator('[data-cy="indexPageTable"] tbody tr').first()
		await expect(row).toContainText('Menu row', { timeout: 30000 })

		await row.click({ button: 'right' })
		await expect(page.getByRole('menuitem', { name: 'Open row' })).toBeVisible()
		await page.keyboard.press('Escape')

		await row.click()
		const sidebar = page.locator('[data-cy="indexRowSidebar"]')
		await expect(sidebar).toContainText('Name')
		await expect(sidebar).toContainText('Menu row')
	})
})
