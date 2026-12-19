/**
 * SPDX-FileCopyrightText: 2026 Nextcloud GmbH and Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

import { request as apiRequest, type APIRequestContext } from '@playwright/test'
import { test, expect } from '../support/fixtures'
import { createRandomUser, type TestUser } from '../support/api'
import { login } from '../support/login'

/**
 * An OCS call as the given user.
 *
 * @param request request context
 * @param user the caller
 * @param method HTTP method
 * @param path path below /ocs/v2.php/apps/tables
 * @param data JSON body
 */
async function ocs(request: APIRequestContext, user: TestUser, method: string, path: string, data?: unknown) {
	const res = await request.fetch('/ocs/v2.php/apps/tables' + path, {
		method,
		headers: {
			'OCS-APIRequest': 'true',
			Accept: 'application/json',
			Authorization: 'Basic ' + Buffer.from(`${user.userId}:${user.password}`).toString('base64'),
		},
		data,
	})
	return { status: res.status(), body: await res.json().catch(() => null) }
}

test.describe('Detail page: activity and lock (acceptance path 5)', () => {
	test('two users see the lock, a refused save and the activity', async ({ browser, baseURL, userPage: { page, user: owner } }) => {
		// API calls run outside the browsers, so no session cookie overrides the basic auth.
		const request = await apiRequest.newContext({ baseURL })
		const other = await createRandomUser(request)

		const table = (await ocs(request, owner, 'POST', '/api/2/tables', { title: 'Cases' })).body.ocs.data
		const column = (await ocs(request, owner, 'POST', '/api/2/columns/text', { baseNodeId: table.id, baseNodeType: 'table', title: 'Status', subtype: 'line' })).body.ocs.data
		const row = (await ocs(request, owner, 'POST', `/api/2/tables/${table.id}/rows`, { data: { [column.id]: 'new' } })).body.ocs.data
		await ocs(request, owner, 'PUT', `/api/2/tables/${table.id}/rows/${row.id}`, { data: [{ columnId: column.id, value: 'in progress' }] })
		const context = (await ocs(request, owner, 'POST', '/api/2/contexts', { name: 'Case app', iconName: 'equalizer', nodes: [{ id: table.id, type: 0, permissions: 15 }] })).body.ocs.data
		const nodes = Object.values((await ocs(request, owner, 'GET', `/api/2/contexts/${context.id}`)).body.ocs.data.nodes) as { id: number }[]
		const detailPage = (await ocs(request, owner, 'POST', `/api/2/contexts/${context.id}/detail-pages`, { title: 'Case', nodeRelId: nodes[0].id })).body.ocs.data
		const share = await request.post('/index.php/apps/tables/api/1/shares', {
			headers: { Authorization: 'Basic ' + Buffer.from(`${owner.userId}:${owner.password}`).toString('base64') },
			data: { nodeId: context.id, nodeType: 'context', receiver: other.userId, receiverType: 'user', permissionRead: true, permissionCreate: true, permissionUpdate: true, permissionDelete: false, permissionManage: false },
		})
		expect(share.status()).toBe(200)
		const detailUrl = `/index.php/apps/tables/#/application/${context.id}/page/${detailPage.id}/row/${row.id}`

		// Browser A: the owner takes the lock by keyboard.
		await page.goto(detailUrl)
		const lockButton = page.locator('[data-cy="detailRowLockButton"]')
		await lockButton.focus()
		await page.keyboard.press('Enter')
		await expect(page.locator('[data-cy="detailRowLockedByMe"]')).toBeVisible()

		// Browser B: the other user sees who holds the lock and gets no lock button.
		const otherContext = await browser.newContext({ baseURL })
		const otherPage = await otherContext.newPage()
		await login(otherPage, other)
		await otherPage.goto(detailUrl)
		await expect(otherPage.locator('[data-cy="detailRowLockedByOther"]')).toContainText(`Locked by ${owner.userId}`)
		await expect(otherPage.locator('[data-cy="detailRowLockButton"]')).toHaveCount(0)

		// A save by B is refused with the holder.
		const refused = await ocs(request, other, 'PUT', `/api/2/tables/${table.id}/rows/${row.id}`, { data: [{ columnId: column.id, value: 'done' }] })
		expect(refused.status).toBe(423)
		expect(refused.body.ocs.data.lock.userId).toBe(owner.userId)

		// B reads the activity, newest first.
		await otherPage.locator('[data-cy="detailPageActivity"]').click()
		const entries = otherPage.locator('[data-cy="rowActivity"] .row-activity__entry')
		await expect(entries).toHaveCount(2)
		await expect(entries.first()).toContainText('changed the row')
		await expect(entries.first()).toContainText('in progress')

		// A releases the lock; B's header follows within one poll.
		await page.locator('[data-cy="detailRowUnlockButton"]').click()
		await expect(otherPage.locator('[data-cy="detailRowLockedByOther"]')).toHaveCount(0, { timeout: 20000 })
		await expect(otherPage.locator('[data-cy="detailRowLockButton"]')).toBeVisible()

		await otherContext.close()
		await request.dispose()
	})
})
