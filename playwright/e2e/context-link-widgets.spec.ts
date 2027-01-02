/*!
 * SPDX-FileCopyrightText: 2026 Nextcloud GmbH and Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

import { type APIRequestContext } from '@playwright/test'
import { test, expect } from '../support/fixtures'
import { createRandomUser, ocsRequest, type TestUser } from '../support/api'

test.use({ viewport: { width: 1600, height: 1000 } })

const API = '/ocs/v2.php/apps/tables/api/2'

async function createTable(request: APIRequestContext, user: TestUser, title: string): Promise<number> {
	const table = await ocsRequest(request, user, { method: 'POST', url: '/index.php/apps/tables/api/1/tables', data: { title } })
	return (await table.json()).id
}

async function createApplication(request: APIRequestContext, user: TestUser, name: string) {
	const tableId = await createTable(request, user, name + ' table')
	const context = await ocsRequest(request, user, {
		method: 'POST',
		url: `${API}/contexts?format=json`,
		data: { name, iconName: 'star', description: '', nodes: [{ id: tableId, type: 0, permissions: 1 }] },
	})
	const contextId = (await context.json()).ocs.data.id
	const linksPage = await ocsRequest(request, user, { method: 'POST', url: `${API}/contexts/${contextId}/pages?format=json`, data: { title: 'Links' } })
	const targetPage = await ocsRequest(request, user, { method: 'POST', url: `${API}/contexts/${contextId}/pages?format=json`, data: { title: 'Overview' } })
	const target = (await targetPage.json()).ocs.data
	return { contextId, tableId, pageId: (await linksPage.json()).ocs.data.id, targetPageId: target.id, targetSlug: target.slug }
}

function savePage(request: APIRequestContext, user: TestUser, contextId: number, pageId: number, widgets: object[]) {
	// Not through ocsRequest, which throws on a refusal: the refusal is what one test checks
	return request.fetch(`${API}/contexts/${contextId}/pages/${pageId}?format=json`, {
		method: 'PATCH',
		headers: {
			'OCS-APIRequest': 'true',
			Authorization: 'Basic ' + Buffer.from(`${user.userId}:${user.password}`).toString('base64'),
			'Content-Type': 'application/json',
		},
		data: { version: 0, widgets },
	})
}

test.describe('Link widgets', () => {
	test('A link opens a page of the application and a list shows its links', async ({ userPage: { page, user } }) => {
		const app = await createApplication(page.request, user, 'link view')
		const saved = await savePage(page.request, user, app.contextId, app.pageId, [
			{ type: 'link', gridX: 0, gridY: 0, gridWidth: 4, gridHeight: 1, settings: { label: 'To the overview', link: { kind: 'page', target: app.targetSlug }, variant: 'primary' } },
			{
				type: 'links',
				gridX: 4,
				gridY: 0,
				gridWidth: 4,
				gridHeight: 3,
				settings: {
					heading: 'Useful',
					items: [
						{ label: 'The table', link: { kind: 'table', target: String(app.tableId) } },
						{ label: 'Nextcloud', link: { kind: 'url', target: 'https://nextcloud.com' } },
					],
				},
			},
		])
		expect(saved.ok()).toBe(true)

		await page.goto(`/index.php/apps/tables/#/application/${app.contextId}/page/${app.pageId}`)
		const list = page.getByRole('navigation', { name: 'Useful' })
		await expect(list.getByRole('heading', { name: 'Useful' })).toBeVisible({ timeout: 30000 })
		await expect(list.getByRole('link')).toHaveCount(2)
		await expect(list.getByRole('link', { name: 'Nextcloud' })).toHaveAttribute('target', '_blank')

		await page.getByRole('link', { name: 'To the overview' }).click()
		await expect(page).toHaveURL(new RegExp(`/application/${app.contextId}/page/${app.targetPageId}$`))
	})

	test('A link to a table outside the application is refused on save', async ({ userPage: { page, user } }) => {
		const app = await createApplication(page.request, user, 'link refused')
		const outside = await createTable(page.request, user, 'outside table')
		const saved = await savePage(page.request, user, app.contextId, app.pageId, [
			{ type: 'links', gridX: 0, gridY: 0, gridWidth: 4, gridHeight: 3, settings: { items: [{ label: 'Elsewhere', link: { kind: 'table', target: String(outside) } }] } },
		])
		expect(saved.status()).toBe(400)
		expect((await saved.json()).ocs.data.message).toContain('not part of this application')
	})

	test('A reader of the application cannot save a page with a links widget', async ({ userPage: { page, user }, request }) => {
		const app = await createApplication(page.request, user, 'link reader')
		// a request without the owner's session, so the reader's own account is used
		const reader = await createRandomUser(request)
		const share = await ocsRequest(page.request, user, {
			method: 'POST',
			url: '/index.php/apps/tables/api/1/shares',
			data: { nodeId: app.contextId, nodeType: 'context', receiver: reader.userId, receiverType: 'user', permissionRead: true, permissionCreate: false, permissionUpdate: false, permissionDelete: false, permissionManage: false },
		})
		expect(share.ok()).toBe(true)

		const saved = await savePage(request, reader, app.contextId, app.pageId, [
			{ type: 'links', gridX: 0, gridY: 0, gridWidth: 4, gridHeight: 3, settings: { heading: 'Useful', items: [{ label: 'The table', link: { kind: 'table', target: String(app.tableId) } }] } },
		])
		expect(saved.status()).toBe(403)
	})

	test('Deleting a table drops its item from a list and keeps the others', async ({ userPage: { page, user } }) => {
		const app = await createApplication(page.request, user, 'link cleanup')
		const saved = await savePage(page.request, user, app.contextId, app.pageId, [
			{
				type: 'links',
				gridX: 0,
				gridY: 0,
				gridWidth: 4,
				gridHeight: 3,
				settings: {
					heading: 'Kept',
					items: [
						{ label: 'The table', link: { kind: 'table', target: String(app.tableId) } },
						{ label: 'The overview', link: { kind: 'page', target: app.targetSlug } },
					],
				},
			},
		])
		expect(saved.ok()).toBe(true)
		const deleted = await ocsRequest(page.request, user, { method: 'DELETE', url: `/index.php/apps/tables/api/1/tables/${app.tableId}` })
		expect(deleted.ok()).toBe(true)

		await page.goto(`/index.php/apps/tables/#/application/${app.contextId}/page/${app.pageId}`)
		const list = page.getByRole('navigation', { name: 'Kept' })
		await expect(list.getByRole('link', { name: 'The overview' })).toBeVisible({ timeout: 30000 })
		await expect(list.getByRole('link', { name: 'The table' })).toHaveCount(0)
	})

	test('Quick links show their buttons and a tile opens what it links to', async ({ userPage: { page, user } }) => {
		const app = await createApplication(page.request, user, 'tile view')
		const saved = await savePage(page.request, user, app.contextId, app.pageId, [
			{
				type: 'quicklinks',
				gridX: 0,
				gridY: 0,
				gridWidth: 6,
				gridHeight: 1,
				settings: { items: [{ label: 'Star', icon: 'star', link: { kind: 'page', target: app.targetSlug } }, { label: 'Web', icon: '', link: { kind: 'url', target: 'https://nextcloud.com' } }] },
			},
			{ type: 'tile', gridX: 6, gridY: 0, gridWidth: 3, gridHeight: 2, settings: { heading: 'Overview tile', text: 'Everything at a glance', icon: 'star', link: { kind: 'page', target: app.targetSlug } } },
		])
		expect(saved.ok()).toBe(true)

		await page.goto(`/index.php/apps/tables/#/application/${app.contextId}/page/${app.pageId}`)
		const quickLinks = page.getByRole('navigation', { name: 'Quick links' })
		await expect(quickLinks.getByRole('link')).toHaveCount(2, { timeout: 30000 })
		await expect(quickLinks.getByRole('link', { name: 'Web' })).toHaveAttribute('target', '_blank')

		await page.getByRole('link', { name: /Overview tile/ }).click()
		await expect(page).toHaveURL(new RegExp(`/application/${app.contextId}/page/${app.targetPageId}$`))
	})
})
