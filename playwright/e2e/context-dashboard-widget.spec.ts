/*!
 * SPDX-FileCopyrightText: 2026 Nextcloud GmbH and Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

import { type APIRequestContext } from '@playwright/test'
import { test, expect } from '../support/fixtures'
import { ocsRequest, uploadFile, type TestUser } from '../support/api'

test.use({ viewport: { width: 1280, height: 900 } })

const API = '/ocs/v2.php/apps/tables/api/2'

function basicAuth(user: TestUser) {
	return 'Basic ' + Buffer.from(`${user.userId}:${user.password}`).toString('base64')
}

async function createApplicationWithPage(request: APIRequestContext, user: TestUser, name: string) {
	const table = await ocsRequest(request, user, { method: 'POST', url: '/index.php/apps/tables/api/1/tables', data: { title: name + ' table' } })
	const tableId = (await table.json()).id
	const context = await ocsRequest(request, user, {
		method: 'POST',
		url: `${API}/contexts?format=json`,
		data: { name, iconName: 'star', description: '', nodes: [{ id: tableId, type: 0, permissions: 1 }] },
	})
	const contextId = (await context.json()).ocs.data.id
	const page = await ocsRequest(request, user, { method: 'POST', url: `${API}/contexts/${contextId}/pages?format=json`, data: { title: 'Home' } })
	return { contextId, pageId: (await page.json()).ocs.data.id }
}

test.describe('Dashboard widget', () => {
	test('Shows the items of a Nextcloud Dashboard widget for the person who views the page', async ({ userPage: { page, user } }) => {
		await uploadFile(page.request, user, 'favourite-report.txt', 'text/plain', Buffer.from('report'))
		const favourite = await page.request.fetch(`/remote.php/dav/files/${user.userId}/favourite-report.txt`, {
			method: 'PROPPATCH',
			headers: { Authorization: basicAuth(user), 'Content-Type': 'application/xml' },
			data: '<?xml version="1.0"?><d:propertyupdate xmlns:d="DAV:" xmlns:oc="http://owncloud.org/ns"><d:set><d:prop><oc:favorite>1</oc:favorite></d:prop></d:set></d:propertyupdate>',
		})
		expect(favourite.ok()).toBe(true)

		const { contextId, pageId } = await createApplicationWithPage(page.request, user, 'dashboard widget app')
		const saved = await ocsRequest(page.request, user, {
			method: 'PATCH',
			url: `${API}/contexts/${contextId}/pages/${pageId}?format=json`,
			data: { version: 0, widgets: [{ type: 'dashboard', gridX: 0, gridY: 0, gridWidth: 6, gridHeight: 6, settings: { widgetId: 'files-favorites', limit: '5' } }] },
		})
		expect(saved.ok()).toBe(true)

		await page.goto(`/index.php/apps/tables/#/application/${contextId}/page/${pageId}`)
		const items = page.locator('[data-cy="dashboardWidgetItem"]')
		await expect(items).toHaveCount(1, { timeout: 30000 })
		await expect(items.first()).toContainText('favourite-report.txt')
	})

	test('A page widget without a Dashboard widget id is refused, and an unknown id shows an empty state', async ({ userPage: { page, user } }) => {
		const { contextId, pageId } = await createApplicationWithPage(page.request, user, 'dashboard widget rules app')
		const save = (settings: Record<string, string>) => page.request.fetch(`${API}/contexts/${contextId}/pages/${pageId}?format=json`, {
			method: 'PATCH',
			headers: { 'OCS-APIRequest': 'true', 'Content-Type': 'application/json', Authorization: basicAuth(user) },
			data: { version: 0, widgets: [{ type: 'dashboard', gridX: 0, gridY: 0, gridWidth: 6, gridHeight: 6, settings }] },
		})
		expect((await save({})).status()).toBe(400)
		expect((await save({ widgetId: 'no-such-widget' })).ok()).toBe(true)

		await page.goto(`/index.php/apps/tables/#/application/${contextId}/page/${pageId}`)
		await expect(page.getByText('This Dashboard widget is not available')).toBeVisible({ timeout: 30000 })
	})
})
