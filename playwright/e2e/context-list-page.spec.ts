/*!
 * SPDX-FileCopyrightText: 2026 Nextcloud GmbH and Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

import { type APIRequestContext } from '@playwright/test'
import { test, expect } from '../support/fixtures'
import { ocsRequest, type TestUser } from '../support/api'

const API = '/ocs/v2.php/apps/tables/api/2'

async function createApplicationWithTable(request: APIRequestContext, user: TestUser, title: string): Promise<{ contextId: number, nodeRelId: number, columnId: number, tableId: number }> {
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
	return { contextId: context.id, nodeRelId: (Object.values(context.nodes) as Array<{ id: number }>)[0].id, columnId: (await column.json()).id, tableId }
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
				url: `${API}/applications/${contextId}/pages/${pageId}/list?format=json`,
				data: { listSettings: { columns: [columnId], sort: [{ columnId, mode: 'DESC' }] } },
			})
			expect(saved.status()).toBe(200)
			expect((await saved.json()).ocs.data.listSettings).toEqual({ columns: [columnId], sort: [{ columnId, mode: 'DESC' }], quickFilters: [], opensDetail: true })
		})
	}

	for (const width of [1280, 360]) {
		test(`The list of a list page is configured in its dialog at ${width} px`, async ({ userPage: { page, user } }) => {
			await page.setViewportSize({ width, height: 900 })
			const { contextId, nodeRelId, columnId, tableId } = await createApplicationWithTable(page.request, user, `list config ${width}`)
			await ocsRequest(page.request, user, { method: 'POST', url: `/index.php/apps/tables/api/1/tables/${tableId}/rows`, data: { data: { [columnId]: 'Toner is empty' } } })
			const created = await ocsRequest(page.request, user, {
				method: 'POST',
				url: `${API}/applications/${contextId}/list-pages?format=json`,
				data: { title: 'Open cases', nodeRelId },
			})
			const pageId = (await created.json()).ocs.data.id

			await page.goto(`/index.php/apps/tables/#/application/${contextId}/page/${pageId}`)
			await expect(page.locator('[data-cy="listPage"]').getByText('Printer is jammed')).toBeVisible({ timeout: 30000 })
			await page.locator('[data-cy="listPageActions"] button').first().click()
			await page.locator('[data-cy="listPageConfigure"]').click()
			const dialog = page.locator('[data-cy="listSettingsDialog"]')
			await dialog.locator('[data-cy="listSettingsSort"] input').click()
			await page.getByRole('option').first().click()
			await dialog.getByRole('radio', { name: 'Descending' }).check({ force: true })
			await expect(dialog.getByRole('radio', { name: 'Descending' })).toBeChecked()
			await page.screenshot({ path: `screenshots/proto-3456/configure-list-${width}.png` })
			await dialog.locator('[data-cy="listSettingsSubmit"]').click()
			await expect(dialog).toBeHidden()

			const saved = await ocsRequest(page.request, user, { method: 'GET', url: `${API}/contexts/${contextId}/pages/${pageId}?format=json` })
			expect((await saved.json()).ocs.data.listSettings).toEqual({ columns: [], sort: [{ columnId, mode: 'DESC' }], quickFilters: [], opensDetail: true })
			await expect(page.locator('[data-cy="listPage"] tbody tr').first()).toContainText('Toner is empty')
			await page.reload()
			await expect(page.locator('[data-cy="listPage"] tbody tr').first()).toContainText('Toner is empty', { timeout: 30000 })
		})
	}

	test('A list page shows only the columns it lists', async ({ userPage: { page, user } }) => {
		const { contextId, nodeRelId, columnId, tableId } = await createApplicationWithTable(page.request, user, 'list columns')
		await ocsRequest(page.request, user, {
			method: 'POST',
			url: `/index.php/apps/tables/api/1/tables/${tableId}/columns`,
			data: { title: 'Status', type: 'text', subtype: 'line', mandatory: false },
		})
		const created = await ocsRequest(page.request, user, { method: 'POST', url: `${API}/applications/${contextId}/list-pages?format=json`, data: { title: 'Names only', nodeRelId } })
		const pageId = (await created.json()).ocs.data.id
		const saved = await ocsRequest(page.request, user, { method: 'PUT', url: `${API}/applications/${contextId}/pages/${pageId}/list?format=json`, data: { listSettings: { columns: [columnId] } } })
		expect(saved.status()).toBe(200)

		await page.goto(`/index.php/apps/tables/#/application/${contextId}/page/${pageId}`)
		const list = page.locator('[data-cy="listPage"]')
		await expect(list.getByText('Printer is jammed')).toBeVisible({ timeout: 30000 })
		await expect(list.locator('thead')).toContainText('Name')
		await expect(list.locator('thead')).not.toContainText('Status')
	})

	for (const width of [1280, 360]) {
		test(`The quick filters of a list page filter its rows at ${width} px`, async ({ userPage: { page, user } }) => {
			await page.setViewportSize({ width, height: 900 })
			const { contextId, nodeRelId, columnId, tableId } = await createApplicationWithTable(page.request, user, `list filters ${width}`)
			await ocsRequest(page.request, user, { method: 'POST', url: `/index.php/apps/tables/api/1/tables/${tableId}/rows`, data: { data: { [columnId]: 'Toner is empty' } } })
			const created = await ocsRequest(page.request, user, { method: 'POST', url: `${API}/applications/${contextId}/list-pages?format=json`, data: { title: 'Open cases', nodeRelId } })
			const pageId = (await created.json()).ocs.data.id
			const saved = await ocsRequest(page.request, user, { method: 'PUT', url: `${API}/applications/${contextId}/pages/${pageId}/list?format=json`, data: { listSettings: { quickFilters: [columnId] } } })
			expect(saved.status()).toBe(200)

			await page.goto(`/index.php/apps/tables/#/application/${contextId}/page/${pageId}`)
			const list = page.locator('[data-cy="listPage"]')
			await expect(list.getByText('Printer is jammed')).toBeVisible({ timeout: 30000 })
			await expect(list.getByText('Toner is empty')).toBeVisible()
			const filter = page.locator('[data-cy="listPageQuickFilters"]').getByRole('textbox', { name: 'Name' })
			await filter.fill('toner')
			await expect(list.getByText('Toner is empty')).toBeVisible()
			await expect(list.getByText('Printer is jammed')).toBeHidden()
			await page.screenshot({ path: `screenshots/proto-3456/quick-filter-${width}.png` })

			await filter.fill('')
			await expect(list.getByText('Printer is jammed')).toBeVisible()
			const stored = await ocsRequest(page.request, user, { method: 'GET', url: `${API}/contexts/${contextId}/pages/${pageId}?format=json` })
			expect((await stored.json()).ocs.data.listSettings.quickFilters).toEqual([columnId])
		})
	}

	for (const width of [1280, 360]) {
		test(`The dialog keeps and edits more than one sort rule at ${width} px`, async ({ userPage: { page, user } }) => {
			await page.setViewportSize({ width, height: 900 })
			const { contextId, nodeRelId, columnId, tableId } = await createApplicationWithTable(page.request, user, `list sort rules ${width}`)
			const status = await ocsRequest(page.request, user, {
				method: 'POST',
				url: `/index.php/apps/tables/api/1/tables/${tableId}/columns`,
				data: { title: 'Status', type: 'text', subtype: 'line', mandatory: false },
			})
			const statusId = (await status.json()).id
			const created = await ocsRequest(page.request, user, { method: 'POST', url: `${API}/applications/${contextId}/list-pages?format=json`, data: { title: 'Open cases', nodeRelId } })
			const pageId = (await created.json()).ocs.data.id
			await ocsRequest(page.request, user, {
				method: 'PUT',
				url: `${API}/applications/${contextId}/pages/${pageId}/list?format=json`,
				data: { listSettings: { sort: [{ columnId: statusId, mode: 'DESC' }, { columnId, mode: 'ASC' }] } },
			})

			await page.goto(`/index.php/apps/tables/#/application/${contextId}/page/${pageId}`)
			await expect(page.locator('[data-cy="listPage"]').getByText('Printer is jammed')).toBeVisible({ timeout: 30000 })
			await page.locator('[data-cy="listPageActions"] button').first().click()
			await page.locator('[data-cy="listPageConfigure"]').click()
			const dialog = page.locator('[data-cy="listSettingsDialog"]')
			await expect(dialog.locator('[data-cy="listSettingsSortRule0"]')).toContainText('Status')
			await expect(dialog.locator('[data-cy="listSettingsSortRule1"]')).toContainText('Name')
			await expect(dialog.locator('[data-cy="listSettingsSortAdd"]')).toBeHidden()
			await page.waitForTimeout(500)
			await page.screenshot({ path: `screenshots/proto-3456/sort-rules-${width}.png` })

			await dialog.locator('[data-cy="listSettingsSortRemove1"]').click()
			await expect(dialog.locator('[data-cy="listSettingsSortRule1"]')).toHaveCount(0)
			await dialog.locator('[data-cy="listSettingsSortAdd"]').click()
			await dialog.locator('[data-cy="listSettingsSort1"] input').click()
			await expect(page.getByRole('option')).toHaveCount(1)
			await page.getByRole('option').first().click()
			await dialog.locator('[data-cy="listSettingsSubmit"]').click()
			await expect(dialog).toBeHidden()

			const saved = await ocsRequest(page.request, user, { method: 'GET', url: `${API}/contexts/${contextId}/pages/${pageId}?format=json` })
			expect((await saved.json()).ocs.data.listSettings.sort).toEqual([{ columnId: statusId, mode: 'DESC' }, { columnId, mode: 'ASC' }])
		})
	}
})
