/*!
 * SPDX-FileCopyrightText: 2026 Nextcloud GmbH and Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

import { type APIRequestContext, type Browser, type Page, test, expect } from '@playwright/test'
import { readFileSync } from 'node:fs'
import { login } from '../support/login'
import { installAppPackage } from '../support/appPackage'

const ADMIN = process.env.NC_USER ?? 'admin'
const ADMIN_PASSWORD = process.env.NC_PASS ?? 'admin'
const AUTH = 'Basic ' + Buffer.from(`${ADMIN}:${ADMIN_PASSWORD}`).toString('base64')
const HEADERS = { 'OCS-APIRequest': 'true', Accept: 'application/json', Authorization: AUTH }
const USER_PASSWORD = 'extremelySafePassword123'

async function createUser(request: APIRequestContext, userId: string): Promise<void> {
	const created = await request.post('/ocs/v2.php/cloud/users?format=json', {
		headers: HEADERS,
		form: { userid: userId, password: USER_PASSWORD },
	})
	expect(created.ok(), await created.text()).toBeTruthy()
}

/**
 * Opens the generated app as another user and returns its page.
 */
async function openAs(browser: Browser, userId: string, appId: string): Promise<Page> {
	const context = await browser.newContext({ baseURL: test.info().project.use.baseURL })
	const page = await context.newPage()
	await login(page, { userId, password: USER_PASSWORD })
	await page.goto(`/index.php/apps/${appId}/`)
	return page
}

test.describe('A generated app', () => {

	test('opens its application at its own address', async ({ page, browser }) => {
		// application slugs are unique on the instance, so every run imports its own copy
		const suffix = Array.from({ length: 6 }, () => String.fromCharCode(97 + Math.floor(Math.random() * 26))).join('')
		const manifest = JSON.parse(readFileSync('tests/app-package/example-application.json', 'utf-8'))
		manifest.application.slug = `projects-crm-${suffix}`
		manifest.application.name = `Projects CRM ${suffix}`
		const appName = manifest.application.name
		const appId = `tables_app_projects_crm_${suffix}`
		let installedContextId = 0

		await test.step('generate and install the app', async () => {
			const imported = await page.request.post('/ocs/v2.php/apps/tables/api/2/manifest/import', {
				headers: HEADERS,
				data: { manifest },
			})
			expect(imported.ok(), await imported.text()).toBeTruthy()
			const contextId = (await imported.json()).ocs.data.context
			expect(contextId).toBeGreaterThan(0)

			const zip = await page.request.get(`/ocs/v2.php/apps/tables/api/2/contexts/${contextId}/app-package?version=1.0.0`, { headers: HEADERS })
			expect(zip.ok(), await zip.text()).toBeTruthy()
			await installAppPackage(Buffer.from(await zip.body()), appId)

			// the install imports a new application with the same name, after the one imported above
			const contexts = await page.request.get('/ocs/v2.php/apps/tables/api/2/contexts', { headers: HEADERS })
			const named = (await contexts.json()).ocs.data.filter((context: { name: string }) => context.name === appName)
			installedContextId = Math.max(...named.map((context: { id: number }) => context.id))
			expect(installedContextId).toBeGreaterThan(contextId)
		})

		await login(page, { userId: ADMIN, password: ADMIN_PASSWORD })

		await test.step('the app menu opens it', async () => {
			await page.goto('/index.php/apps/dashboard/')
			await page.getByRole('button', { name: 'Open apps menu', exact: true }).click()
			await page.getByRole('menuitem', { name: appName }).or(page.getByRole('link', { name: appName })).first().click()
			await expect(page).toHaveURL(new RegExp(`/apps/${appId}/?$`))
		})

		await test.step('it shows the application without Tables around it', async () => {
			await expect(page.getByRole('heading', { name: appName })).toBeVisible()
			await expect(page).toHaveTitle(`${appName} - Nextcloud`)
			await expect(page.locator('#app-navigation-vue')).toHaveCount(0)
		})

		await test.step('its other pages are reachable', async () => {
			await page.getByRole('tab', { name: 'Client report' }).click()
			await expect(page.getByRole('tab', { name: 'Client report' })).toHaveAttribute('aria-selected', 'true')
		})

		await test.step('the page tabs are reachable by keyboard', async () => {
			await page.goto(`/index.php/apps/${appId}/`)
			await expect(page.getByRole('heading', { name: appName })).toBeVisible()
			const focusedTab = page.locator('[role="tab"]:focus')
			for (let presses = 0; presses < 30 && await focusedTab.count() === 0; presses++) {
				await page.keyboard.press('Tab')
			}
			await expect(focusedTab).toHaveCount(1)
			for (let presses = 0; presses < 5 && (await focusedTab.textContent())?.trim() !== 'Client report'; presses++) {
				await page.keyboard.press('ArrowRight')
			}
			await expect(focusedTab).toHaveText('Client report')
			await page.keyboard.press('Enter')
			await expect(page.getByRole('tab', { name: 'Client report' })).toHaveAttribute('aria-selected', 'true')
		})

		await test.step('a user it is shared with sees it, a user without a share does not', async () => {
			const reader = `reader_${suffix}`
			const outsider = `outsider_${suffix}`
			await createUser(page.request, reader)
			await createUser(page.request, outsider)
			const shared = await page.request.post('/index.php/apps/tables/api/1/shares', {
				headers: { Authorization: AUTH },
				data: { nodeId: installedContextId, nodeType: 'context', receiver: reader, receiverType: 'user', permissionRead: true },
			})
			expect(shared.ok(), await shared.text()).toBeTruthy()

			const readerPage = await openAs(browser, reader, appId)
			await expect(readerPage.getByRole('heading', { name: appName })).toBeVisible()
			await expect(readerPage.getByRole('tab', { name: 'Client report' })).toBeVisible()
			await readerPage.context().close()

			const outsiderPage = await openAs(browser, outsider, appId)
			await expect(outsiderPage.getByRole('tab', { name: 'Client report' })).toHaveCount(0)
			await expect(outsiderPage.getByRole('heading', { name: appName })).toHaveCount(0)
			await outsiderPage.context().close()
		})
	})
})
