/*!
 * SPDX-FileCopyrightText: 2026 Nextcloud GmbH and Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

import { type APIRequestContext, type Page } from '@playwright/test'
import { test, expect } from '../support/fixtures'
import { ocsRequest, type TestUser } from '../support/api'

// The grid only arranges at 12 columns, which needs the width next to the app navigation
test.use({ viewport: { width: 1600, height: 1000 } })

const API = '/ocs/v2.php/apps/tables/api/2'

async function createApplicationViaApi(request: APIRequestContext, user: TestUser, name: string): Promise<number> {
	const table = await ocsRequest(request, user, { method: 'POST', url: '/index.php/apps/tables/api/1/tables', data: { title: name + ' table' } })
	const tableId = (await table.json()).id
	const res = await ocsRequest(request, user, {
		method: 'POST',
		url: `${API}/contexts?format=json`,
		data: { name, iconName: 'equalizer', description: '', nodes: [{ id: tableId, type: 0, permissions: 1 }] },
	})
	return (await res.json()).ocs.data.id
}

async function addTextWidget(page: Page, text: string) {
	await page.locator('[data-cy="gridPageAddWidget"]').click()
	await page.locator('[data-cy="addWidgetType"] input').click()
	await page.getByRole('option', { name: 'Text', exact: true }).click()
	await page.locator('input[data-cy="addWidgetTitle"], [data-cy="addWidgetTitle"] input').fill(text)
	await page.locator('[data-cy="widgetFieldText"] textarea').fill(text)
	await page.locator('[data-cy="addWidgetSubmit"]').click()
}

function gridItemOf(page: Page, text: string) {
	return page.locator('[data-cy="gridItem"]', { hasText: text })
}

test.describe('The own layout of a user on a grid page', () => {
	test('A user drags a widget by its header, keeps it after a reload and resets it', async ({ userPage: { page, user } }) => {
		const contextId = await createApplicationViaApi(page.request, user, 'own layout app')
		await page.goto(`/index.php/apps/tables/#/application/${contextId}`)
		await expect(page.locator('[data-cy="startPageGrid"]')).toBeVisible({ timeout: 30000 })

		await page.locator('[data-cy="gridPageEdit"]').click()
		await addTextWidget(page, 'Moving text')
		await page.locator('[data-cy="gridPageSave"]').click()
		await expect(page.locator('[data-cy="gridPageEdit"]')).toBeVisible()

		const item = gridItemOf(page, 'Moving text')
		await expect(item).toHaveAttribute('gs-x', '0')
		await item.scrollIntoViewIfNeeded()
		const canvas = (await page.locator('.grid-canvas__stack').first().boundingBox())!
		// The heading is part of the handle; the widget menu next to it is not
		const handle = (await item.locator('.grid-widget__title').boundingBox())!

		const saved = page.waitForResponse(r => r.url().includes('/preferences') && r.request().method() === 'PUT')
		await page.mouse.move(handle.x + 10, handle.y + handle.height / 2)
		await page.mouse.down()
		await page.mouse.move(handle.x + 10 + canvas.width / 2, handle.y + handle.height / 2, { steps: 12 })
		await page.mouse.up()
		const response = await saved
		expect(response.ok()).toBe(true)
		// The page layout is a key of the preferences, not of a copy of the whole answer
		expect(response.request().postDataJSON().preferences).toEqual({ pageLayouts: expect.any(Object) })

		await page.reload()
		await expect(gridItemOf(page, 'Moving text')).not.toHaveAttribute('gs-x', '0', { timeout: 30000 })

		await page.locator('[data-cy="gridPageResetLayout"]').click()
		await expect(gridItemOf(page, 'Moving text')).toHaveAttribute('gs-x', '0')
		await expect(page.locator('[data-cy="gridPageResetLayout"]')).toHaveCount(0)
	})

	test('A user whose preferences could not be read cannot drag, so no save drops their other layouts', async ({ userPage: { page, user } }) => {
		const contextId = await createApplicationViaApi(page.request, user, 'unread layout app')
		await page.goto(`/index.php/apps/tables/#/application/${contextId}`)
		await expect(page.locator('[data-cy="startPageGrid"]')).toBeVisible({ timeout: 30000 })
		await page.locator('[data-cy="gridPageEdit"]').click()
		await addTextWidget(page, 'Staying text')
		await page.locator('[data-cy="gridPageSave"]').click()
		await expect(page.locator('[data-cy="gridPageEdit"]')).toBeVisible()

		await page.route(url => url.pathname.endsWith('/preferences'), route => route.request().method() === 'GET'
			? route.fulfill({ status: 500, contentType: 'application/json', body: '{"ocs":{"meta":{"status":"failure","statuscode":500,"message":""},"data":[]}}' })
			: route.continue())
		const writes: string[] = []
		page.on('request', request => {
			if (request.url().includes('/preferences') && request.method() === 'PUT') {
				writes.push(request.url())
			}
		})
		await page.reload()
		const item = gridItemOf(page, 'Staying text')
		await expect(item).toHaveAttribute('gs-x', '0', { timeout: 30000 })
		await item.scrollIntoViewIfNeeded()
		const canvas = (await page.locator('.grid-canvas__stack').first().boundingBox())!
		const handle = (await item.locator('.grid-widget__title').boundingBox())!
		await page.mouse.move(handle.x + 10, handle.y + handle.height / 2)
		await page.mouse.down()
		await page.mouse.move(handle.x + 10 + canvas.width / 2, handle.y + handle.height / 2, { steps: 12 })
		await page.mouse.up()

		await expect(item).toHaveAttribute('gs-x', '0')
		expect(writes).toEqual([])
	})
})
