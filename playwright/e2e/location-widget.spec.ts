/**
 * SPDX-FileCopyrightText: 2026 Nextcloud GmbH and Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

import { test, expect } from '../support/fixtures'
import { ocsRequest } from '../support/api'

const API = '/ocs/v2.php/apps/tables/api/2'

test.describe('A location widget on a detail page', () => {
	for (const width of [1280, 360]) {
		test(`shows the open row's coordinates at ${width} px`, async ({ userPage: { page, user } }) => {
			await page.setViewportSize({ width, height: 900 })
			const request = page.request
			const sites = (await (await ocsRequest(request, user, { method: 'POST', url: '/index.php/apps/tables/api/1/tables', data: { title: 'sites' } })).json()).id
			const number = async (title: string) => (await (await ocsRequest(request, user, { method: 'POST', url: `/index.php/apps/tables/api/1/tables/${sites}/columns`, data: { title, type: 'number', mandatory: false, numberDecimals: 5 } })).json()).id
			const latitude = await number('Latitude')
			const longitude = await number('Longitude')
			const name = (await (await ocsRequest(request, user, { method: 'POST', url: `/index.php/apps/tables/api/1/tables/${sites}/columns`, data: { title: 'Name', type: 'text', subtype: 'line', mandatory: false } })).json()).id
			const row = (await (await ocsRequest(request, user, { method: 'POST', url: `${API}/tables/${sites}/rows?format=json`, data: { data: { [latitude]: 52.37403, [longitude]: 4.88969 } } })).json()).ocs.data.id
			const context = await ocsRequest(request, user, {
				method: 'POST',
				url: `${API}/contexts?format=json`,
				data: { name: 'sites desk', iconName: 'equalizer', description: '', nodes: [{ id: sites, type: 0, permissions: 31 }] },
			})
			const { id: contextId, nodes } = (await context.json()).ocs.data
			const nodeRelId = (Object.values(nodes) as { id: number }[])[0].id
			const detail = (await (await ocsRequest(request, user, { method: 'POST', url: `${API}/contexts/${contextId}/detail-pages?format=json`, data: { title: 'Site', nodeRelId } })).json()).ocs.data
			const widget = (latitudeColumn: number) => ({ type: 'location', gridX: 0, gridY: 0, gridWidth: 6, gridHeight: 6, settings: { latitudeColumn: String(latitudeColumn), longitudeColumn: String(longitude) } })
			await expect(ocsRequest(request, user, { method: 'PATCH', url: `${API}/contexts/${contextId}/pages/${detail.id}?format=json`, data: { version: detail.version, widgets: [widget(name)] } }))
				.rejects.toThrow('is not a number column')
			await ocsRequest(request, user, { method: 'PATCH', url: `${API}/contexts/${contextId}/pages/${detail.id}?format=json`, data: { version: detail.version, widgets: [widget(latitude)] } })

			await page.goto(`/index.php/apps/tables/#/application/${contextId}/page/${detail.id}/row/${row}`)
			const point = page.locator('[data-cy="locationWidgetPoint"]')
			await expect(point).toContainText('52.37403', { timeout: 30000 })
			await expect(point).toContainText('4.88969')
			expect(await page.evaluate(() => document.documentElement.scrollWidth <= window.innerWidth)).toBe(true)
		})
	}
})
