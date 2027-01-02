/*!
 * SPDX-FileCopyrightText: 2026 Nextcloud GmbH and Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

import { test, expect } from '@playwright/test'
import { login } from '../support/login'

const THRESHOLD_URL = '/ocs/v2.php/apps/provisioning_api/api/v1/config/apps/tables/rowsPagingThreshold'
const ADMIN = { Authorization: 'Basic ' + Buffer.from('admin:admin').toString('base64'), 'OCS-APIRequest': 'true' }

test.describe('Paging threshold in the admin settings', () => {
	test.afterEach(async ({ request }) => {
		await request.delete(THRESHOLD_URL, { headers: ADMIN })
	})

	test('An administrator saves the threshold and it is stored', async ({ page, request }) => {
		await login(page)
		await page.goto('/index.php/settings/admin/additional')

		const field = page.getByLabel('Rows before the table view pages')
		await expect(field).toBeVisible({ timeout: 30000 })
		await field.fill('120')

		const saved = page.waitForResponse(r => r.url().includes('/config/apps/tables/rowsPagingThreshold') && r.request().method() === 'POST')
		await page.getByRole('button', { name: 'Save' }).click()

		// Nextcloud asks for the password unless the admin signed in within the last half hour
		const dialog = page.getByRole('dialog')
		if (await dialog.isVisible({ timeout: 3000 }).catch(() => false)) {
			await dialog.getByLabel('Password').fill('admin')
			await dialog.getByRole('button', { name: 'Confirm' }).click()
		}

		expect((await saved).ok()).toBe(true)
		await expect(page.locator('.toast-success').filter({ hasText: 'Saved' })).toBeVisible()

		const stored = await request.get('/ocs/v2.php/apps/provisioning_api/api/v1/config/apps/tables/rowsPagingThreshold?format=json', { headers: ADMIN })
		expect((await stored.json()).ocs.data.data).toBe('120')

		await page.reload()
		await expect(page.getByLabel('Rows before the table view pages')).toHaveValue('120', { timeout: 30000 })
	})

	test('A value that is not a whole number cannot be saved', async ({ page }) => {
		await login(page)
		await page.goto('/index.php/settings/admin/additional')

		const field = page.getByLabel('Rows before the table view pages')
		await expect(field).toBeVisible({ timeout: 30000 })
		await field.fill('-5')

		await expect(page.getByText('Enter a whole number, 0 or more.')).toBeVisible()
		await expect(page.getByRole('button', { name: 'Save' })).toBeDisabled()
	})
})
