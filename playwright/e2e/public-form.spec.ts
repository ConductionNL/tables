/**
 * SPDX-FileCopyrightText: 2026 Nextcloud GmbH and Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

import { type APIRequestContext } from '@playwright/test'
import { test, expect } from '../support/fixtures'
import { ocsRequest, type TestUser } from '../support/api'

const API = '/ocs/v2.php/apps/tables/api/2'
const ADMIN: TestUser = { userId: 'admin', password: 'admin' } as TestUser

async function setPublicForms(request: APIRequestContext, enabled: boolean): Promise<void> {
	await ocsRequest(request, ADMIN, {
		method: 'POST',
		url: '/ocs/v2.php/apps/provisioning_api/api/v1/config/apps/tables/public_forms_enabled',
		form: { value: enabled ? '1' : '0' },
	})
}

async function createSharedForm(request: APIRequestContext, user: TestUser): Promise<{ token: string, tableId: number }> {
	const table = await ocsRequest(request, user, { method: 'POST', url: '/index.php/apps/tables/api/1/tables', data: { title: 'public sign-ups' } })
	const tableId = (await table.json()).id
	const column = await ocsRequest(request, user, {
		method: 'POST',
		url: `/index.php/apps/tables/api/1/tables/${tableId}/columns`,
		data: { title: 'Name', type: 'text', subtype: 'line', mandatory: true },
	})
	const nameId = (await column.json()).id
	const context = await ocsRequest(request, user, {
		method: 'POST',
		url: `${API}/contexts?format=json`,
		data: { name: 'public intake', iconName: 'equalizer', description: '', nodes: [{ id: tableId, type: 0, permissions: 15 }] },
	})
	const { id: contextId, nodes } = (await context.json()).ocs.data
	const page = await ocsRequest(request, user, {
		method: 'POST',
		url: `${API}/contexts/${contextId}/form-pages?format=json`,
		data: {
			title: 'Sign up',
			nodeRelId: Object.values(nodes as Record<string, { id: number }>)[0].id,
			form: { steps: [{ title: 'About you', columns: [nameId] }], confirmation: 'Thanks for signing up.' },
		},
	})
	const pageId = (await page.json()).ocs.data.id
	const share = await ocsRequest(request, user, { method: 'POST', url: `${API}/contexts/${contextId}/pages/${pageId}/share?format=json`, data: {} })
	return { token: (await share.json()).ocs.data.shareToken, tableId }
}

test.describe('A form shared by link', () => {
	test.beforeEach(async ({ request }) => {
		await setPublicForms(request, true)
	})

	test.afterEach(async ({ request }) => {
		await setPublicForms(request, false)
	})

	for (const width of [1280, 360]) {
		test(`a visitor without an account submits it at ${width} px`, async ({ userPage: { page, user }, browser, baseURL }) => {
			const { token, tableId } = await createSharedForm(page.request, user)

			const visitor = await browser.newContext({ baseURL, viewport: { width, height: 800 } })
			const form = await visitor.newPage()
			await form.goto(`/index.php/apps/tables/s/${token}`)
			await expect(form.locator('[data-cy="formPage"] form')).toBeVisible({ timeout: 30000 })

			await form.locator('[data-cy="formPageSubmit"]').click()
			await expect(form.getByText('"Name" should not be empty')).toBeVisible()

			await form.locator('[data-cy="Name"] input').fill('Ada Lovelace')
			await form.locator('[data-cy="formPageSubmit"]').click()
			await expect(form.locator('[data-cy="formPageConfirmation"]')).toHaveText(/Thanks for signing up\./)
			expect(await form.evaluate(() => document.documentElement.scrollWidth <= window.innerWidth)).toBe(true)

			const rows = await visitor.request.get(`${API}/public/${token}/rows`, { headers: { 'OCS-APIRequest': 'true' } })
			expect(rows.status()).toBe(404)
			await visitor.close()

			const owned = await ocsRequest(page.request, user, { method: 'GET', url: `/index.php/apps/tables/api/1/tables/${tableId}/rows` })
			const data = await owned.json()
			expect(data).toHaveLength(1)
			expect(data[0].data[0].value).toBe('Ada Lovelace')
		})
	}
})
