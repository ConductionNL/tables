/*!
 * SPDX-FileCopyrightText: 2026 Nextcloud GmbH and Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

import { request as apiRequest, type APIRequestContext, type Page } from '@playwright/test'
import { test, expect } from '../support/fixtures'
import { createRandomUser, uploadFile, type TestUser } from '../support/api'
import { login } from '../support/login'

// Acceptance path 5: one walk over a detail page. The open row shows its files, its audit
// trail and the rows that relate to it, and two users see the same lock.

const userContexts = new Map<string, APIRequestContext>()

// The lock actions sit in the More actions menu of the detail page header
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
			Authorization: 'Basic ' + Buffer.from(`${user.userId}:${user.password}`).toString('base64'),
		},
		data,
	})
	const body = await res.json().catch(() => null)
	return { status: res.status(), data: body?.ocs ? body.ocs.data : body }
}

test.describe('Acceptance path 5: a detail page with files, audit trail, relations and a lock', () => {
	test('the open row shows its files, activity and related rows, and two users see the lock', async ({ browser, baseURL, userPage: { page, user: owner } }) => {
		const adminRequest = await apiRequest.newContext({ baseURL })
		const other = await createRandomUser(adminRequest)
		await adminRequest.dispose()
		const call = (method: string, path: string, data?: unknown) => ocs(baseURL, owner, method, '/api/2' + path, data).then(res => res.data)

		const fileId = await uploadFile(page.request, owner, `permit-${Date.now()}.txt`, 'text/plain', 'the signed permit')
		const cases = await call('POST', '/tables', { title: 'Cases' })
		const subject = await call('POST', '/columns/text', { baseNodeId: cases.id, baseNodeType: 'table', title: 'Subject', subtype: 'line' })
		const permit = await call('POST', '/columns/file', { baseNodeId: cases.id, baseNodeType: 'table', title: 'Permit' })
		const row = await call('POST', `/tables/${cases.id}/rows`, { data: { [subject.id]: 'Parking permit', [permit.id]: fileId } })
		await call('PUT', `/tables/${cases.id}/rows/${row.id}`, { data: [{ columnId: subject.id, value: 'Parking permit, approved' }] })

		const notes = await call('POST', '/tables', { title: 'Notes' })
		const text = await call('POST', '/columns/text', { baseNodeId: notes.id, baseNodeType: 'table', title: 'Note', subtype: 'line' })
		const relation = (await ocs(baseURL, owner, 'POST', '/columns', {
			tableId: notes.id,
			title: 'Case',
			type: 'relation',
			mandatory: false,
			customSettings: { relationType: 'table', targetId: cases.id, labelColumn: subject.id },
		}, '/index.php/apps/tables/api/1')).data
		await call('POST', `/tables/${notes.id}/rows`, { data: { [text.id]: 'Called the applicant', [relation.id]: row.id } })

		const context = await call('POST', '/contexts', { name: 'Permits', iconName: 'equalizer', nodes: [{ id: cases.id, type: 0, permissions: 15 }, { id: notes.id, type: 0, permissions: 15 }] })
		const nodes = Object.values((await call('GET', `/contexts/${context.id}`)).nodes) as { id: number, node_id: number }[]
		const detailPage = await call('POST', `/contexts/${context.id}/detail-pages`, { title: 'Case', nodeRelId: nodes.find(node => node.node_id === cases.id)!.id })
		const share = await ocs(baseURL, owner, 'POST', '/shares', {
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
		expect(share.status).toBe(200)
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
		await openMore(otherPage)
		await expect(otherPage.locator('[data-cy="detailRowLockButton"]')).toHaveCount(0)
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

		// Releasing the lock reaches the other user within one poll
		await openMore(page)
		await page.locator('[data-cy="detailRowUnlockButton"]').click()
		await expect(otherPage.locator('[data-cy="detailRowLockedByOther"]')).toHaveCount(0, { timeout: 20000 })
		await otherContext.close()
	})

	test('the files tab says so when the row holds no file', async ({ baseURL, userPage: { page, user } }) => {
		const call = (method: string, path: string, data?: unknown) => ocs(baseURL, user, method, '/api/2' + path, data).then(res => res.data)
		const table = await call('POST', '/tables', { title: 'Requests' })
		const title = await call('POST', '/columns/text', { baseNodeId: table.id, baseNodeType: 'table', title: 'Title', subtype: 'line' })
		await call('POST', '/columns/file', { baseNodeId: table.id, baseNodeType: 'table', title: 'Attachment' })
		const row = await call('POST', `/tables/${table.id}/rows`, { data: { [title.id]: 'No attachment' } })
		const context = await call('POST', '/contexts', { name: 'Requests app', iconName: 'equalizer', nodes: [{ id: table.id, type: 0, permissions: 15 }] })
		const nodes = Object.values((await call('GET', `/contexts/${context.id}`)).nodes) as { id: number }[]
		const detailPage = await call('POST', `/contexts/${context.id}/detail-pages`, { title: 'Request', nodeRelId: nodes[0].id })

		await page.goto(`/index.php/apps/tables/#/application/${context.id}/page/${detailPage.id}/row/${row.id}`)
		await page.locator('[data-cy="detailPageActivity"]').click()
		const sidebar = page.locator('[data-cy="detailRowSidebar"]')
		await expect(sidebar.locator('[data-cy="rowActivity"]')).toBeVisible()
		// The tab shows for a table with a file column, and names that this row has none
		await sidebar.getByRole('tab', { name: 'Files' }).click()
		await expect(sidebar.locator('[data-cy="rowFiles"]')).toHaveText('No files')
		await expect(sidebar.locator('[data-cy="rowFile"]')).toHaveCount(0)
	})
})
