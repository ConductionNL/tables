/*!
 * SPDX-FileCopyrightText: 2026 Nextcloud GmbH and Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

import { type APIRequestContext, type Page } from '@playwright/test'
import { test, expect } from '../support/fixtures'
import { createRandomUser, ocsRequest, type TestUser } from '../support/api'
import { login } from '../support/login'

const API = '/ocs/v2.php/apps/tables/api/2/applications'

async function createApplication(request: APIRequestContext, owner: TestUser): Promise<number> {
	const created = await ocsRequest(request, owner, {
		method: 'POST',
		url: `${API}?format=json`,
		data: { name: 'Projects CRM', iconName: 'star', description: '' },
	})
	const contextId = (await created.json()).ocs.data.id
	const page = await ocsRequest(request, owner, { method: 'POST', url: `${API}/${contextId}/pages?format=json`, data: { title: 'Clients' } })
	const pageId = (await page.json()).ocs.data.id
	await ocsRequest(request, owner, { method: 'POST', url: `${API}/${contextId}/menu?format=json`, data: { target: { pageId } } })
	return contextId
}

async function shareReadOnly(request: APIRequestContext, owner: TestUser, contextId: number, reader: TestUser) {
	await ocsRequest(request, owner, {
		method: 'POST',
		url: '/index.php/apps/tables/api/1/shares',
		data: {
			nodeId: contextId,
			nodeType: 'context',
			receiver: reader.userId,
			receiverType: 'user',
			permissionRead: true,
			permissionCreate: false,
			permissionUpdate: false,
			permissionDelete: false,
			permissionManage: false,
			displayMode: 2,
		},
	})
}

async function openStandalone(page: Page, contextId: number) {
	await page.goto(`/index.php/apps/tables/app/${contextId}`)
	await expect(page.getByRole('navigation', { name: 'Application menu' })).toBeVisible({ timeout: 30000 })
}

test.describe('Application shell', () => {
	test('the owner follows the menu and can edit the application', async ({ userPage: { page, user } }) => {
		const contextId = await createApplication(page.request, user)
		await openStandalone(page, contextId)

		const menu = page.getByRole('navigation', { name: 'Application menu' })
		await expect(menu.getByRole('link', { name: 'Home' })).toBeVisible()
		await menu.getByRole('link', { name: 'Clients' }).click()
		await expect(page).toHaveURL(new RegExp(`/application/${contextId}/page/\\d+`))

		const edit = page.locator('[data-cy="application-edit"]')
		await expect(edit).toBeVisible()
		await edit.getByRole('button').or(edit.getByRole('link')).first().focus()
		await page.keyboard.press('Enter')
		// The first activation opens the editor, also when the menu showed before the page did
		await expect(page.getByRole('dialog', { name: 'Edit application' })).toBeVisible()
	})

	test('a reader follows the menu but has no edit entry', async ({ userPage: { page, user }, browser, baseURL }) => {
		const contextId = await createApplication(page.request, user)
		// A fresh context: the owner's request carries the owner's session, which may not create users
		const readerContext = await browser.newContext({ baseURL })
		const readerPage = await readerContext.newPage()
		const reader = await createRandomUser(readerPage.request)
		await shareReadOnly(page.request, user, contextId, reader)

		await login(readerPage, reader)
		await openStandalone(readerPage, contextId)

		const menu = readerPage.getByRole('navigation', { name: 'Application menu' })
		await menu.getByRole('link', { name: 'Clients' }).click()
		await expect(readerPage).toHaveURL(new RegExp(`/application/${contextId}/page/\\d+`))
		await expect(readerPage.locator('[data-cy="application-edit"]')).toHaveCount(0)
		await readerContext.close()
	})

	test('a menu item that leads to a table shows its row count', async ({ userPage: { page, user } }) => {
		const table = await ocsRequest(page.request, user, { method: 'POST', url: '/index.php/apps/tables/api/1/tables', data: { title: 'Clients table' } })
		const tableId = (await table.json()).id
		const column = await ocsRequest(page.request, user, {
			method: 'POST',
			url: `/index.php/apps/tables/api/1/tables/${tableId}/columns`,
			data: { title: 'Name', type: 'text', subtype: 'line', mandatory: false },
		})
		const columnId = (await column.json()).id
		for (const name of ['Acme', 'Globex', 'Initech']) {
			await ocsRequest(page.request, user, { method: 'POST', url: `/index.php/apps/tables/api/1/tables/${tableId}/rows`, data: { data: { [columnId]: name } } })
		}
		const created = await ocsRequest(page.request, user, {
			method: 'POST',
			url: `${API}?format=json`,
			data: { name: 'Projects CRM', iconName: 'star', description: '', nodes: [{ id: tableId, type: 0, permissions: 1 }] },
		})
		const application = (await created.json()).ocs.data
		// The listing of one application keys its nodes by relation id
		const read = await ocsRequest(page.request, user, { method: 'GET', url: `${API}/${application.id}?format=json` })
		const nodeRelId = Number(Object.keys((await read.json()).ocs.data.nodes)[0])
		await ocsRequest(page.request, user, { method: 'POST', url: `${API}/${application.id}/menu?format=json`, data: { title: 'All clients', target: { nodeRelId } } })

		await openStandalone(page, application.id)
		const menu = page.getByRole('navigation', { name: 'Application menu' })
		await expect(menu.locator('[data-cy^="application-menu-count-"]')).toHaveText('3')

		// The item opens the table inside the application, in place of a page
		await menu.getByRole('link', { name: /All clients/ }).click()
		await expect(page).toHaveURL(new RegExp(`/application/${application.id}\\?node=${nodeRelId}`))
		const shown = page.locator('[data-cy="contextNode"]')
		await expect(shown.getByText('Initech')).toBeVisible()
		await expect(page.locator('[data-cy="context-title"]')).toContainText('Projects CRM')
	})

	test('an application that does not exist or may not be opened says it was not found', async ({ userPage: { page, user }, browser, baseURL }) => {
		const contextId = await createApplication(page.request, user)
		const otherContext = await browser.newContext({ baseURL })
		const otherPage = await otherContext.newPage()
		const other = await createRandomUser(otherPage.request)
		await login(otherPage, other)

		const locations = [
			`/index.php/apps/tables/app/${contextId}`,
			`/index.php/apps/tables/#/application/${contextId}`,
			'/index.php/apps/tables/app/999999999',
			'/index.php/apps/tables/#/application/999999999',
		]
		for (const location of locations) {
			await otherPage.goto(location)
			const notFound = otherPage.locator('[data-cy="application-not-found"]')
			await expect(notFound, location).toContainText('This application could not be found', { timeout: 30000 })
			await expect(notFound.getByRole('link', { name: 'Back to Tables' }), location).toHaveAttribute('href', /\/apps\/tables\/$/)
		}

		await otherPage.locator('[data-cy="application-not-found"]').getByRole('link', { name: 'Back to Tables' }).click()
		await expect(otherPage).toHaveURL(/\/apps\/tables\/(#\/)?$/)
		await otherContext.close()
	})
})
