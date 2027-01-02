/*!
 * SPDX-FileCopyrightText: 2026 Nextcloud GmbH and Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

import { test, expect } from '../support/fixtures'
import { ocsRequest } from '../support/api'

test.use({ viewport: { width: 1600, height: 1000 } })

const API = '/ocs/v2.php/apps/tables/api/2'

test.describe('Data widget in the add widget dialog', () => {
	test('The dialog offers the columns of the chosen table to name rows by, without reading a row, and the tiles take that name', async ({ userPage: { page, user } }) => {
		const tableId = (await (await ocsRequest(page.request, user, { method: 'POST', url: '/index.php/apps/tables/api/1/tables', data: { title: 'clients' } })).json()).id
		const columnIds: number[] = []
		for (const title of ['Number', 'Client name']) {
			columnIds.push((await (await ocsRequest(page.request, user, { method: 'POST', url: `/index.php/apps/tables/api/1/tables/${tableId}/columns`, data: { title, type: 'text', subtype: 'line', mandatory: false } })).json()).id)
		}
		// A view saved with the tile layout, so the widget shows its rows as tiles
		const viewId = (await (await ocsRequest(page.request, user, { method: 'POST', url: `/index.php/apps/tables/api/1/tables/${tableId}/views`, data: { title: 'client tiles', layout: 'tiles' } })).json()).id
		await ocsRequest(page.request, user, { method: 'PUT', url: `/index.php/apps/tables/api/1/views/${viewId}`, data: { data: { columns: JSON.stringify(columnIds) } } })
		await ocsRequest(page.request, user, {
			method: 'POST',
			url: `/index.php/apps/tables/api/1/tables/${tableId}/rows`,
			data: { data: { [columnIds[0]]: 'C-0042', [columnIds[1]]: 'Acme' } },
		})
		const context = await ocsRequest(page.request, user, {
			method: 'POST',
			url: `${API}/contexts?format=json`,
			data: { name: 'data widget title', iconName: 'star', description: '', nodes: [{ id: viewId, type: 1, permissions: 1 }] },
		})
		const contextId = (await context.json()).ocs.data.id
		const pageId = (await (await ocsRequest(page.request, user, { method: 'POST', url: `${API}/contexts/${contextId}/pages?format=json`, data: { title: 'Clients' } })).json()).ocs.data.id

		let rowsRead = false
		page.on('request', r => {
			if (/\/rows(\?|$|\/)/.test(r.url()) && r.method() === 'GET') {
				rowsRead = true
			}
		})

		await page.goto(`/index.php/apps/tables/#/application/${contextId}/page/${pageId}`)
		await page.locator('[data-cy="gridPageEdit"]').click({ timeout: 30000 })
		await page.locator('[data-cy="gridPageAddWidget"]').click()
		await page.locator('[data-cy="addWidgetType"] input').click()
		await page.getByRole('option', { name: 'Table or view', exact: true }).click()
		await page.locator('[data-cy="addWidgetNode"] input').click()
		await page.getByRole('option', { name: /client tiles/ }).first().click()

		await page.locator('[data-cy="widgetFieldTitleField"] input').click()
		await expect(page.getByRole('option', { name: 'Client name' })).toBeVisible()
		await expect(page.getByRole('option', { name: 'Number' })).toBeVisible()
		expect(rowsRead).toBe(false)
		// The tiles name a row by its second column unless the widget says otherwise
		await page.getByRole('option', { name: 'Number' }).click()
		await page.locator('[data-cy="addWidgetSubmit"]').click()

		const response = page.waitForResponse(r => /\/pages\/\d+/.test(r.url()) && r.request().method() === 'PATCH')
		await page.locator('[data-cy="gridPageSave"]').click()
		const widgets = (await (await response).json()).ocs.data.widgets
		expect(widgets.find((widget: { type: string }) => widget.type === 'data').settings.titleField).toBe(String(columnIds[0]))

		await page.reload()
		await expect(page.locator('[data-cy="tilesLayoutCard"] .layout-card__title-text').first()).toHaveText('C-0042', { timeout: 30000 })
	})
})
