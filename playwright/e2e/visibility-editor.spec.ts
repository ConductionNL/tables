/*!
 * SPDX-FileCopyrightText: 2026 Nextcloud GmbH and Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

import { type APIRequestContext, type Page } from '@playwright/test'
import { test, expect } from '../support/fixtures'
import { addUserToGroup, createGroup, createRandomUser, ocsRequest, type TestUser } from '../support/api'

/**
 * Acceptance path 6 in the designer: a manager limits a page and a widget to a group in
 * their edit dialogs, the designer marks both, and a member outside the group does not get
 * them. A member who may only read cannot save groups.
 */

const API = '/ocs/v2.php/apps/tables/api/2/applications'

async function ocsData(request: APIRequestContext, user: TestUser, method: string, url: string, data?: Record<string, unknown>) {
	const res = await ocsRequest(request, user, { method, url: url + (url.includes('?') ? '&' : '?') + 'format=json', data })
	return (await res.json()).ocs.data
}

async function call(request: APIRequestContext, user: TestUser, method: string, url: string, data?: Record<string, unknown>) {
	const res = await request.fetch(url + '?format=json', {
		method,
		headers: { 'OCS-APIRequest': 'true', Authorization: 'Basic ' + Buffer.from(`${user.userId}:${user.password}`).toString('base64') },
		data,
	})
	return res.status()
}

async function pickGroup(page: Page, fieldCy: string, group: string) {
	const input = page.locator(`[data-cy="${fieldCy}"] input`)
	await input.click()
	await input.fill(group)
	await page.locator('.vs__dropdown-option', { hasText: group }).click()
	await expect(page.locator(`[data-cy="${fieldCy}"] .vs__selected`, { hasText: group })).toBeVisible()
	// Escape closes a list that is still open; with the list closed it would discard the dialog
	if (await page.locator(`[data-cy="${fieldCy}"].vs--open, [data-cy="${fieldCy}"] .vs--open`).count() > 0) {
		await page.keyboard.press('Escape')
	}
}

test.describe('Visibility editor (acceptance path 6)', () => {
	test('a manager limits a page and a widget to a group in their dialogs', async ({ userPage: { page, user: manager }, playwright, baseURL }) => {
		// one request context per account: a shared one would keep the first session cookie
		const admin = await playwright.request.newContext({ baseURL })
		const outside = await createRandomUser(admin)
		const group = 'editor_' + Date.now()
		await createGroup(admin, group)
		await addUserToGroup(admin, manager.userId, group)
		const asOutside = await playwright.request.newContext({ baseURL })
		const asManager = await playwright.request.newContext({ baseURL })

		const app = await ocsData(asManager, manager, 'POST', API, { name: 'Visibility editor', iconName: 'star', description: '' })
		await ocsRequest(asManager, manager, {
			method: 'POST',
			url: '/index.php/apps/tables/api/1/shares',
			data: { nodeId: app.id, nodeType: 'context', receiver: outside.userId, receiverType: 'user', permissionRead: true, displayMode: 2 },
		})
		const created = await ocsData(asManager, manager, 'POST', `${API}/${app.id}/pages`, { title: 'Handling', slug: 'handling' })
		await ocsData(asManager, manager, 'PATCH', `${API}/${app.id}/pages/${created.id}`, {
			version: created.version,
			widgets: [
				{ type: 'text', title: 'Everyone', gridX: 0, gridY: 0, gridWidth: 4, gridHeight: 2, settings: { text: 'For everyone' } },
				{ type: 'text', title: 'Team only', gridX: 0, gridY: 2, gridWidth: 4, gridHeight: 2, settings: { text: 'For the group' } },
			],
		})

		await page.goto(`/index.php/apps/tables/#/application/${app.id}/page/${created.id}`)
		const grid = page.locator('[data-cy="gridPage"]')
		await expect(grid).toBeVisible({ timeout: 30000 })
		await expect(grid.locator('[data-cy="limitedMarker"]')).toHaveCount(0)

		// the page: its details dialog
		await page.locator('[data-cy="gridPageActions"] button').first().click()
		await page.locator('[data-cy="gridPageEditDetails"]').click()
		const pageDialog = page.locator('[data-cy="contextPageForm"]')
		await expect(pageDialog.getByLabel('Visible to')).toBeVisible()
		await pickGroup(page, 'contextPageGroups', group)
		await page.screenshot({ path: 'screenshots/proto-3453/page-dialog-1280.png' })
		await pageDialog.locator('[data-cy="contextPageSubmit"]').click()
		await expect(pageDialog).toBeHidden()
		await expect(page.locator('[data-cy="gridPageTitle"] [data-cy="limitedMarker"]')).toBeVisible()
		// the tab of the page in the page bar carries the same marker
		await expect(page.locator('[data-cy="contextPageBar"] [role="tab"]', { hasText: 'Handling' }).locator('[data-cy="limitedMarker"]')).toBeVisible()

		// the widget: its configure dialog, saved with the page
		await page.locator('[data-cy="gridPageEdit"]').click()
		const widget = grid.locator('[data-cy="gridWidget"]').filter({ hasText: 'Team only' })
		await widget.getByRole('button', { name: /Actions for/ }).click()
		await page.getByRole('menuitem', { name: 'Configure widget' }).click()
		await pickGroup(page, 'addWidgetGroups', group)
		await page.locator('[data-cy="addWidgetSubmit"]').click()
		await expect(widget.locator('[data-cy="limitedMarker"]')).toBeVisible()
		const groupRequests: string[] = []
		page.on('request', request => {
			if (/\/widgets\/\d+\/groups/.test(request.url())) {
				groupRequests.push(request.url())
			}
		})
		// a page save that fails keeps the draft with its groups and says nothing was saved
		await page.route(url => url.pathname.endsWith(`/applications/${app.id}/pages/${created.id}`), route => route.request().method() === 'PATCH' ? route.fulfill({ status: 500, contentType: 'application/json', body: '{"ocs":{"meta":{"status":"failure","statuscode":500,"message":"Down"},"data":{"message":"Down"}}}' }) : route.continue(), { times: 1 })
		await page.locator('[data-cy="gridPageSave"]').click()
		await expect(page.locator('[data-cy="gridPageSave"]')).toBeVisible()
		await expect(page.getByText('Page saved')).toHaveCount(0)
		await expect(widget.locator('[data-cy="limitedMarker"]')).toBeVisible()
		// the groups of the widget go along with the page, in one request
		const patch = page.waitForRequest(request => request.method() === 'PATCH' && request.url().includes(`/pages/${created.id}`))
		await page.locator('[data-cy="gridPageSave"]').click()
		const sentWidgets = (await patch).postDataJSON().widgets as { title: string, groups?: string[] }[]
		expect(sentWidgets.find(sent => sent.title === 'Team only')?.groups).toEqual([group])
		expect(sentWidgets.find(sent => sent.title === 'Everyone')).not.toHaveProperty('groups')
		await expect(page.locator('[data-cy="gridPageEdit"]')).toBeVisible()
		expect(groupRequests).toEqual([])
		await expect(grid.locator('[data-cy="gridWidget"]').filter({ hasText: 'Team only' }).locator('[data-cy="limitedMarker"]')).toBeVisible()
		await page.screenshot({ path: 'screenshots/proto-3453/designer-markers-1280.png' })

		const saved = await ocsData(asManager, manager, 'GET', `${API}/${app.id}/pages/${created.id}`)
		expect(saved.groups).toEqual([group])
		expect(saved.widgets.map((w: { groups: string[] | null }) => w.groups ?? [])).toEqual([[], [group]])

		// outside the group the page answers 404; a reader cannot save groups
		expect(await call(asOutside, outside, 'GET', `${API}/${app.id}/pages/${created.id}`)).toBe(404)
		expect(await call(asOutside, outside, 'PUT', `${API}/${app.id}/pages/${created.id}/groups`, { groups: [] })).toBe(403)
		expect(await call(asOutside, outside, 'PUT', `${API}/${app.id}/pages/${created.id}/widgets/${saved.widgets[1].id}/groups`, { groups: [] })).toBe(403)

		// open to everyone again: the outside member gets the page without the group's widget
		await ocsData(asManager, manager, 'PUT', `${API}/${app.id}/pages/${created.id}/groups`, { groups: [] })
		const outsidePage = await ocsData(asOutside, outside, 'GET', `${API}/${app.id}/pages/${created.id}`)
		expect(outsidePage.widgets.map((w: { title: string }) => w.title)).toEqual(['Everyone'])

		for (const context of [admin, asOutside, asManager]) {
			await context.dispose()
		}
	})

	test('the dialog fits at phone width and works with the keyboard', async ({ userPage: { page, user: manager }, playwright, baseURL }) => {
		await page.setViewportSize({ width: 360, height: 740 })
		const asManager = await playwright.request.newContext({ baseURL })
		const app = await ocsData(asManager, manager, 'POST', API, { name: 'Narrow', iconName: 'star', description: '' })
		const created = await ocsData(asManager, manager, 'POST', `${API}/${app.id}/pages`, { title: 'Narrow page' })

		await page.goto(`/index.php/apps/tables/#/application/${app.id}/page/${created.id}`)
		await expect(page.locator('[data-cy="gridPage"]')).toBeVisible({ timeout: 30000 })
		await page.locator('[data-cy="gridPageActions"] button').first().click()
		await page.locator('[data-cy="gridPageEditDetails"]').click()
		const field = page.locator('[data-cy="contextPageGroups"] input')
		await field.focus()
		await expect(field).toBeFocused()
		await page.keyboard.press('Tab')
		await expect(field).not.toBeFocused()
		const overflow = await page.evaluate(() => document.documentElement.scrollWidth - document.documentElement.clientWidth)
		expect(overflow).toBeLessThanOrEqual(0)
		// the dialog fades in
		await page.waitForTimeout(500)
		await page.screenshot({ path: 'screenshots/proto-3453/page-dialog-360.png' })

		await asManager.dispose()
	})

	test('a manager limits a menu item to a group in its dialog', async ({ userPage: { page, user: manager }, playwright, baseURL }) => {
		const admin = await playwright.request.newContext({ baseURL })
		const group = 'menu_' + Date.now()
		await createGroup(admin, group)
		await addUserToGroup(admin, manager.userId, group)
		const asManager = await playwright.request.newContext({ baseURL })
		const app = await ocsData(asManager, manager, 'POST', API, { name: 'Menu groups', iconName: 'star', description: '' })
		const created = await ocsData(asManager, manager, 'POST', `${API}/${app.id}/pages`, { title: 'Links' })
		await ocsData(asManager, manager, 'PATCH', `${API}/${app.id}/pages/${created.id}`, {
			version: created.version,
			widgets: [{ type: 'menu', title: 'Menu', gridX: 0, gridY: 0, gridWidth: 6, gridHeight: 3, settings: { layout: 'buttons' } }],
		})
		const [item] = await ocsData(asManager, manager, 'GET', `${API}/${app.id}/menu`)

		await page.goto(`/index.php/apps/tables/#/application/${app.id}/page/${created.id}`)
		await expect(page.locator('[data-cy="gridPage"]')).toBeVisible({ timeout: 30000 })
		await page.locator('[data-cy="gridPageEdit"]').click()
		await page.locator(`[data-cy="menuItemGroupsOpen-${item.id}"]`).click()
		const dialog = page.locator('[data-cy="menuItemGroups"]')
		await expect(dialog.getByLabel('Visible to')).toBeVisible()
		await pickGroup(page, 'groupsField', group)
		await dialog.locator('[data-cy="menuItemGroupsSave"]').click()
		await expect(dialog).toBeHidden()
		await expect(page.locator('.menu-widget [data-cy="limitedMarker"]')).toBeVisible()

		const [saved] = await ocsData(asManager, manager, 'GET', `${API}/${app.id}/menu`)
		expect(saved.groups).toEqual([group])

		for (const context of [admin, asManager]) {
			await context.dispose()
		}
	})
})
