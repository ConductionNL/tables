/*!
 * SPDX-FileCopyrightText: 2026 Nextcloud GmbH and Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

import { test, expect } from '../support/fixtures'
import { ocsRequest } from '../support/api'

const API = '/ocs/v2.php/apps/tables/api/2'

test.describe('Object table widget: edit and quick edit', () => {
	test('quick edits the configured field of a row and saves it through the row route', async ({ userPage: { page, user } }) => {
		const tableId = (await (await ocsRequest(page.request, user, { method: 'POST', url: `${API}/tables?format=json`, data: { title: 'quick edit cases' } })).json()).ocs.data.id
		const column = async (title: string) => (await (await ocsRequest(page.request, user, { method: 'POST', url: `${API}/columns/text?format=json`, data: { baseNodeId: tableId, baseNodeType: 'table', title, subtype: 'line' } })).json()).ocs.data.id
		const title = await column('Title')
		const status = await column('Status')
		await ocsRequest(page.request, user, { method: 'POST', url: `${API}/tables/${tableId}/rows?format=json`, data: { data: { [title]: 'Broken street light', [status]: 'open' } } })
		const contextId = (await (await ocsRequest(page.request, user, {
			method: 'POST',
			url: `${API}/contexts?format=json`,
			data: { name: 'quick edit', iconName: 'star', description: '', nodes: [{ id: tableId, type: 0, permissions: 15 }] },
		})).json()).ocs.data.id
		const nodeRelId = Number(Object.keys((await (await ocsRequest(page.request, user, { method: 'GET', url: `${API}/contexts/${contextId}?format=json` })).json()).ocs.data.nodes)[0])
		const pageId = (await (await ocsRequest(page.request, user, { method: 'POST', url: `${API}/contexts/${contextId}/pages?format=json`, data: { title: 'Cases' } })).json()).ocs.data.id
		const saved = await ocsRequest(page.request, user, {
			method: 'PATCH',
			url: `${API}/contexts/${contextId}/pages/${pageId}?format=json`,
			data: {
				version: 0,
				widgets: [
					{ type: 'objecttable', gridX: 0, gridY: 0, gridWidth: 12, gridHeight: 8, source: { nodeRelId }, settings: { columns: `${title},${status}`, quickEditColumns: String(status) } },
				],
			},
		})
		expect(saved.ok()).toBe(true)
		await page.goto(`/index.php/apps/tables/#/application/${contextId}/page/${pageId}`)

		const widget = page.locator('[data-cy="objectTableWidget"]')
		await expect(widget.locator('[data-cy="objectTableEdit"]')).toHaveCount(1)
		await widget.locator('[data-cy="objectTableQuickEdit"]').click()
		const dialog = page.locator('[data-cy="rowFormDialog"]')
		await expect(dialog.locator(`[data-cy="rowFormField-${title}"]`)).toHaveCount(0)
		const field = dialog.locator(`[data-cy="rowFormField-${status}"] input`)
		await field.fill('closed')
		await dialog.locator('[data-cy="rowFormSave"]').click()
		await expect(dialog).toHaveCount(0)
		await expect(widget).toContainText('closed')
	})
})
