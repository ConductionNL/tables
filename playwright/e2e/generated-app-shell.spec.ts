/*!
 * SPDX-FileCopyrightText: 2026 Nextcloud GmbH and Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

import { test, expect } from '@playwright/test'
import { readFileSync } from 'node:fs'
import { login } from '../support/login'
import { installAppPackage } from '../support/appPackage'

const ADMIN = process.env.NC_USER ?? 'admin'
const ADMIN_PASSWORD = process.env.NC_PASS ?? 'admin'
const AUTH = 'Basic ' + Buffer.from(`${ADMIN}:${ADMIN_PASSWORD}`).toString('base64')

test.describe('A generated app', () => {

	test('opens its application at its own address', async ({ page }) => {
		// application slugs are unique on the instance, so every run imports its own copy
		const suffix = Array.from({ length: 6 }, () => String.fromCharCode(97 + Math.floor(Math.random() * 26))).join('')
		const manifest = JSON.parse(readFileSync('tests/app-package/example-application.json', 'utf-8'))
		manifest.application.slug = `projects-crm-${suffix}`
		manifest.application.name = `Projects CRM ${suffix}`
		const appName = manifest.application.name
		const appId = `tables_app_projects_crm_${suffix}`

		await test.step('generate and install the app', async () => {
			const headers = { 'OCS-APIRequest': 'true', Accept: 'application/json', Authorization: AUTH }
			const imported = await page.request.post('/ocs/v2.php/apps/tables/api/2/manifest/import', {
				headers,
				data: { manifest },
			})
			expect(imported.ok(), await imported.text()).toBeTruthy()
			const contextId = (await imported.json()).ocs.data.context
			expect(contextId).toBeGreaterThan(0)

			const zip = await page.request.get(`/ocs/v2.php/apps/tables/api/2/contexts/${contextId}/app-package?version=1.0.0`, { headers })
			expect(zip.ok(), await zip.text()).toBeTruthy()
			await installAppPackage(Buffer.from(await zip.body()), appId)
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
	})
})
