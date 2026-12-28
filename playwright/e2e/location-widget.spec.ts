/**
 * SPDX-FileCopyrightText: 2026 Nextcloud GmbH and Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

import { type APIRequestContext } from '@playwright/test'
import { test, expect } from '../support/fixtures'
import { createRandomUser, ocsRequest, type TestUser } from '../support/api'
import { login } from '../support/login'

const API = '/ocs/v2.php/apps/tables/api/2'

/**
 * A sites table with a row at a point, and an application whose detail page on that table
 * carries a location widget.
 *
 * @param request The owner's request context
 * @param user The owner
 * @param permissions The permissions the application's node grants
 */
async function createLocationWidget(request: APIRequestContext, user: TestUser, permissions = 31) {
	const sites = (await (await ocsRequest(request, user, { method: 'POST', url: '/index.php/apps/tables/api/1/tables', data: { title: 'sites' } })).json()).id
	const number = async (title: string) => (await (await ocsRequest(request, user, { method: 'POST', url: `/index.php/apps/tables/api/1/tables/${sites}/columns`, data: { title, type: 'number', mandatory: false, numberDecimals: 5 } })).json()).id
	const latitude = await number('Latitude')
	const longitude = await number('Longitude')
	const name = (await (await ocsRequest(request, user, { method: 'POST', url: `/index.php/apps/tables/api/1/tables/${sites}/columns`, data: { title: 'Name', type: 'text', subtype: 'line', mandatory: false } })).json()).id
	const row = (await (await ocsRequest(request, user, { method: 'POST', url: `${API}/tables/${sites}/rows?format=json`, data: { data: { [latitude]: 52.37403, [longitude]: 4.88969 } } })).json()).ocs.data.id
	const context = await ocsRequest(request, user, {
		method: 'POST',
		url: `${API}/contexts?format=json`,
		data: { name: 'sites desk', iconName: 'equalizer', description: '', nodes: [{ id: sites, type: 0, permissions }] },
	})
	const { id: contextId, nodes } = (await context.json()).ocs.data
	const nodeRelId = (Object.values(nodes) as { id: number }[])[0].id
	const detail = (await (await ocsRequest(request, user, { method: 'POST', url: `${API}/contexts/${contextId}/detail-pages?format=json`, data: { title: 'Site', nodeRelId } })).json()).ocs.data
	const widget = (latitudeColumn: number) => ({ type: 'location', gridX: 0, gridY: 0, gridWidth: 6, gridHeight: 6, settings: { latitudeColumn: String(latitudeColumn), longitudeColumn: String(longitude) } })
	const patch = (latitudeColumn: number) => ocsRequest(request, user, { method: 'PATCH', url: `${API}/contexts/${contextId}/pages/${detail.id}?format=json`, data: { version: detail.version, widgets: [widget(latitudeColumn)] } })
	await expect(patch(name)).rejects.toThrow('is not a number column')
	await patch(latitude)
	return { sites, latitude, longitude, row, contextId, url: `/index.php/apps/tables/#/application/${contextId}/page/${detail.id}/row/${row}` }
}

/**
 * Turns the address search on or off, as an admin does with the app config.
 *
 * @param request A request context
 * @param enabled Whether location widgets may look up addresses
 */
async function setAddressSearch(request: APIRequestContext, enabled: boolean) {
	const response = await request.post('/ocs/v2.php/apps/provisioning_api/api/v1/config/apps/tables/addressSearchEnabled', {
		headers: { 'OCS-APIRequest': 'true', Authorization: 'Basic ' + Buffer.from('admin:admin').toString('base64') },
		form: { value: enabled ? '1' : '0' },
	})
	expect(response.ok()).toBe(true)
}

test.describe('A location widget on a detail page', () => {
	test.afterEach(async ({ request }) => {
		await setAddressSearch(request, false)
	})

	for (const width of [1280, 360]) {
		test(`shows the open row's coordinates at ${width} px`, async ({ userPage: { page, user } }) => {
			await page.setViewportSize({ width, height: 900 })
			const { url } = await createLocationWidget(page.request, user)

			await page.goto(url)
			const point = page.locator('[data-cy="locationWidgetPoint"]')
			await expect(point).toContainText('52.37403', { timeout: 30000 })
			await expect(point).toContainText('4.88969')
			expect(await page.evaluate(() => document.documentElement.scrollWidth <= window.innerWidth)).toBe(true)
		})
	}

	test('saves a new point as an update of the row', async ({ userPage: { page, user } }) => {
		const { sites, latitude, longitude, row, url } = await createLocationWidget(page.request, user)

		await page.goto(url)
		await page.locator('[data-cy="locationWidgetEdit"]').click({ timeout: 30000 })
		const form = page.locator('[data-cy="locationWidgetForm"]')
		await form.getByRole('spinbutton', { name: 'Latitude' }).fill('95')
		await expect(page.locator('[data-cy="locationWidgetSave"]')).toBeDisabled()
		await form.getByRole('spinbutton', { name: 'Latitude' }).fill('51.92250')
		await form.getByRole('spinbutton', { name: 'Longitude' }).fill('4.47917')
		await page.locator('[data-cy="locationWidgetSave"]').click()

		const point = page.locator('[data-cy="locationWidgetPoint"]')
		await expect(point).toContainText('51.9225', { timeout: 30000 })
		await expect(point).toContainText('4.47917')
		const stored = (await (await ocsRequest(page.request, user, { method: 'GET', url: `${API}/tables/${sites}/rows/${row}?format=json` })).json()).ocs.data.data
		const value = (columnId: number) => Number(stored.find((cell: { columnId: number }) => cell.columnId === columnId).value)
		expect(value(latitude)).toBeCloseTo(51.9225, 4)
		expect(value(longitude)).toBeCloseTo(4.47917, 4)
	})

	test('a reader who may not update rows sees the point without the edit control', async ({ userPage: { page, user }, browser, baseURL, request }) => {
		const sharee = await createRandomUser(request)
		const { contextId, url } = await createLocationWidget(page.request, user, 1)
		await ocsRequest(page.request, user, {
			method: 'POST',
			url: '/index.php/apps/tables/api/1/shares',
			data: { nodeId: contextId, nodeType: 'context', receiver: sharee.userId, receiverType: 'user', permissionRead: true, displayMode: 2 },
		})

		const shareeContext = await browser.newContext({ baseURL })
		const shareePage = await shareeContext.newPage()
		await login(shareePage, sharee)
		await shareePage.goto(url)
		await expect(shareePage.locator('[data-cy="locationWidgetPoint"]')).toContainText('52.37403', { timeout: 30000 })
		await expect(shareePage.locator('[data-cy="locationWidgetEdit"]')).toHaveCount(0)
		await shareeContext.close()
	})

	test('offers no address search while an admin has not turned it on', async ({ userPage: { page, user } }) => {
		const { url } = await createLocationWidget(page.request, user)
		await expect(ocsRequest(page.request, user, { method: 'GET', url: `${API}/address-search?format=json&address=Damrak` }))
			.rejects.toThrow('404')

		await page.goto(url)
		await page.locator('[data-cy="locationWidgetEdit"]').click({ timeout: 30000 })
		await expect(page.locator('[data-cy="locationWidgetForm"]')).toBeVisible()
		await expect(page.locator('[data-cy="locationWidgetSearch"]')).toHaveCount(0)
	})

	test('a place found by its address fills the point', async ({ userPage: { page, user }, request }) => {
		const { url } = await createLocationWidget(page.request, user)
		await setAddressSearch(request, true)
		await page.route('**/apps/tables/api/2/address-search**', route => route.fulfill({
			json: { ocs: { meta: { status: 'ok', statuscode: 200 }, data: [{ label: 'Coolsingel 40, Rotterdam', latitude: 51.9225, longitude: 4.47917 }] } },
		}))

		await page.goto(url)
		await page.locator('[data-cy="locationWidgetEdit"]').click({ timeout: 30000 })
		const form = page.locator('[data-cy="locationWidgetForm"]')
		await form.getByRole('textbox', { name: 'Address' }).fill('Coolsingel 40')
		await page.locator('[data-cy="locationWidgetSearch"]').click()
		await form.getByRole('button', { name: 'Coolsingel 40, Rotterdam' }).click()
		await expect(form.getByRole('spinbutton', { name: 'Latitude' })).toHaveValue('51.9225')
		await expect(form.getByRole('spinbutton', { name: 'Longitude' })).toHaveValue('4.47917')
	})
})
