/**
 * SPDX-FileCopyrightText: 2026 Nextcloud GmbH and Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

import { type APIRequestContext } from '@playwright/test'
import { test, expect } from '../support/fixtures'
import { ocsRequest, type TestUser } from '../support/api'

const API = '/ocs/v2.php/apps/tables/api/2'

async function createApplicationWithTable(request: APIRequestContext, user: TestUser, title: string): Promise<{ contextId: number, nodeRelId: number, columnId: number }> {
	const table = await ocsRequest(request, user, { method: 'POST', url: '/index.php/apps/tables/api/1/tables', data: { title } })
	const tableId = (await table.json()).id
	const column = await ocsRequest(request, user, {
		method: 'POST',
		url: `/index.php/apps/tables/api/1/tables/${tableId}/columns`,
		data: { title: 'Name', type: 'text', subtype: 'line', mandatory: false },
	})
	await ocsRequest(request, user, {
		method: 'POST',
		url: `/index.php/apps/tables/api/1/tables/${tableId}/rows`,
		data: { data: { [(await column.json()).id]: 'Printer is jammed' } },
	})
	const res = await ocsRequest(request, user, {
		method: 'POST',
		url: `${API}/contexts?format=json`,
		data: { name: title + ' app', iconName: 'equalizer', description: '', nodes: [{ id: tableId, type: 0, permissions: 1 }] },
	})
	const context = (await res.json()).ocs.data
	return { contextId: context.id, nodeRelId: context.nodes[0].id, columnId: (await column.json()).id }
}

test.describe('List pages of an application', () => {
	for (const width of [1280, 360]) {
		test(`A list page is added from the page dialog at ${width} px`, async ({ userPage: { page, user } }) => {
			await page.setViewportSize({ width, height: 900 })
			const title = `list cases ${width}`
			const { contextId, nodeRelId, columnId } = await createApplicationWithTable(page.request, user, title)

			await page.goto(`/index.php/apps/tables/#/application/${contextId}`)
			await expect(page.locator('[data-cy="contextPageBar"]')).toBeVisible({ timeout: 30000 })
			await page.locator('[data-cy="contextPageAdd"]').click()
			const dialog = page.locator('[data-cy="contextPageForm"]')
			await dialog.locator('[data-cy="contextPageTypeList"]').click()
			await dialog.locator('[data-cy="contextPageTable"] input').click()
			await page.getByRole('option').first().click()
			await dialog.getByRole('textbox', { name: 'Title' }).fill('Open cases')
			await page.screenshot({ path: `screenshots/proto-3456/add-list-page-${width}.png` })
			await dialog.locator('[data-cy="contextPageSubmit"]').click()

			await expect(page).toHaveURL(/\/application\/\d+\/page\/\d+$/)
			await expect(page.locator('[data-cy="contextPageBar"]').getByText('Open cases')).toBeVisible()
			await expect(page.locator('[data-cy="listPageTitle"]')).toHaveText('Open cases')
			await expect(page.locator('[data-cy="listPage"]').getByText('Printer is jammed')).toBeVisible()
			await page.screenshot({ path: `screenshots/proto-3456/list-page-${width}.png` })
			const pageId = Number(page.url().match(/\/page\/(\d+)$/)?.[1])
			const created = await ocsRequest(page.request, user, { method: 'GET', url: `${API}/contexts/${contextId}/pages/${pageId}?format=json` })
			expect((await created.json()).ocs.data).toMatchObject({ pageType: 'list', nodeRelId, listSettings: null })

			const saved = await ocsRequest(page.request, user, {
				method: 'PUT',
				url: `${API}/contexts/${contextId}/pages/${pageId}/list?format=json`,
				data: { listSettings: { columns: [columnId], sort: [{ columnId, mode: 'DESC' }] } },
			})
			expect(saved.status()).toBe(200)
			expect((await saved.json()).ocs.data.listSettings).toEqual({ columns: [columnId], sort: [{ columnId, mode: 'DESC' }], quickFilters: [], opensDetail: true })
		})
	}
})
