/*!
 * SPDX-FileCopyrightText: 2026 Nextcloud GmbH and Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

import { type APIRequestContext, type Browser, type Page } from '@playwright/test'
import { test, expect } from '../support/fixtures'
import { createRandomUser, ocsRequest, type TestUser } from '../support/api'
import { login } from '../support/login'
import { createContext } from '../support/commands'
import { expectNoSidewaysScroll, expectSidewaysCheckCanFail } from '../support/layout'

// Acceptance path 1: create an application, open it at its address, see its pages as the
// navigation, and the first page opens. Each test seeds its own users, tables and applications.

const API = '/ocs/v2.php/apps/tables/api/2'

function basicAuth(user: TestUser) {
	return 'Basic ' + Buffer.from(`${user.userId}:${user.password}`).toString('base64')
}

async function createTableViaApi(request: APIRequestContext, user: TestUser, title: string): Promise<number> {
	const res = await ocsRequest(request, user, { method: 'POST', url: '/index.php/apps/tables/api/1/tables', data: { title } })
	return (await res.json()).id
}

async function findApplicationId(request: APIRequestContext, user: TestUser, name: string): Promise<number> {
	const res = await ocsRequest(request, user, { method: 'GET', url: `${API}/contexts?format=json` })
	const found = (await res.json()).ocs.data.find((context: { name: string }) => context.name === name)
	expect(found, `application "${name}" exists`).toBeTruthy()
	return found.id
}

async function createPageViaApi(request: APIRequestContext, user: TestUser, contextId: number, title: string): Promise<number> {
	const res = await ocsRequest(request, user, { method: 'POST', url: `${API}/contexts/${contextId}/pages?format=json`, data: { title } })
	return (await res.json()).ocs.data.id
}

async function shareApplication(request: APIRequestContext, owner: TestUser, contextId: number, receiver: TestUser) {
	await ocsRequest(request, owner, {
		method: 'POST',
		url: '/index.php/apps/tables/api/1/shares',
		data: { nodeId: contextId, nodeType: 'context', receiver: receiver.userId, receiverType: 'user', permissionRead: true, displayMode: 2 },
	})
}

// Opens the application at the address the server routes, /apps/tables/app/{id}
async function openAtAddress(page: Page, contextId: number) {
	await page.goto(`/index.php/apps/tables/app/${contextId}`)
	await expect(page.locator('[data-cy="contextPageBar"]')).toBeVisible({ timeout: 30000 })
}

// The entry of an application in the Nextcloud app list; from Nextcloud 34 it sits in the waffle popover
async function appMenuEntry(page: Page, title: string) {
	const waffle = page.locator('button.app-menu__waffle')
	const appList = page.locator('nav[aria-label="Applications menu"]')
	// The header mounts after the page loads, so wait for either menu before choosing
	await expect(waffle.or(appList).first()).toBeVisible({ timeout: 30000 })
	if (await waffle.isVisible()) {
		if (await waffle.getAttribute('aria-expanded').catch(() => null) !== 'true') {
			await waffle.click()
		}
		return page.locator(`.app-menu__grid .app-item[title="${title}"]`)
	}
	return appList.locator(`[title="${title}"]`)
}

async function signedInPage(browser: Browser, baseURL: string | undefined, user: TestUser, width = 1280) {
	const context = await browser.newContext({ baseURL, viewport: { width, height: 800 } })
	const page = await context.newPage()
	await login(page, user)
	return { context, page }
}

async function expectInsideViewport(page: Page, selector: string) {
	const box = await page.locator(selector).first().boundingBox()
	const width = page.viewportSize()!.width
	expect(box, `${selector} is laid out`).not.toBeNull()
	expect(box!.x).toBeGreaterThanOrEqual(0)
	expect(box!.x + box!.width, `${selector} is cut off`).toBeLessThanOrEqual(width + 1)
}

test.describe('Acceptance path 1: an application, its address, its navigation and its first page', () => {
	test('The owner creates an application and it opens at its address on the start page', async ({ userPage: { page, user } }) => {
		const tableTitle = 'path1 tasks'
		const name = 'path1 application'
		await createTableViaApi(page.request, user, tableTitle)

		await page.goto('/index.php/apps/tables')
		await createContext(page, name, true, [tableTitle])
		const contextId = await findApplicationId(page.request, user, name)

		// Shown in the app list, the entry leads to the address of the application
		await page.reload({ waitUntil: 'domcontentloaded' })
		const appEntry = await appMenuEntry(page, name)
		await expect(appEntry).toBeVisible({ timeout: 30000 })
		const href = await appEntry.evaluate(el => (el.closest('a') ?? el.querySelector('a'))?.getAttribute('href') ?? '')
		expect(href).toContain(`/apps/tables/app/${contextId}`)

		await openAtAddress(page, contextId)
		await expect(page).toHaveURL(new RegExp(`application/${contextId}`))
		await expect(page.locator('h1').filter({ hasText: name }).first()).toBeVisible()

		// The pages of the application are its navigation, and the first one is open
		const startLink = page.locator('[data-cy="contextStartPageLink"]')
		await expect(startLink).toHaveAttribute('aria-selected', 'true')
		const startPage = page.locator('[data-cy="startPageGrid"]')
		await expect(startPage).toBeVisible()
		await expect(startPage.locator('[data-cy="tablesWidget"]').getByRole('heading', { name: tableTitle })).toBeVisible({ timeout: 30000 })
	})

	test('A page added to the application appears in its navigation and opens from there', async ({ userPage: { page, user } }) => {
		const table = await createTableViaApi(page.request, user, 'path1 nav table')
		const name = 'path1 nav application'
		await page.goto('/index.php/apps/tables')
		await createContext(page, name, false)
		const contextId = await findApplicationId(page.request, user, name)
		await ocsRequest(page.request, user, { method: 'PUT', url: `${API}/contexts/${contextId}?format=json`, data: { nodes: [{ id: table, type: 0, permissions: 1 }] } })
		const pageId = await createPageViaApi(page.request, user, contextId, 'Overview')

		await openAtAddress(page, contextId)
		const tabs = page.locator('[data-cy="contextPageBar"] [role="tab"]')
		await expect(tabs).toHaveCount(2)
		await expect(tabs.first()).toHaveAttribute('data-cy', 'contextStartPageLink')

		const overview = page.locator('[data-cy="contextPageLink"]', { hasText: 'Overview' })
		await overview.click()
		await expect(overview).toHaveAttribute('aria-selected', 'true')
		await expect(page).toHaveURL(new RegExp(`application/${contextId}/page/${pageId}`))
		await expect(page.locator('[data-cy="gridPage"]')).toBeVisible({ timeout: 30000 })

		// The address of a page opens that page directly
		await page.goto(`/index.php/apps/tables/#/application/${contextId}/page/${pageId}`)
		await expect(page.locator('[data-cy="contextPageLink"]', { hasText: 'Overview' })).toHaveAttribute('aria-selected', 'true', { timeout: 30000 })
	})

	test('A reader opens the application at its address but every write is refused', async ({ userPage: { page, user }, browser, baseURL, request }) => {
		const reader = await createRandomUser(request)
		const table = await createTableViaApi(page.request, user, 'path1 shared table')
		const res = await ocsRequest(page.request, user, {
			method: 'POST',
			url: `${API}/contexts?format=json`,
			data: { name: 'path1 shared application', iconName: 'equalizer', description: '', nodes: [{ id: table, type: 0, permissions: 1 }] },
		})
		const contextId = (await res.json()).ocs.data.id
		const pageId = await createPageViaApi(page.request, user, contextId, 'Shared page')
		await ocsRequest(page.request, user, {
			method: 'PATCH',
			url: `${API}/contexts/${contextId}/pages/${pageId}?format=json`,
			data: { version: 0, widgets: [{ type: 'text', title: 'For everyone', gridX: 0, gridY: 0, gridWidth: 6, gridHeight: 2, settings: { text: 'Kept' } }] },
		})
		await shareApplication(page.request, user, contextId, reader)
		const before = (await (await ocsRequest(page.request, user, { method: 'GET', url: `${API}/contexts/${contextId}?format=json` })).json()).ocs.data
		const widgetsBefore = (await (await ocsRequest(page.request, user, { method: 'GET', url: `${API}/contexts/${contextId}/pages/${pageId}?format=json` })).json()).ocs.data.widgets
		expect(widgetsBefore.length, 'the page has a widget the reader could wipe').toBeGreaterThan(0)

		const { context, page: readerPage } = await signedInPage(browser, baseURL, reader)
		await openAtAddress(readerPage, contextId)
		await expect(readerPage.locator('[data-cy="contextStartPageLink"]')).toHaveAttribute('aria-selected', 'true')
		await expect(readerPage.locator('[data-cy="contextPageAdd"]')).toHaveCount(0)
		await readerPage.locator('[data-cy="contextPageLink"]', { hasText: 'Shared page' }).click()
		await expect(readerPage.locator('[data-cy="gridPage"]')).toBeVisible({ timeout: 30000 })
		await expect(readerPage.locator('[data-cy="gridPageEdit"]')).toHaveCount(0)

		const writes: Array<{ method: string, url: string, data: Record<string, unknown> }> = [
			{ method: 'PUT', url: `${API}/contexts/${contextId}?format=json`, data: { name: 'renamed by a reader' } },
			{ method: 'POST', url: `${API}/contexts/${contextId}/pages?format=json`, data: { title: 'Added by a reader' } },
			{ method: 'PATCH', url: `${API}/contexts/${contextId}/pages/${pageId}?format=json`, data: { widgets: [] } },
			{ method: 'DELETE', url: `${API}/contexts/${contextId}?format=json`, data: {} },
		]
		for (const write of writes) {
			const response = await readerPage.request.fetch(write.url, {
				method: write.method,
				headers: { 'OCS-APIRequest': 'true', 'Content-Type': 'application/json', Authorization: basicAuth(reader) },
				data: write.data,
			})
			expect(response.status(), `${write.method} ${write.url} as a reader`).toBe(403)
		}

		// Nothing the reader tried changed the application: its name, its pages and the widgets of the page
		const after = (await (await ocsRequest(page.request, user, { method: 'GET', url: `${API}/contexts/${contextId}?format=json` })).json()).ocs.data
		expect(after.name).toBe('path1 shared application')
		expect(Object.keys(after.pages).sort()).toEqual(Object.keys(before.pages).sort())
		const pageAfter = await ocsRequest(page.request, user, { method: 'GET', url: `${API}/contexts/${contextId}/pages/${pageId}?format=json` })
		expect((await pageAfter.json()).ocs.data.widgets).toEqual(widgetsBefore)
		await context.close()
	})

	test('At 360 px the address opens with nothing cut off and no sideways scroll', async ({ userPage: { page, user }, browser, baseURL }) => {
		const table = await createTableViaApi(page.request, user, 'path1 narrow table')
		const res = await ocsRequest(page.request, user, {
			method: 'POST',
			url: `${API}/contexts?format=json`,
			data: { name: 'path1 narrow application', iconName: 'equalizer', description: '', nodes: [{ id: table, type: 0, permissions: 1 }] },
		})
		const contextId = (await res.json()).ocs.data.id
		const pageId = await createPageViaApi(page.request, user, contextId, 'Narrow page')

		const { context, page: narrow } = await signedInPage(browser, baseURL, user, 360)
		await openAtAddress(narrow, contextId)
		await expect(narrow.locator('[data-cy="startPageGrid"]')).toBeVisible()
		await expectNoSidewaysScroll(narrow)
		await expectSidewaysCheckCanFail(narrow)
		await expectInsideViewport(narrow, '[data-cy="contextPageBar"]')
		await expectInsideViewport(narrow, '[data-cy="startPageGrid"]')

		await narrow.locator('[data-cy="contextPageLink"]', { hasText: 'Narrow page' }).click()
		await expect(narrow).toHaveURL(new RegExp(`page/${pageId}`))
		await expect(narrow.locator('[data-cy="gridPage"]')).toBeVisible({ timeout: 30000 })
		await expectNoSidewaysScroll(narrow)
		await context.close()
	})
})
