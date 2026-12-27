/**
 * SPDX-FileCopyrightText: 2026 Nextcloud GmbH and Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

import { type APIRequestContext } from '@playwright/test'
import { test, expect } from '../support/fixtures'
import { createRandomUser, ocsRequest, type TestUser } from '../support/api'
import { login } from '../support/login'

/**
 * Page actions of the kind "open page": a member clicks the button and lands on the page,
 * a member who may only read cannot change the actions, and deleting the target page
 * removes its action.
 */

const API = '/ocs/v2.php/apps/tables/api/2/contexts'

async function ocsData(request: APIRequestContext, user: TestUser, method: string, url: string, data?: Record<string, unknown>) {
	const res = await ocsRequest(request, user, { method, url: url + (url.includes('?') ? '&' : '?') + 'format=json', data })
	return (await res.json()).ocs.data
}

test.describe('Page actions: open page', () => {
	test('a member opens a page with an action; a reader cannot change actions', async ({ browser, playwright, baseURL }) => {
		const admin = await playwright.request.newContext({ baseURL })
		const manager = await createRandomUser(admin)
		const reader = await createRandomUser(admin)
		const asManager = await playwright.request.newContext({ baseURL })
		const asReader = await playwright.request.newContext({ baseURL })

		const app = await ocsData(asManager, manager, 'POST', API, { name: 'Actions', iconName: 'star', description: '' })
		await ocsRequest(asManager, manager, {
			method: 'POST',
			url: '/index.php/apps/tables/api/1/shares',
			data: { nodeId: app.id, nodeType: 'context', receiver: reader.userId, receiverType: 'user', permissionRead: true, displayMode: 2 },
		})
		const intake = await ocsData(asManager, manager, 'POST', `${API}/${app.id}/pages`, { title: 'Intake', slug: 'intake' })
		const report = await ocsData(asManager, manager, 'POST', `${API}/${app.id}/pages`, { title: 'Report', slug: 'report' })
		const stored = await ocsData(asManager, manager, 'PUT', `${API}/${app.id}/pages/${intake.id}/actions`, {
			actions: [{ id: 'report', label: 'Open the report', icon: null, kind: 'open_page', settings: { page: 'report' } }],
		})
		expect(stored.actions.map((a: { id: string }) => a.id)).toEqual(['report'])

		const res = await asReader.put(`${API}/${app.id}/pages/${intake.id}/actions?format=json`, {
			headers: { 'OCS-APIRequest': 'true', Authorization: 'Basic ' + Buffer.from(`${reader.userId}:${reader.password}`).toString('base64') },
			data: { actions: [] },
		})
		expect(res.status()).toBe(403)

		for (const width of [1280, 360]) {
			const context = await browser.newContext({ baseURL, viewport: { width, height: 800 } })
			const page = await context.newPage()
			await login(page, reader)
			await page.goto(`/index.php/apps/tables/#/application/${app.id}/page/${intake.id}`)
			const button = page.locator('[data-cy="pageAction-report"]')
			await expect(button).toBeVisible({ timeout: 30000 })
			const overflow = await page.evaluate(() => document.documentElement.scrollWidth - document.documentElement.clientWidth)
			expect(overflow).toBeLessThanOrEqual(0)
			await page.screenshot({ path: `screenshots/proto-3454/reader-${width}.png` })
			// keyboard alone
			await button.focus()
			await page.keyboard.press('Enter')
			await expect(page).toHaveURL(new RegExp(`/application/${app.id}/page/${report.id}$`))
			await expect(page.locator('[data-cy="gridPageTitle"]')).toContainText('Report')
			await context.close()
		}

		// deleting the page the action opens removes the action
		await ocsData(asManager, manager, 'DELETE', `${API}/${app.id}/pages/${report.id}`)
		const after = await ocsData(asManager, manager, 'GET', `${API}/${app.id}/pages/${intake.id}`)
		expect(after.actions).toEqual([])

		for (const context of [admin, asManager, asReader]) {
			await context.dispose()
		}
	})

	test('a manager adds an action in the page details dialog', async ({ userPage: { page, user: manager }, playwright, baseURL }) => {
		const asManager = await playwright.request.newContext({ baseURL })
		const app = await ocsData(asManager, manager, 'POST', API, { name: 'Editor', iconName: 'star', description: '' })
		const intake = await ocsData(asManager, manager, 'POST', `${API}/${app.id}/pages`, { title: 'Intake', slug: 'intake' })
		await ocsData(asManager, manager, 'POST', `${API}/${app.id}/pages`, { title: 'Report', slug: 'report' })

		await page.goto(`/index.php/apps/tables/#/application/${app.id}/page/${intake.id}`)
		await expect(page.locator('[data-cy="gridPage"]')).toBeVisible({ timeout: 30000 })
		await page.locator('[data-cy="gridPageActions"] button').first().click()
		await page.locator('[data-cy="gridPageEditDetails"]').click()
		const dialog = page.locator('[data-cy="contextPageForm"]')
		await dialog.locator('[data-cy="pageActionAdd"]').click()
		const row = dialog.locator('[data-cy="pageActionRow-0"]')
		await row.getByLabel('Label').fill('Go to the report')
		await row.locator('.vs__selected, input').last().click()
		await page.locator('.vs__dropdown-option', { hasText: 'Report' }).click()
		await page.screenshot({ path: 'screenshots/proto-3454/editor-1280.png' })
		await dialog.locator('[data-cy="contextPageSubmit"]').click()
		await expect(dialog).toBeHidden()

		const saved = await ocsData(asManager, manager, 'GET', `${API}/${app.id}/pages/${intake.id}`)
		expect(saved.actions).toEqual([{ id: 'action-1', label: 'Go to the report', icon: null, kind: 'open_page', settings: { page: 'report' } }])
		await expect(page.locator('[data-cy="pageAction-action-1"]')).toBeVisible()

		await asManager.dispose()
	})
})

test.describe('Page actions: set value', () => {
	test('a manager makes a create row action with a value in the editor', async ({ browser, playwright, baseURL }) => {
		const admin = await playwright.request.newContext({ baseURL })
		const manager = await createRandomUser(admin)
		const asManager = await playwright.request.newContext({ baseURL })
		const context = await browser.newContext({ baseURL })
		const page = await context.newPage()
		await login(page, manager)
		const v1 = page.request

		const table = await (await ocsRequest(v1, manager, { method: 'POST', url: '/index.php/apps/tables/api/1/tables', data: { title: 'Tickets' } })).json()
		const column = await (await ocsRequest(v1, manager, { method: 'POST', url: `/index.php/apps/tables/api/1/tables/${table.id}/columns`, data: { title: 'Status', type: 'text', subtype: 'line', mandatory: false } })).json()
		const app = await ocsData(asManager, manager, 'POST', API, { name: 'Tickets', iconName: 'star', description: '', nodes: [{ id: table.id, type: 0, permissions: 1 }] })
		const nodeRelId = Number(Object.keys((await ocsData(asManager, manager, 'GET', `${API}/${app.id}`)).nodes)[0])
		const listPage = await ocsData(asManager, manager, 'POST', `${API}/${app.id}/pages`, { title: 'List', slug: 'list' })

		await page.goto(`/index.php/apps/tables/#/application/${app.id}/page/${listPage.id}`)
		await expect(page.locator('[data-cy="gridPage"]')).toBeVisible({ timeout: 30000 })
		await page.locator('[data-cy="gridPageActions"] button').first().click()
		await page.locator('[data-cy="gridPageEditDetails"]').click()
		const dialog = page.locator('[data-cy="contextPageForm"]')
		await dialog.locator('[data-cy="pageActionAdd"]').click()
		const row = dialog.locator('[data-cy="pageActionRow-0"]')
		await row.getByLabel('Label').fill('New ticket')
		await row.locator('[data-cy="pageActionKind-0"] input').click()
		await page.locator('.vs__dropdown-option', { hasText: 'Add a row' }).click()
		await row.locator('[data-cy="pageActionAddValue-0"]').click()
		await row.locator('[data-cy="pageActionValueRow-0-0"]').getByRole('textbox', { name: 'Value' }).fill('open')
		await dialog.locator('[data-cy="contextPageSubmit"]').click()
		await expect(dialog).toBeHidden()

		const saved = await ocsData(asManager, manager, 'GET', `${API}/${app.id}/pages/${listPage.id}`)
		expect(saved.actions).toEqual([{ id: 'action-1', label: 'New ticket', icon: null, kind: 'create_row', settings: { nodeRelId, values: [{ columnId: column.id, value: 'open' }], page: null } }])

		await context.close()
		await asManager.dispose()
		await admin.dispose()
	})

	test('a manager makes a set value action in the editor', async ({ browser, playwright, baseURL }) => {
		const admin = await playwright.request.newContext({ baseURL })
		const manager = await createRandomUser(admin)
		const asManager = await playwright.request.newContext({ baseURL })
		const context = await browser.newContext({ baseURL })
		const page = await context.newPage()
		await login(page, manager)
		const v1 = page.request

		const table = await (await ocsRequest(v1, manager, { method: 'POST', url: '/index.php/apps/tables/api/1/tables', data: { title: 'Tasks' } })).json()
		const column = await (await ocsRequest(v1, manager, { method: 'POST', url: `/index.php/apps/tables/api/1/tables/${table.id}/columns`, data: { title: 'Status', type: 'text', subtype: 'line', mandatory: false } })).json()
		const app = await ocsData(asManager, manager, 'POST', API, { name: 'Tasks', iconName: 'star', description: '', nodes: [{ id: table.id, type: 0, permissions: 1 }] })
		const nodeRelId = Number(Object.keys((await ocsData(asManager, manager, 'GET', `${API}/${app.id}`)).nodes)[0])
		const taskPage = await ocsData(asManager, manager, 'POST', `${API}/${app.id}/pages`, { title: 'Task', slug: 'task' })

		await page.goto(`/index.php/apps/tables/#/application/${app.id}/page/${taskPage.id}`)
		await expect(page.locator('[data-cy="gridPage"]')).toBeVisible({ timeout: 30000 })
		await page.locator('[data-cy="gridPageActions"] button').first().click()
		await page.locator('[data-cy="gridPageEditDetails"]').click()
		const dialog = page.locator('[data-cy="contextPageForm"]')
		await dialog.locator('[data-cy="pageActionAdd"]').click()
		const row = dialog.locator('[data-cy="pageActionRow-0"]')
		await row.getByLabel('Label').fill('Mark as done')
		await row.locator('[data-cy="pageActionKind-0"] input').click()
		await page.locator('.vs__dropdown-option', { hasText: 'Set a value' }).click()
		await row.locator('[data-cy="pageActionColumn-0"] input').click()
		await page.locator('.vs__dropdown-option', { hasText: 'Status' }).click()
		await row.getByLabel('Sets the value').fill('done')
		await dialog.locator('[data-cy="contextPageSubmit"]').click()
		await expect(dialog).toBeHidden()

		const saved = await ocsData(asManager, manager, 'GET', `${API}/${app.id}/pages/${taskPage.id}`)
		expect(saved.actions).toEqual([{ id: 'action-1', label: 'Mark as done', icon: null, kind: 'set_value', settings: { nodeRelId, columnId: column.id, value: 'done' } }])

		await context.close()
		await asManager.dispose()
		await admin.dispose()
	})

	test('a manager sets a value of the open row; a reader is refused by the rows route', async ({ browser, playwright, baseURL }) => {
		const admin = await playwright.request.newContext({ baseURL })
		const manager = await createRandomUser(admin)
		const reader = await createRandomUser(admin)
		const asManager = await playwright.request.newContext({ baseURL })
		// the api/1 routes want a logged-in session
		const managerContext = await browser.newContext({ baseURL })
		const managerPage = await managerContext.newPage()
		await login(managerPage, manager)
		const v1 = managerPage.request

		const table = await (await ocsRequest(v1, manager, { method: 'POST', url: '/index.php/apps/tables/api/1/tables', data: { title: 'Cases' } })).json()
		const column = await (await ocsRequest(v1, manager, { method: 'POST', url: `/index.php/apps/tables/api/1/tables/${table.id}/columns`, data: { title: 'Status', type: 'text', subtype: 'line', mandatory: false } })).json()
		const row = await (await ocsRequest(v1, manager, { method: 'POST', url: `/index.php/apps/tables/api/1/tables/${table.id}/rows`, data: { data: { [column.id]: 'open' } } })).json()
		const app = await ocsData(asManager, manager, 'POST', API, { name: 'Cases', iconName: 'star', description: '', nodes: [{ id: table.id, type: 0, permissions: 1 }] })
		await ocsRequest(asManager, manager, {
			method: 'POST',
			url: '/index.php/apps/tables/api/1/shares',
			data: { nodeId: app.id, nodeType: 'context', receiver: reader.userId, receiverType: 'user', permissionRead: true, displayMode: 2 },
		})
		const nodeRelId = Number(Object.keys((await ocsData(asManager, manager, 'GET', `${API}/${app.id}`)).nodes)[0])
		const casePage = await ocsData(asManager, manager, 'POST', `${API}/${app.id}/pages`, { title: 'Case', slug: 'case' })
		await ocsData(asManager, manager, 'PUT', `${API}/${app.id}/pages/${casePage.id}/actions`, {
			actions: [{ id: 'done', label: 'Mark as done', icon: null, kind: 'set_value', settings: { nodeRelId, columnId: column.id, value: 'done' } }],
		})

		const readCell = async () => {
			const res = await ocsRequest(v1, manager, { method: 'GET', url: `/index.php/apps/tables/api/1/rows/${row.id}` })
			return (await res.json()).data.find((cell: { columnId: number }) => cell.columnId === column.id)?.value
		}

		for (const [user, expected] of [[reader, 'open'], [manager, 'done']] as const) {
			const context = await browser.newContext({ baseURL, viewport: { width: 360, height: 800 } })
			const page = await context.newPage()
			await login(page, user)
			await page.goto(`/index.php/apps/tables/#/application/${app.id}/page/${casePage.id}/row/${row.id}`)
			const button = page.locator('[data-cy="pageAction-done"]')
			await expect(button).toBeVisible({ timeout: 30000 })
			await button.focus()
			await page.keyboard.press('Enter')
			await expect(page.getByText(user === reader ? 'You may not change this row.' : 'Mark as done: done')).toBeVisible()
			await page.screenshot({ path: `screenshots/proto-3454/set-value-${user === reader ? 'reader' : 'manager'}-360.png` })
			expect(await readCell()).toBe(expected)
			await context.close()
		}

		// without a row the action is not offered
		const context = await browser.newContext({ baseURL })
		const page = await context.newPage()
		await login(page, manager)
		await page.goto(`/index.php/apps/tables/#/application/${app.id}/page/${casePage.id}`)
		await expect(page.locator('[data-cy="gridPage"]')).toBeVisible({ timeout: 30000 })
		await expect(page.locator('[data-cy="pageAction-done"]')).toHaveCount(0)
		await context.close()

		await managerContext.close()
		for (const c of [admin, asManager]) {
			await c.dispose()
		}
	})
})

test.describe('Page actions: create row', () => {
	test('a manager adds a row and lands on it; a reader is refused by the rows route', async ({ browser, playwright, baseURL }) => {
		const admin = await playwright.request.newContext({ baseURL })
		const manager = await createRandomUser(admin)
		const reader = await createRandomUser(admin)
		const asManager = await playwright.request.newContext({ baseURL })
		// the api/1 routes want a logged-in session
		const managerContext = await browser.newContext({ baseURL })
		const managerPage = await managerContext.newPage()
		await login(managerPage, manager)
		const v1 = managerPage.request

		const table = await (await ocsRequest(v1, manager, { method: 'POST', url: '/index.php/apps/tables/api/1/tables', data: { title: 'Tasks' } })).json()
		const column = await (await ocsRequest(v1, manager, { method: 'POST', url: `/index.php/apps/tables/api/1/tables/${table.id}/columns`, data: { title: 'Status', type: 'text', subtype: 'line', mandatory: false } })).json()
		const app = await ocsData(asManager, manager, 'POST', API, { name: 'Tasks', iconName: 'star', description: '', nodes: [{ id: table.id, type: 0, permissions: 1 }] })
		await ocsRequest(asManager, manager, {
			method: 'POST',
			url: '/index.php/apps/tables/api/1/shares',
			data: { nodeId: app.id, nodeType: 'context', receiver: reader.userId, receiverType: 'user', permissionRead: true, displayMode: 2 },
		})
		const nodeRelId = Number(Object.keys((await ocsData(asManager, manager, 'GET', `${API}/${app.id}`)).nodes)[0])
		const home = await ocsData(asManager, manager, 'POST', `${API}/${app.id}/pages`, { title: 'Home', slug: 'home' })
		const taskPage = await ocsData(asManager, manager, 'POST', `${API}/${app.id}/pages`, { title: 'Task', slug: 'task' })
		await ocsData(asManager, manager, 'PUT', `${API}/${app.id}/pages/${home.id}/actions`, {
			actions: [{ id: 'add', label: 'New task', icon: null, kind: 'create_row', settings: { nodeRelId, values: [{ columnId: column.id, value: 'open' }], page: 'task' } }],
		})

		const countRows = async () => {
			const res = await ocsRequest(v1, manager, { method: 'GET', url: `/index.php/apps/tables/api/1/tables/${table.id}/rows` })
			return (await res.json()).length
		}

		for (const user of [reader, manager]) {
			const context = await browser.newContext({ baseURL, viewport: { width: 360, height: 800 } })
			const page = await context.newPage()
			await login(page, user)
			await page.goto(`/index.php/apps/tables/#/application/${app.id}/page/${home.id}`)
			const button = page.locator('[data-cy="pageAction-add"]')
			await expect(button).toBeVisible({ timeout: 30000 })
			await button.focus()
			await page.keyboard.press('Enter')
			if (user === reader) {
				await expect(page.getByText('You may not add rows here.')).toBeVisible()
				expect(await countRows()).toBe(0)
			} else {
				await expect(page.getByText('New task: done')).toBeVisible()
				await expect(page).toHaveURL(new RegExp(`/application/${app.id}/page/${taskPage.id}/row/\\d+$`))
				expect(await countRows()).toBe(1)
			}
			const overflow = await page.evaluate(() => document.documentElement.scrollWidth - document.documentElement.clientWidth)
			expect(overflow).toBeLessThanOrEqual(0)
			await page.screenshot({ path: `screenshots/proto-3454/create-row-${user === reader ? 'reader' : 'manager'}-360.png` })
			await context.close()
		}

		// deleting the page it opens keeps the action, which then only adds the row
		await ocsData(asManager, manager, 'DELETE', `${API}/${app.id}/pages/${taskPage.id}`)
		const after = await ocsData(asManager, manager, 'GET', `${API}/${app.id}/pages/${home.id}`)
		expect(after.actions).toEqual([{ id: 'add', label: 'New task', icon: null, kind: 'create_row', settings: { nodeRelId, values: [{ columnId: column.id, value: 'open' }], page: null } }])

		await managerContext.close()
		for (const c of [admin, asManager]) {
			await c.dispose()
		}
	})
})

test.describe('Widget actions', () => {
	test('a manager adds an action to a widget; a member opens a page with it', async ({ userPage: { page, user: manager }, playwright, baseURL }) => {
		const admin = await playwright.request.newContext({ baseURL })
		const reader = await createRandomUser(admin)
		const asManager = await playwright.request.newContext({ baseURL })
		const asReader = await playwright.request.newContext({ baseURL })
		const app = await ocsData(asManager, manager, 'POST', API, { name: 'Widgets', iconName: 'star', description: '' })
		await ocsRequest(asManager, manager, {
			method: 'POST',
			url: '/index.php/apps/tables/api/1/shares',
			data: { nodeId: app.id, nodeType: 'context', receiver: reader.userId, receiverType: 'user', permissionRead: true, displayMode: 2 },
		})
		const intake = await ocsData(asManager, manager, 'POST', `${API}/${app.id}/pages`, { title: 'Intake', slug: 'intake' })
		const report = await ocsData(asManager, manager, 'POST', `${API}/${app.id}/pages`, { title: 'Report', slug: 'report' })
		const withWidget = await ocsData(asManager, manager, 'PATCH', `${API}/${app.id}/pages/${intake.id}`, {
			version: intake.version,
			widgets: [{ type: 'text', title: 'Notes', icon: null, description: '', gridX: 0, gridY: 0, gridWidth: 6, gridHeight: 3, settings: { text: 'Read me' } }],
		})
		const widgetId = withWidget.widgets[0].id

		const refused = await asReader.put(`${API}/${app.id}/pages/${intake.id}/widgets/${widgetId}/actions?format=json`, {
			headers: { 'OCS-APIRequest': 'true', Authorization: 'Basic ' + Buffer.from(`${reader.userId}:${reader.password}`).toString('base64') },
			data: { actions: [] },
		})
		expect(refused.status()).toBe(403)

		await page.goto(`/index.php/apps/tables/#/application/${app.id}/page/${intake.id}`)
		await expect(page.locator('[data-cy="gridPage"]')).toBeVisible({ timeout: 30000 })
		await page.locator('[data-cy="gridPageEdit"]').click()
		await page.getByRole('button', { name: 'Actions for Notes' }).click()
		await page.getByRole('menuitem', { name: 'Configure widget' }).click()
		const dialog = page.locator('[data-cy="addWidgetModal"]')
		await dialog.locator('[data-cy="pageActionAdd"]').click()
		const row = dialog.locator('[data-cy="pageActionRow-0"]')
		await row.getByLabel('Label').fill('Go to the report')
		await row.locator('.vs__selected, input').last().click()
		await page.locator('.vs__dropdown-option', { hasText: 'Report' }).click()
		await dialog.locator('[data-cy="addWidgetSubmit"]').click()
		await expect(dialog).toBeHidden()
		await page.locator('[data-cy="gridPageSave"]').click()
		await expect(page.locator('[data-cy="gridPageEdit"]')).toBeVisible()

		const saved = await ocsData(asManager, manager, 'GET', `${API}/${app.id}/pages/${intake.id}`)
		expect(saved.widgets[0].actions).toEqual([{ id: 'action-1', label: 'Go to the report', icon: null, kind: 'open_page', settings: { page: 'report' } }])
		expect(saved.actions).toEqual([])

		const widgetButton = page.locator('[data-cy="gridWidgetActions"] [data-cy="pageAction-action-1"]')
		await expect(widgetButton).toBeVisible()
		await page.setViewportSize({ width: 360, height: 800 })
		await expect(widgetButton).toBeVisible()
		const overflow = await page.evaluate(() => document.documentElement.scrollWidth - document.documentElement.clientWidth)
		expect(overflow).toBeLessThanOrEqual(0)
		await page.screenshot({ path: 'screenshots/proto-3454/widget-action-360.png' })
		await widgetButton.focus()
		await page.keyboard.press('Enter')
		await expect(page).toHaveURL(new RegExp(`/application/${app.id}/page/${report.id}$`))

		for (const context of [admin, asManager, asReader]) {
			await context.dispose()
		}
	})
})
