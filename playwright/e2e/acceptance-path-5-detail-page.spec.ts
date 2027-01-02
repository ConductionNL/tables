/*!
 * SPDX-FileCopyrightText: 2026 Nextcloud GmbH and Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

import { request as apiRequest, type APIRequestContext, type Page } from '@playwright/test'
import { test, expect } from '../support/fixtures'
import { basicAuth, createRandomUser, uploadFile, type TestUser } from '../support/api'
import { login } from '../support/login'
import { expectNoSidewaysScroll, expectSidewaysCheckCanFail } from '../support/layout'

// Acceptance path 5: one walk over a detail page. The open row shows its files, its audit
// trail and the rows that relate to it, and two users see the same lock.

const userContexts = new Map<string, APIRequestContext>()

// The lock actions sit in the More actions menu of the detail page header
// LOCK_POLL_MS of src/modules/detail/DetailRowLock.vue: how often an open detail page reads the lock
const LOCK_POLL_MS = 15000

async function openMore(page: Page) {
	await page.locator('[data-cy="detailPageMore"] button').first().click()
}

// Each user calls through a request context of their own, so no session cookie of another
// user wins over the basic auth.
async function ocs(baseURL: string | undefined, user: TestUser, method: string, path: string, data?: unknown, api = '/ocs/v2.php/apps/tables') {
	let context = userContexts.get(user.userId)
	if (!context) {
		context = await apiRequest.newContext({ baseURL })
		userContexts.set(user.userId, context)
	}
	const res = await context.fetch(api + path, {
		method,
		headers: {
			'OCS-APIRequest': 'true',
			Accept: 'application/json',
			Authorization: basicAuth(user),
		},
		data,
	})
	const body = await res.json().catch(() => null)
	return { status: res.status(), data: body?.ocs ? body.ocs.data : body }
}

// A call that prepares a test: the test fails on its status, where it happens
async function setup(baseURL: string | undefined, user: TestUser, method: string, path: string, data?: unknown, api?: string) {
	const res = await ocs(baseURL, user, method, path, data, api)
	expect(res.status, `${method} ${path}`).toBeLessThan(300)
	return res.data
}

test.afterAll(async () => {
	for (const context of userContexts.values()) {
		await context.dispose()
	}
	userContexts.clear()
})

test.describe('Acceptance path 5: a detail page with files, audit trail, relations and a lock', () => {
	test('the open row shows its files, activity and related rows, and two users see the lock', async ({ browser, baseURL, userPage: { page, user: owner } }) => {
		test.setTimeout(180000)
		const adminRequest = await apiRequest.newContext({ baseURL })
		const other = await createRandomUser(adminRequest)
		await adminRequest.dispose()
		const call = (method: string, path: string, data?: unknown) => setup(baseURL, owner, method, '/api/2' + path, data)

		const fileId = await uploadFile(page.request, owner, `permit-${Date.now()}.txt`, 'text/plain', 'the signed permit')
		const cases = await call('POST', '/tables', { title: 'Cases' })
		const subject = await call('POST', '/columns/text', { baseNodeId: cases.id, baseNodeType: 'table', title: 'Subject', subtype: 'line' })
		const permit = await call('POST', '/columns/file', { baseNodeId: cases.id, baseNodeType: 'table', title: 'Permit' })
		const row = await call('POST', `/tables/${cases.id}/rows`, { data: { [subject.id]: 'Parking permit', [permit.id]: fileId } })
		await call('PUT', `/tables/${cases.id}/rows/${row.id}`, { data: [{ columnId: subject.id, value: 'Parking permit, approved' }] })

		const notes = await call('POST', '/tables', { title: 'Notes' })
		const text = await call('POST', '/columns/text', { baseNodeId: notes.id, baseNodeType: 'table', title: 'Note', subtype: 'line' })
		const relation = await setup(baseURL, owner, 'POST', '/columns', {
			tableId: notes.id,
			title: 'Case',
			type: 'relation',
			mandatory: false,
			customSettings: { relationType: 'table', targetId: cases.id, labelColumn: subject.id },
		}, '/index.php/apps/tables/api/1')
		await call('POST', `/tables/${notes.id}/rows`, { data: { [text.id]: 'Called the applicant', [relation.id]: row.id } })

		const context = await call('POST', '/contexts', { name: 'Permits', iconName: 'equalizer', nodes: [{ id: cases.id, type: 0, permissions: 15 }, { id: notes.id, type: 0, permissions: 15 }] })
		const nodes = Object.values((await call('GET', `/contexts/${context.id}`)).nodes) as { id: number, node_id: number }[]
		const detailPage = await call('POST', `/applications/${context.id}/detail-pages`, { title: 'Case', nodeRelId: nodes.find(node => node.node_id === cases.id)!.id })
		await setup(baseURL, owner, 'POST', '/shares', {
			nodeId: context.id,
			nodeType: 'context',
			receiver: other.userId,
			receiverType: 'user',
			permissionRead: true,
			permissionCreate: true,
			permissionUpdate: true,
			permissionDelete: false,
			permissionManage: false,
		}, '/index.php/apps/tables/api/1')
		const detailUrl = `/index.php/apps/tables/#/application/${context.id}/page/${detailPage.id}/row/${row.id}`

		// The owner opens the row and its sidebar: files, activity and related rows
		await page.goto(detailUrl)
		await page.locator('[data-cy="detailPageActivity"]').click()
		const sidebar = page.locator('[data-cy="detailRowSidebar"]')
		const entries = sidebar.locator('[data-cy="rowActivity"] .row-activity__entry')
		await expect(entries).toHaveCount(2)
		await expect(entries.first()).toContainText('Parking permit, approved')

		await sidebar.getByRole('tab', { name: 'Files' }).click()
		const files = sidebar.locator('[data-cy="rowFiles"] a')
		await expect(files).toHaveCount(1)
		await expect(files).toContainText('permit-')
		await expect(files).toContainText('Permit')
		await expect(files).toHaveAttribute('href', new RegExp(`/f/${fileId}$`))

		await sidebar.getByRole('tab', { name: 'Related rows' }).click()
		await expect(sidebar.locator('[data-cy="rowRelation"]')).toHaveText(['Called the applicant'])

		// The owner takes the lock; the other user sees who holds it and cannot save
		await openMore(page)
		await page.locator('[data-cy="detailRowLockButton"]').click()
		await expect(page.locator('[data-cy="detailRowLockedByMe"]')).toBeVisible()

		const otherContext = await browser.newContext({ baseURL })
		const otherPage = await otherContext.newPage()
		await login(otherPage, other)
		await otherPage.goto(detailUrl)
		await expect(otherPage.locator('[data-cy="detailRowLockedByOther"]')).toContainText(`Locked by ${owner.userId}`)
		// The menu is open, and it offers none of the lock actions
		await openMore(otherPage)
		await expect(otherPage.locator('[data-cy="detailPageCopyLink"]')).toBeVisible()
		for (const action of ['detailRowLockButton', 'detailRowUnlockButton', 'detailRowBreakLockButton']) {
			await expect(otherPage.locator(`[data-cy="${action}"]`), action).toHaveCount(0)
		}
		await otherPage.keyboard.press('Escape')
		const refused = await ocs(baseURL, other, 'PUT', `/api/2/tables/${cases.id}/rows/${row.id}`, { data: [{ columnId: subject.id, value: 'Withdrawn' }] })
		expect(refused.status).toBe(423)

		// The other user reads the same activity; the file is the owner's own, so it shows as No access
		await otherPage.locator('[data-cy="detailPageActivity"]').click()
		const otherSidebar = otherPage.locator('[data-cy="detailRowSidebar"]')
		await expect(otherSidebar.locator('[data-cy="rowActivity"] .row-activity__entry')).toHaveCount(2)
		await otherSidebar.getByRole('tab', { name: 'Files' }).click()
		await expect(otherSidebar.locator('[data-cy="rowFileNoAccess"]')).toContainText('Permit')
		await expect(otherSidebar.locator('[data-cy="rowFiles"] a')).toHaveCount(0)

		// Releasing the lock reaches the other user with the next poll; the wait covers two
		await openMore(page)
		await page.locator('[data-cy="detailRowUnlockButton"]').click()
		await expect(otherPage.locator('[data-cy="detailRowLockedByOther"]')).toHaveCount(0, { timeout: 2 * LOCK_POLL_MS + 5000 })
		await otherContext.close()
	})

	test('the files tab says so when the row holds no file', async ({ baseURL, userPage: { page, user } }) => {
		const call = (method: string, path: string, data?: unknown) => setup(baseURL, user, method, '/api/2' + path, data)
		const table = await call('POST', '/tables', { title: 'Requests' })
		const title = await call('POST', '/columns/text', { baseNodeId: table.id, baseNodeType: 'table', title: 'Title', subtype: 'line' })
		await call('POST', '/columns/file', { baseNodeId: table.id, baseNodeType: 'table', title: 'Attachment' })
		const row = await call('POST', `/tables/${table.id}/rows`, { data: { [title.id]: 'No attachment' } })
		const context = await call('POST', '/contexts', { name: 'Requests app', iconName: 'equalizer', nodes: [{ id: table.id, type: 0, permissions: 15 }] })
		const nodes = Object.values((await call('GET', `/contexts/${context.id}`)).nodes) as { id: number }[]
		const detailPage = await call('POST', `/applications/${context.id}/detail-pages`, { title: 'Request', nodeRelId: nodes[0].id })

		await page.goto(`/index.php/apps/tables/#/application/${context.id}/page/${detailPage.id}/row/${row.id}`)
		await page.locator('[data-cy="detailPageActivity"]').click()
		const sidebar = page.locator('[data-cy="detailRowSidebar"]')
		await expect(sidebar.locator('[data-cy="rowActivity"]')).toBeVisible()
		// The tab shows for a table with a file column, and names that this row has none
		await sidebar.getByRole('tab', { name: 'Files' }).click()
		await expect(sidebar.locator('[data-cy="rowFiles"]')).toHaveText('No files')
		await expect(sidebar.locator('[data-cy="rowFile"]')).toHaveCount(0)
	})

	test('a reader may not take or release the lock or change the row, and nothing changes', async ({ baseURL, request, userPage: { user: owner } }) => {
		const reader = await createRandomUser(request)
		const call = (method: string, path: string, data?: unknown) => setup(baseURL, owner, method, '/api/2' + path, data)
		const table = await call('POST', '/tables', { title: 'Locked cases' })
		const subject = await call('POST', '/columns/text', { baseNodeId: table.id, baseNodeType: 'table', title: 'Subject', subtype: 'line' })
		const row = await call('POST', `/tables/${table.id}/rows`, { data: { [subject.id]: 'Kept as it is' } })
		const context = await call('POST', '/contexts', { name: 'Locks', iconName: 'equalizer', nodes: [{ id: table.id, type: 0, permissions: 15 }] })
		await setup(baseURL, owner, 'POST', '/shares', {
			nodeId: context.id,
			nodeType: 'context',
			receiver: reader.userId,
			receiverType: 'user',
			permissionRead: true,
			permissionCreate: false,
			permissionUpdate: false,
			permissionDelete: false,
			permissionManage: false,
		}, '/index.php/apps/tables/api/1')

		const rowPath = `/api/2/tables/${table.id}/rows/${row.id}`
		expect((await ocs(baseURL, reader, 'GET', rowPath)).status, 'the reader reads the row').toBe(200)
		expect((await ocs(baseURL, reader, 'POST', rowPath + '/lock')).status, 'take the lock as a reader').toBe(403)
		expect((await ocs(baseURL, reader, 'PUT', rowPath, { data: [{ columnId: subject.id, value: 'Changed by a reader' }] })).status, 'change the row as a reader').toBe(403)
		expect((await call('GET', `/tables/${table.id}/rows/${row.id}`)).lock ?? null, 'the reader took no lock').toBeNull()

		// With the owner holding the lock, the reader may not release it either
		await call('POST', `/tables/${table.id}/rows/${row.id}/lock`)
		expect((await ocs(baseURL, reader, 'DELETE', rowPath + '/lock')).status, 'release the lock as a reader').toBe(403)

		const after = await call('GET', `/tables/${table.id}/rows/${row.id}`)
		expect(after.lock?.userId, 'the owner still holds the lock').toBe(owner.userId)
		expect(JSON.stringify(after.data)).toContain('Kept as it is')
		expect(JSON.stringify(after.data)).not.toContain('Changed by a reader')
	})

	test('at 360 px the detail page and its sidebar fit, with nothing scrolling sideways', async ({ browser, baseURL, userPage: { user } }) => {
		const call = (method: string, path: string, data?: unknown) => setup(baseURL, user, method, '/api/2' + path, data)
		const table = await call('POST', '/tables', { title: 'Narrow cases' })
		const subject = await call('POST', '/columns/text', { baseNodeId: table.id, baseNodeType: 'table', title: 'Subject', subtype: 'line' })
		const row = await call('POST', `/tables/${table.id}/rows`, { data: { [subject.id]: 'A case on a phone' } })
		const context = await call('POST', '/contexts', { name: 'Narrow permits', iconName: 'equalizer', nodes: [{ id: table.id, type: 0, permissions: 15 }] })
		const nodes = Object.values((await call('GET', `/contexts/${context.id}`)).nodes) as { id: number }[]
		const detailPage = await call('POST', `/applications/${context.id}/detail-pages`, { title: 'Case', nodeRelId: nodes[0].id })

		const narrowContext = await browser.newContext({ baseURL, viewport: { width: 360, height: 800 } })
		const narrow = await narrowContext.newPage()
		await login(narrow, user)
		await narrow.goto(`/index.php/apps/tables/#/application/${context.id}/page/${detailPage.id}/row/${row.id}`)
		const header = narrow.locator('[data-cy="detailPageHeader"]')
		await expect(header.locator('[data-cy="detailPageRowTitle"]')).toHaveText('A case on a phone', { timeout: 30000 })
		await expectNoSidewaysScroll(narrow)
		await expectSidewaysCheckCanFail(narrow)
		const headerBox = (await header.boundingBox())!
		expect(headerBox.x).toBeGreaterThanOrEqual(0)
		expect(headerBox.x + headerBox.width, 'the header is cut off').toBeLessThanOrEqual(361)
		await narrowContext.close()
	})

	test('at 360 px the row sidebar of a detail page fits the screen', async ({ browser, baseURL, userPage: { user } }) => {
		// Known defect: at 360 px the row sidebar opens 486 px wide beside the page and is cut off.
		// This test turns red as an unexpected pass once the sidebar fits; then remove this line.
		test.fail(true, 'the row sidebar is cut off at 360 px')
		const call = (method: string, path: string, data?: unknown) => setup(baseURL, user, method, '/api/2' + path, data)
		const table = await call('POST', '/tables', { title: 'Narrow sidebar cases' })
		const subject = await call('POST', '/columns/text', { baseNodeId: table.id, baseNodeType: 'table', title: 'Subject', subtype: 'line' })
		const row = await call('POST', `/tables/${table.id}/rows`, { data: { [subject.id]: 'A case on a phone' } })
		const context = await call('POST', '/contexts', { name: 'Narrow sidebar', iconName: 'equalizer', nodes: [{ id: table.id, type: 0, permissions: 15 }] })
		const nodes = Object.values((await call('GET', `/contexts/${context.id}`)).nodes) as { id: number }[]
		const detailPage = await call('POST', `/applications/${context.id}/detail-pages`, { title: 'Case', nodeRelId: nodes[0].id })

		const narrowContext = await browser.newContext({ baseURL, viewport: { width: 360, height: 800 } })
		const narrow = await narrowContext.newPage()
		await login(narrow, user)
		await narrow.goto(`/index.php/apps/tables/#/application/${context.id}/page/${detailPage.id}/row/${row.id}`)
		await expect(narrow.locator('[data-cy="detailPageRowTitle"]')).toHaveText('A case on a phone', { timeout: 30000 })
		await narrow.locator('[data-cy="detailPageActivity"]').click()
		const sidebar = narrow.locator('[data-cy="detailRowSidebar"]')
		await expect(sidebar.locator('[data-cy="rowActivity"]')).toBeVisible()
		const sidebarBox = (await sidebar.boundingBox())!
		expect(sidebarBox.x).toBeGreaterThanOrEqual(0)
		expect(sidebarBox.x + sidebarBox.width, 'the sidebar is cut off').toBeLessThanOrEqual(361)
		await expectNoSidewaysScroll(narrow)
		await narrowContext.close()
	})
})
