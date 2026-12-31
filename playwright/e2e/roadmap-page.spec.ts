/*!
 * SPDX-FileCopyrightText: 2026 Nextcloud GmbH and Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

import { type APIRequestContext } from '@playwright/test'
import { test, expect } from '../support/fixtures'
import { createRandomUser, ocsRequest, type TestUser } from '../support/api'
import { login } from '../support/login'

const API = '/ocs/v2.php/apps/tables/api/2/applications'

const SETTINGS = {
	features: [{ title: 'Export to CSV', description: 'Every table exports its rows as CSV.' }],
	roadmap: [
		{ title: 'Charts', description: 'Bars, lines and pies on a grid page.', status: 'inProgress' },
		{ title: 'Maps', description: '', status: 'planned' },
	],
}

async function createRoadmapApplication(request: APIRequestContext, owner: TestUser): Promise<{ contextId: number, pageId: number }> {
	const created = await ocsRequest(request, owner, {
		method: 'POST',
		url: `${API}?format=json`,
		data: { name: 'Product plans', iconName: 'star', description: '' },
	})
	const contextId = (await created.json()).ocs.data.id
	const page = await ocsRequest(request, owner, {
		method: 'POST',
		url: `${API}/${contextId}/roadmap-pages?format=json`,
		data: { title: 'Roadmap', settings: SETTINGS },
	})
	const pageId = (await page.json()).ocs.data.id
	await ocsRequest(request, owner, { method: 'POST', url: `${API}/${contextId}/menu?format=json`, data: { target: { pageId } } })
	return { contextId, pageId }
}

/** A request as the given user that answers with its status instead of throwing on an error. */
async function statusOf(request: APIRequestContext, user: TestUser, method: string, url: string, data: object): Promise<number> {
	const response = await request.fetch(url, {
		method,
		headers: {
			'OCS-APIRequest': 'true',
			Authorization: 'Basic ' + Buffer.from(`${user.userId}:${user.password}`).toString('base64'),
			'Content-Type': 'application/json',
		},
		data,
	})
	return response.status()
}

test.describe('Features and roadmap page', () => {
	test('the owner opens the page, reads an entry and saves new entries', async ({ userPage: { page, user } }) => {
		const { contextId, pageId } = await createRoadmapApplication(page.request, user)

		await page.goto(`/index.php/apps/tables/app/${contextId}`)
		const menu = page.getByRole('navigation', { name: 'Application menu' })
		await menu.getByRole('link', { name: 'Roadmap' }).click()

		const roadmap = page.locator('[data-cy="features-roadmap"]')
		await expect(roadmap.locator('[data-cy="features-list"]')).toContainText('Export to CSV')
		await expect(roadmap.locator('[data-cy="roadmap-inProgress"]')).toContainText('Charts')
		await expect(roadmap.locator('[data-cy="roadmap-planned"]')).toContainText('Maps')

		await roadmap.getByRole('button', { name: 'Charts' }).click()
		await expect(page.locator('[data-cy="features-roadmap-sidebar"]')).toContainText('Bars, lines and pies on a grid page.')
		// The sidebar sits beside the app content, not at the end of the page
		await expect(roadmap.locator('[data-cy="features-roadmap-sidebar"]')).toHaveCount(0)

		const current = await ocsRequest(page.request, user, { method: 'GET', url: `${API}/${contextId}/pages/${pageId}?format=json` })
		const version = (await current.json()).ocs.data.version
		await ocsRequest(page.request, user, {
			method: 'PATCH',
			url: `${API}/${contextId}/pages/${pageId}?format=json`,
			data: { version, settings: { features: SETTINGS.features, roadmap: [{ title: 'Charts', status: 'done' }] } },
		})
		await page.reload()
		await expect(page.locator('[data-cy="roadmap-done"]')).toContainText('Charts')
		await expect(page.locator('[data-cy="roadmap-planned"]')).toHaveCount(0)
	})

	test('a reader sees the page but may not create or change one', async ({ userPage: { page, user }, browser, baseURL }) => {
		const { contextId, pageId } = await createRoadmapApplication(page.request, user)
		const readerContext = await browser.newContext({ baseURL })
		const readerPage = await readerContext.newPage()
		const reader = await createRandomUser(readerPage.request)
		await ocsRequest(page.request, user, {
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

		await login(readerPage, reader)
		await readerPage.goto(`/index.php/apps/tables/app/${contextId}`)
		await readerPage.getByRole('navigation', { name: 'Application menu' }).getByRole('link', { name: 'Roadmap' }).click()
		await expect(readerPage.locator('[data-cy="roadmap-inProgress"]')).toContainText('Charts')

		// After the walk: a request as the reader signs the reader's context in
		expect(await statusOf(readerPage.request, reader, 'POST', `${API}/${contextId}/roadmap-pages?format=json`, { title: 'Mine', settings: SETTINGS })).toBe(403)
		expect(await statusOf(readerPage.request, reader, 'PATCH', `${API}/${contextId}/pages/${pageId}?format=json`, { version: 1, settings: SETTINGS })).toBe(403)
		await readerContext.close()
	})
})
