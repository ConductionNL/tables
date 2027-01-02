/*!
 * SPDX-FileCopyrightText: 2026 Nextcloud GmbH and Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

import { test, expect } from '../support/fixtures'
import { ocsRequest } from '../support/api'
import { ensureNavigationOpen } from '../support/commands'

const API = '/ocs/v2.php/apps/tables/api/2'

test.describe('Import an application file', () => {
	test('the copy on the same instance gets a name of its own and the rows of the file', async ({ userPage: { page, user } }) => {
		const created = await ocsRequest(page.request, user, { method: 'POST', url: `${API}/application-templates/meeting-actions?format=json`, data: { name: 'Meeting actions' } })
		const source = (await created.json()).ocs.data
		const download = await page.request.get(`${API}/applications/${source.context}/archive`, { headers: { 'OCS-APIRequest': 'true' } })
		expect(download.status()).toBe(200)
		expect(download.headers()['content-disposition']).toContain('filename="Meeting actions.tablesapp"')
		const file = await download.body()

		await page.goto('/index.php/apps/tables')
		await ensureNavigationOpen(page)
		const importAction = page.locator('[data-cy="importApplicationFileIcon"]').first()
		if (!(await importAction.isVisible())) {
			await page.locator('.app-navigation-caption').filter({ hasText: 'Applications' }).getByRole('button', { name: 'Actions' }).click()
		}
		await importAction.click()
		const dialog = page.locator('[data-cy="importApplicationFileModal"]')
		await dialog.locator('[data-cy="importApplicationFileInput"]').setInputFiles({ name: 'Meeting actions.tablesapp', mimeType: 'application/vnd.nextcloud.tables.app+zip', buffer: file })
		await expect(dialog.locator('[data-cy="importApplicationFilePreview"]')).toContainText('6 rows')
		const name = dialog.getByLabel('Name of the new application')
		await expect(name).toHaveValue('Meeting actions')
		await name.fill('Meeting actions copy')
		await dialog.locator('[data-cy="importApplicationFileSubmit"]').click()

		await expect(page.locator('[data-cy="navigationContextItem"]').filter({ hasText: 'Meeting actions copy' })).toBeVisible()
		const applications = (await (await ocsRequest(page.request, user, { method: 'GET', url: `${API}/contexts?format=json` })).json()).ocs.data
		const copy = applications.find((application: { name: string }) => application.name === 'Meeting actions copy')
		const manifest = (await (await ocsRequest(page.request, user, { method: 'GET', url: `${API}/applications/${copy.id}/manifest?format=json&rows[]=meetings&rows[]=actions` })).json()).ocs.data
		expect(manifest.rows.meetings).toHaveLength(3)
		expect(manifest.rows.actions).toHaveLength(6)
	})
})
