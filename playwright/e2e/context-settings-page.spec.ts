/*!
 * SPDX-FileCopyrightText: 2026 Nextcloud GmbH and Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

import { test, expect } from '../support/fixtures'
import type { APIRequestContext } from '@playwright/test'
import { createRandomUser, ocsRequest, type TestUser } from '../support/api'
import { login } from '../support/login'

const API = '/ocs/v2.php/apps/tables/api/2/applications'

const SCHEMA = {
	type: 'object',
	properties: {
		contact: { type: 'string', title: 'Contact address' },
		perPage: { type: 'integer', title: 'Items per page' },
		notify: { type: 'boolean', title: 'Notify managers' },
	},
	required: ['contact'],
}

async function ocsData(request: APIRequestContext, user: TestUser, method: string, url: string, data?: Record<string, unknown>) {
	const res = await ocsRequest(request, user, { method, url: `${url}?format=json`, data })
	return (await res.json()).ocs.data
}

test.describe('Settings page of an application', () => {
	test('a number outside its range is refused, a list shows its values, and saving one setting keeps the others', async ({ userPage: { page, user } }) => {
		const app = await ocsData(page.request, user, 'POST', API, { name: 'Range app', iconName: 'equalizer', description: '' })
		const schema = {
			type: 'object',
			properties: {
				contact: { type: 'string', title: 'Contact address' },
				maxOpen: { type: 'integer', title: 'Open cases', minimum: 1, maximum: 50 },
				tags: { type: 'array', title: 'Tags', items: { type: 'string' } },
			},
		}
		await ocsData(page.request, user, 'PUT', `${API}/${app.id}/settings/schema`, { schema })
		await ocsData(page.request, user, 'PUT', `${API}/${app.id}/settings/values`, { values: { contact: 'desk@example.org', maxOpen: 10, tags: ['urgent', 'intake'] } })
		const settingsPage = await ocsData(page.request, user, 'POST', `${API}/${app.id}/pages`, { title: 'Settings', slug: 'settings', pageType: 'settings' })

		await page.goto(`/index.php/apps/tables/#/application/${app.id}/page/${settingsPage.id}`)
		const form = page.locator('[data-cy="settingsPage"]')
		await expect(form.locator('[data-cy="settingsField-tags"]')).toContainText('urgent')
		await expect(form.locator('[data-cy="settingsField-tags"]')).toContainText('intake')
		await expect(form.locator('[data-cy="settingsField-maxOpen"]')).toContainText('From 1 to 50.')

		await form.getByLabel('Open cases').fill('500')
		await form.getByLabel('Open cases').press('Enter')
		await expect(form.locator('[data-cy="settingsField-maxOpen"]')).toContainText('must be at most 50')

		// another manager saves the contact meanwhile; saving the number keeps that contact
		await ocsData(page.request, user, 'PUT', `${API}/${app.id}/settings/values`, { values: { contact: 'other@example.org' } })
		await form.getByLabel('Open cases').fill('20')
		await form.getByLabel('Open cases').press('Enter')
		await expect(form.locator('[data-cy="settingsField-maxOpen"]').getByRole('img', { name: 'Saved' }).first()).toBeVisible()
		const stored = await ocsData(page.request, user, 'GET', `${API}/${app.id}/settings`)
		expect(stored.values).toEqual({ contact: 'other@example.org', maxOpen: 20, tags: ['urgent', 'intake'] })
	})

	test('a manager edits the settings in place, a member sees them read-only and cannot save', async ({ userPage: { page, user }, browser, baseURL, playwright }) => {
		const app = await ocsData(page.request, user, 'POST', API, { name: 'Settings app', iconName: 'equalizer', description: '' })
		await ocsData(page.request, user, 'PUT', `${API}/${app.id}/settings/schema`, { schema: SCHEMA })
		await ocsData(page.request, user, 'PUT', `${API}/${app.id}/settings/values`, { values: { contact: 'desk@example.org', perPage: 25, notify: false } })
		const settingsPage = await ocsData(page.request, user, 'POST', `${API}/${app.id}/pages`, { title: 'Settings', slug: 'settings', pageType: 'settings' })

		// the manager: one form, saved per field with a checkmark, no edit mode
		await page.goto(`/index.php/apps/tables/#/application/${app.id}/page/${settingsPage.id}`)
		const form = page.locator('[data-cy="settingsPage"]')
		await expect(form.getByLabel('Contact address')).toHaveValue('desk@example.org')
		await form.getByLabel('Contact address').fill('intake@example.org')
		await form.getByLabel('Contact address').press('Tab')
		await expect(form.locator('[data-cy="settingsField-contact"]').getByRole('img', { name: 'Saved' }).first()).toBeVisible()
		await form.getByLabel('Items per page').fill('2.5')
		await form.getByLabel('Items per page').press('Enter')
		await expect(form.locator('[data-cy="settingsField-perPage"]')).toContainText('Enter a whole number.')
		const stored = await ocsData(page.request, user, 'GET', `${API}/${app.id}/settings`)
		expect(stored.values).toEqual({ contact: 'intake@example.org', perPage: 25, notify: false })

		// a member who does not manage the application
		const adminApi = await playwright.request.newContext({ baseURL })
		const reader = await createRandomUser(adminApi)
		await adminApi.dispose()
		await ocsRequest(page.request, user, {
			method: 'POST',
			url: '/index.php/apps/tables/api/1/shares',
			data: { nodeId: app.id, nodeType: 'context', receiver: reader.userId, receiverType: 'user', permissionRead: true, displayMode: 2 },
		})
		const readerContext = await browser.newContext({ baseURL, viewport: { width: 360, height: 800 } })
		const readerPage = await readerContext.newPage()
		await login(readerPage, reader)
		await readerPage.goto(`/index.php/apps/tables/#/application/${app.id}/page/${settingsPage.id}`)
		const readerForm = readerPage.locator('[data-cy="settingsPage"]')
		await expect(readerForm.getByLabel('Contact address')).toHaveValue('intake@example.org')
		await expect(readerForm.getByLabel('Contact address')).toHaveAttribute('readonly', '')
		await expect(readerForm.getByRole('switch')).toBeDisabled()
		expect(await readerPage.evaluate(() => document.documentElement.scrollWidth - document.documentElement.clientWidth)).toBe(0)

		// the reader's own request is refused by the settings route; a fresh context has no manager session
		const readerApi = await playwright.request.newContext({ baseURL })
		const refused = await readerApi.put(`${API}/${app.id}/settings/values?format=json`, {
			headers: { 'OCS-APIRequest': 'true', Authorization: 'Basic ' + Buffer.from(`${reader.userId}:${reader.password}`).toString('base64') },
			data: { values: { contact: 'reader@example.org' } },
		})
		expect(refused.status()).toBe(403)
		await readerApi.dispose()
		await readerContext.close()
	})
})
