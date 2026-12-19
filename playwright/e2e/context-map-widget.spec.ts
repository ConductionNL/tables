/**
 * SPDX-FileCopyrightText: 2026 Nextcloud GmbH and Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

import { test, expect } from '../support/fixtures'
import { ocsRequest } from '../support/api'

const API = '/ocs/v2.php/apps/tables/api/2'

test.describe('Map widget', () => {
	test('Rows with coordinates become points that open the row, without tiles when no tile server is set', async ({ userPage: { page, user } }) => {
		const tableId = (await (await ocsRequest(page.request, user, { method: 'POST', url: `${API}/tables?format=json`, data: { title: 'map places' } })).json()).ocs.data.id
		const name = (await (await ocsRequest(page.request, user, { method: 'POST', url: `${API}/columns/text?format=json`, data: { baseNodeId: tableId, baseNodeType: 'table', title: 'Name', subtype: 'line' } })).json()).ocs.data.id
		const coordinate = async (title: string, limit: number) => (await (await ocsRequest(page.request, user, {
			method: 'POST',
			url: `${API}/columns/number?format=json`,
			data: { baseNodeId: tableId, baseNodeType: 'table', title, numberDecimals: 6, numberMin: -limit, numberMax: limit },
		})).json()).ocs.data.id
		const lat = await coordinate('Latitude', 90)
		const lng = await coordinate('Longitude', 180)
		for (const [place, y, x] of [['Amsterdam', 52.3676, 4.9041], ['Utrecht', 52.0907, 5.1214], ['Groningen', 53.2194, 6.5665]] as const) {
			await ocsRequest(page.request, user, { method: 'POST', url: `${API}/tables/${tableId}/rows?format=json`, data: { data: { [name]: place, [lat]: y, [lng]: x } } })
		}
		await ocsRequest(page.request, user, { method: 'POST', url: `${API}/tables/${tableId}/rows?format=json`, data: { data: { [name]: 'Nowhere' } } })
		const contextId = (await (await ocsRequest(page.request, user, {
			method: 'POST',
			url: `${API}/contexts?format=json`,
			data: { name: 'map', iconName: 'star', description: '', nodes: [{ id: tableId, type: 0, permissions: 1 }] },
		})).json()).ocs.data.id
		const nodeRelId = Number(Object.keys((await (await ocsRequest(page.request, user, { method: 'GET', url: `${API}/contexts/${contextId}?format=json` })).json()).ocs.data.nodes)[0])
		const pageId = (await (await ocsRequest(page.request, user, { method: 'POST', url: `${API}/contexts/${contextId}/pages?format=json`, data: { title: 'Places' } })).json()).ocs.data.id
		const saved = await ocsRequest(page.request, user, {
			method: 'PATCH',
			url: `${API}/contexts/${contextId}/pages/${pageId}?format=json`,
			data: {
				version: 0,
				widgets: [
					{ type: 'map', gridX: 0, gridY: 0, gridWidth: 12, gridHeight: 10, source: { nodeRelId }, settings: { latitudeField: String(lat), longitudeField: String(lng), titleField: String(name) } },
				],
			},
		})
		expect(saved.ok()).toBe(true)

		const external: string[] = []
		page.on('request', request => {
			if (request.resourceType() === 'image' && new URL(request.url()).origin !== new URL(page.url()).origin) {
				external.push(request.url())
			}
		})
		await page.goto(`/index.php/apps/tables/#/application/${contextId}/page/${pageId}`)

		const widget = page.locator('[data-cy="mapWidget"]')
		await expect(widget.locator('path.leaflet-interactive')).toHaveCount(3, { timeout: 30000 })
		await expect(widget).toContainText('an administrator has not set a tile server')

		await widget.getByText('3 points').click()
		await expect(widget.locator('[data-cy="mapWidgetPoint"]')).toHaveText(['Amsterdam', 'Utrecht', 'Groningen'])
		await widget.locator('[data-cy="mapWidgetPoint"]').nth(1).focus()
		await page.keyboard.press('Enter')
		await expect(page).toHaveURL(new RegExp(`/application/${contextId}/page/${pageId}/row/\\d+$`))
		await expect(page.locator('[data-cy="editRowModal"]').getByRole('textbox').first()).toHaveValue('Utrecht')
		expect(external).toEqual([])
	})

	test('A json column with GeoJSON shows a point and an area per row, also as a list', async ({ userPage: { page, user } }) => {
		const tableId = (await (await ocsRequest(page.request, user, { method: 'POST', url: `${API}/tables?format=json`, data: { title: 'map areas' } })).json()).ocs.data.id
		const name = (await (await ocsRequest(page.request, user, { method: 'POST', url: `${API}/columns/text?format=json`, data: { baseNodeId: tableId, baseNodeType: 'table', title: 'Name', subtype: 'line' } })).json()).ocs.data.id
		const shape = (await (await ocsRequest(page.request, user, { method: 'POST', url: `${API}/columns/json?format=json`, data: { baseNodeId: tableId, baseNodeType: 'table', title: 'Shape' } })).json()).ocs.data.id
		const square = { type: 'Polygon', coordinates: [[[4.85, 52.35], [4.95, 52.35], [4.95, 52.40], [4.85, 52.40], [4.85, 52.35]]] }
		await ocsRequest(page.request, user, { method: 'POST', url: `${API}/tables/${tableId}/rows?format=json`, data: { data: { [name]: 'Centre', [shape]: JSON.stringify(square) } } })
		await ocsRequest(page.request, user, { method: 'POST', url: `${API}/tables/${tableId}/rows?format=json`, data: { data: { [name]: 'Station', [shape]: JSON.stringify({ type: 'Feature', properties: {}, geometry: { type: 'Point', coordinates: [5.11, 52.09] } }) } } })
		await ocsRequest(page.request, user, { method: 'POST', url: `${API}/tables/${tableId}/rows?format=json`, data: { data: { [name]: 'Not a place', [shape]: JSON.stringify({ type: 'Circle' }) } } })
		const contextId = (await (await ocsRequest(page.request, user, {
			method: 'POST',
			url: `${API}/contexts?format=json`,
			data: { name: 'areas', iconName: 'star', description: '', nodes: [{ id: tableId, type: 0, permissions: 1 }] },
		})).json()).ocs.data.id
		const nodeRelId = Number(Object.keys((await (await ocsRequest(page.request, user, { method: 'GET', url: `${API}/contexts/${contextId}?format=json` })).json()).ocs.data.nodes)[0])
		const pageId = (await (await ocsRequest(page.request, user, { method: 'POST', url: `${API}/contexts/${contextId}/pages?format=json`, data: { title: 'Areas' } })).json()).ocs.data.id
		const saved = await ocsRequest(page.request, user, {
			method: 'PATCH',
			url: `${API}/contexts/${contextId}/pages/${pageId}?format=json`,
			data: {
				version: 0,
				widgets: [
					{ type: 'map', gridX: 0, gridY: 0, gridWidth: 12, gridHeight: 10, source: { nodeRelId }, settings: { geometry: 'geojson', geojsonField: String(shape), titleField: String(name) } },
				],
			},
		})
		expect(saved.ok()).toBe(true)

		await page.goto(`/index.php/apps/tables/#/application/${contextId}/page/${pageId}`)
		const widget = page.locator('[data-cy="mapWidget"]')
		await expect(widget.locator('path.leaflet-interactive')).toHaveCount(2, { timeout: 30000 })
		await widget.getByText('2 points').click()
		await expect(widget.locator('[data-cy="mapWidgetPoint"]')).toHaveText(['Centre', 'Station'])
		await widget.locator('[data-cy="mapWidgetPoint"]').first().focus()
		await page.keyboard.press('Enter')
		await expect(page).toHaveURL(new RegExp(`/application/${contextId}/page/${pageId}/row/\\d+$`))
	})
})
