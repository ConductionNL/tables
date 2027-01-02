/*!
 * SPDX-FileCopyrightText: 2026 Nextcloud GmbH and Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

import { test, expect } from '../support/fixtures'
import { ocsRequest } from '../support/api'
import { ensureNavigationOpen, openCreateApplicationEntry } from '../support/commands'

const API = '/ocs/v2.php/apps/tables/api/2'

test.describe('Create an application from an example', () => {
	test('the create entry offers the examples, asks for a name and opens the new application', async ({ userPage: { page, user } }) => {
		await page.goto('/index.php/apps/tables')
		await ensureNavigationOpen(page)

		const dialog = page.locator('[data-cy="createContextModal"]')
		await (await openCreateApplicationEntry(page)).click()
		await expect(dialog).toBeVisible()

		const example = dialog.locator('[data-cy="createContextExample"]').filter({ hasText: 'Case management' })
		await expect(example).toBeVisible()
		await example.click()

		const title = dialog.locator('[data-cy="createContextTitle"]')
		await expect(title).toHaveValue('Case management')
		await title.fill('Case management e2e')
		await dialog.locator('[data-cy="createContextSubmitBtn"]').click()

		await expect(page).toHaveURL(/#\/application\/\d+/)
		await expect(page.getByRole('heading', { name: 'Case management e2e' }).first()).toBeVisible()

		const applications = await ocsRequest(page.request, user, { method: 'GET', url: `${API}/contexts?format=json` })
		const names = (await applications.json()).ocs.data.map((application: { name: string }) => application.name)
		expect(names).toContain('Case management e2e')
	})
})
