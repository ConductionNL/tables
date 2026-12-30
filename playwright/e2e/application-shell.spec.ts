/**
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
		await expect(page.getByRole('dialog')).toBeVisible()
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
})
