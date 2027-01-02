/*!
 * SPDX-FileCopyrightText: 2026 Nextcloud GmbH and Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

import { request as apiRequest, type APIRequestContext, type Page } from '@playwright/test'
import { test, expect } from '../support/fixtures'
import { createRandomUser, type TestUser } from '../support/api'
import { login } from '../support/login'

/**
 * An OCS call as the given user. Each user gets a request context of their own: a context keeps
 * the session cookie of its first call, which would otherwise win over the basic auth of the next.
 *
 * @param baseURL base URL of the instance
 * @param user the caller
 * @param method HTTP method
 * @param path path below /ocs/v2.php/apps/tables
 * @param data JSON body
 */
/**
 * Opens the more menu of the detail page, where the lock is taken and released.
 *
 * @param page the browser page
 */
async function openMore(page: Page) {
	await page.locator('[data-cy="detailPageMore"] button').first().click()
}

const userContexts = new Map<string, APIRequestContext>()

async function ocs(baseURL: string | undefined, user: TestUser, method: string, path: string, data?: unknown) {
	let context = userContexts.get(user.userId)
	if (!context) {
		context = await apiRequest.newContext({ baseURL })
		userContexts.set(user.userId, context)
	}
	const res = await context.fetch('/ocs/v2.php/apps/tables' + path, {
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
		// two browsers and two logins take longer than one
		test.setTimeout(150000)
		// API calls run outside the browsers, so no session cookie overrides the basic auth.
		const adminRequest = await apiRequest.newContext({ baseURL })
		const other = await createRandomUser(adminRequest)
		await adminRequest.dispose()
		const request = await apiRequest.newContext({ baseURL })

		const table = (await ocs(baseURL, owner, 'POST', '/api/2/tables', { title: 'Cases' })).body.ocs.data
		const column = (await ocs(baseURL, owner, 'POST', '/api/2/columns/text', { baseNodeId: table.id, baseNodeType: 'table', title: 'Status', subtype: 'line' })).body.ocs.data
		const row = (await ocs(baseURL, owner, 'POST', `/api/2/tables/${table.id}/rows`, { data: { [column.id]: 'new' } })).body.ocs.data
		await ocs(baseURL, owner, 'PUT', `/api/2/tables/${table.id}/rows/${row.id}`, { data: [{ columnId: column.id, value: 'in progress' }] })
		const context = (await ocs(baseURL, owner, 'POST', '/api/2/applications', { name: 'Case app', iconName: 'equalizer', nodes: [{ id: table.id, type: 0, permissions: 15 }] })).body.ocs.data
		const nodes = Object.values((await ocs(baseURL, owner, 'GET', `/api/2/applications/${context.id}`)).body.ocs.data.nodes) as { id: number }[]
		const detailPage = (await ocs(baseURL, owner, 'POST', `/api/2/applications/${context.id}/detail-pages`, { title: 'Case', nodeRelId: nodes[0].id })).body.ocs.data
		const share = await request.post('/index.php/apps/tables/api/1/shares', {
			headers: { Authorization: 'Basic ' + Buffer.from(`${owner.userId}:${owner.password}`).toString('base64') },
			data: { nodeId: context.id, nodeType: 'context', receiver: other.userId, receiverType: 'user', permissionRead: true, permissionCreate: true, permissionUpdate: true, permissionDelete: false, permissionManage: false },
		})
		expect(share.status()).toBe(200)
		const detailUrl = `/index.php/apps/tables/#/application/${context.id}/page/${detailPage.id}/row/${row.id}`

		// Browser A: the owner takes the lock by keyboard.
		await page.goto(detailUrl)
		await openMore(page)
		const lockButton = page.locator('[data-cy="detailRowLockButton"]')
		await lockButton.click()
		await expect(page.locator('[data-cy="detailRowLockedByMe"]')).toBeVisible()

		// Browser B: the other user sees who holds the lock and gets no lock button.
		const otherContext = await browser.newContext({ baseURL })
		const otherPage = await otherContext.newPage()
		await login(otherPage, other)
		await otherPage.goto(detailUrl)
		await expect(otherPage.locator('[data-cy="detailRowLockedByOther"]')).toContainText(`Locked by ${owner.userId}`)
		await openMore(otherPage)
		await expect(otherPage.locator('[data-cy="detailRowLockButton"]')).toHaveCount(0)
		await otherPage.keyboard.press('Escape')

		// A save by B is refused with the holder.
		const refused = await ocs(baseURL, other, 'PUT', `/api/2/tables/${table.id}/rows/${row.id}`, { data: [{ columnId: column.id, value: 'done' }] })
		expect(refused.status).toBe(423)
		expect(refused.body.ocs.data.lock.userId).toBe(owner.userId)

		// B reads the activity, newest first.
		await otherPage.locator('[data-cy="detailPageActivity"]').click()
		const entries = otherPage.locator('[data-cy="rowActivity"] .row-activity__entry')
		await expect(entries).toHaveCount(2)
		await expect(entries.first()).toContainText('changed the row')
		await expect(entries.first()).toContainText('in progress')

		// A releases the lock; B's header follows within one poll.
		await openMore(page)
		await page.locator('[data-cy="detailRowUnlockButton"]').click()
		await expect(otherPage.locator('[data-cy="detailRowLockedByOther"]')).toHaveCount(0, { timeout: 20000 })
		await openMore(otherPage)
		await expect(otherPage.locator('[data-cy="detailRowLockButton"]')).toBeVisible()
		await otherPage.keyboard.press('Escape')

		await otherContext.close()
		await request.dispose()
		await Promise.all([...userContexts.values()].map(context => context.dispose()))
		userContexts.clear()
	})

	test('editing takes the lock, readers get no button, a manager releases a lock', async ({ browser, baseURL, userPage: { page, user: owner } }) => {
		// two browsers and two logins take longer than one
		test.setTimeout(150000)
		// Users are created with the admin's session; the calls as the owner use a context without it.
		const adminRequest = await apiRequest.newContext({ baseURL })
		const reader = await createRandomUser(adminRequest)
		const editor = await createRandomUser(adminRequest)
		await adminRequest.dispose()
		const request = await apiRequest.newContext({ baseURL })

		const table = (await ocs(baseURL, owner, 'POST', '/api/2/tables', { title: 'Requests' })).body.ocs.data
		const column = (await ocs(baseURL, owner, 'POST', '/api/2/columns/text', { baseNodeId: table.id, baseNodeType: 'table', title: 'Subject', subtype: 'line' })).body.ocs.data
		const row = (await ocs(baseURL, owner, 'POST', `/api/2/tables/${table.id}/rows`, { data: { [column.id]: 'parking permit' } })).body.ocs.data
		// An application share carries the rights it is given, so each sharee gets the rights of the node:
		// the editor may change the row, the reader gets an application of their own that holds the table read-only.
		const basic = 'Basic ' + Buffer.from(`${owner.userId}:${owner.password}`).toString('base64')
		const application = async (name: string, permissions: number, receiver: string) => {
			const context = (await ocs(baseURL, owner, 'POST', '/api/2/applications', { name, iconName: 'equalizer', nodes: [{ id: table.id, type: 0, permissions }] })).body.ocs.data
			const nodes = Object.values((await ocs(baseURL, owner, 'GET', `/api/2/applications/${context.id}`)).body.ocs.data.nodes) as { id: number }[]
			const detailPage = (await ocs(baseURL, owner, 'POST', `/api/2/applications/${context.id}/detail-pages`, { title: 'Request', nodeRelId: nodes[0].id })).body.ocs.data
			await ocs(baseURL, owner, 'PATCH', `/api/2/applications/${context.id}/pages/${detailPage.id}`, { version: 0, widgets: [{ type: 'data', title: 'Request', gridX: 0, gridY: 0, gridWidth: 12, gridHeight: 5, source: { nodeRelId: nodes[0].id } }] })
			const share = await request.post('/index.php/apps/tables/api/1/shares', {
				headers: { Authorization: basic },
				data: { nodeId: context.id, nodeType: 'context', receiver, receiverType: 'user', permissionRead: true, permissionCreate: (permissions & 2) > 0, permissionUpdate: (permissions & 4) > 0, permissionDelete: (permissions & 8) > 0, permissionManage: false },
			})
			expect(share.status()).toBe(200)
			return `/index.php/apps/tables/#/application/${context.id}/page/${detailPage.id}/row/${row.id}`
		}
		const detailUrl = await application('Request app', 15, editor.userId)
		const readerUrl = await application('Request lookup', 1, reader.userId)
		const lockOf = async () => (await ocs(baseURL, owner, 'GET', `/api/2/tables/${table.id}/rows/${row.id}`)).body.ocs.data.lock ?? null

		// Opening the row for editing takes the lock; closing the editor releases it and stays on the page.
		await page.goto(detailUrl)
		await openMore(page)
		await expect(page.locator('[data-cy="detailRowLockButton"]')).toBeVisible()
		await page.keyboard.press('Escape')
		// The data widget on the detail page of its table shows the fields of the row, which change in place
		const value = page.locator('[data-cy="rowWidgetValue"]', { hasText: 'parking permit' })
		await value.click()
		await expect(page.locator('[data-cy="detailRowLockedByMe"]')).toBeVisible()
		expect((await lockOf())?.userId).toBe(owner.userId)
		await page.keyboard.press('Escape')
		await openMore(page)
		await expect(page.locator('[data-cy="detailRowLockButton"]')).toBeVisible()
		await page.keyboard.press('Escape')
		expect(await lockOf()).toBeNull()
		expect(page.url()).toContain(`/row/${row.id}`)

		// A lock taken with the button is not released by opening and closing the editor.
		await openMore(page)
		await page.locator('[data-cy="detailRowLockButton"]').click()
		await expect(page.locator('[data-cy="detailRowLockedByMe"]')).toBeVisible()
		await value.click()
		await page.keyboard.press('Escape')
		await expect(page.locator('[data-cy="detailRowLockedByMe"]')).toBeVisible()
		expect((await lockOf())?.userId).toBe(owner.userId)
		await openMore(page)
		await page.locator('[data-cy="detailRowUnlockButton"]').click()
		await openMore(page)
		await expect(page.locator('[data-cy="detailRowLockButton"]')).toBeVisible()
		await page.keyboard.press('Escape')

		// A reader sees the row but no button to take a lock.
		const readerContext = await browser.newContext({ baseURL })
		const readerPage = await readerContext.newPage()
		await login(readerPage, reader)
		await readerPage.goto(readerUrl)
		await expect(readerPage.locator('[data-cy="detailRowLock"]')).toBeAttached()
		await expect(readerPage.getByText('parking permit').first()).toBeVisible()
		await openMore(readerPage)
		await expect(readerPage.locator('[data-cy="detailRowLockButton"]')).toHaveCount(0)
		await readerPage.keyboard.press('Escape')
		const readerLock = await ocs(baseURL, reader, 'POST', `/api/2/tables/${table.id}/rows/${row.id}/lock`)
		expect(readerLock.status).toBe(403)

		// The owner manages the table and releases the editor's lock.
		const taken = await ocs(baseURL, editor, 'POST', `/api/2/tables/${table.id}/rows/${row.id}/lock`)
		expect(taken.status).toBe(200)
		await page.reload()
		await expect(page.locator('[data-cy="detailRowLockedByOther"]')).toContainText(`Locked by ${editor.userId}`)
		await openMore(page)
		const release = page.locator('[data-cy="detailRowBreakLockButton"]')
		await release.click()
		await openMore(page)
		await expect(page.locator('[data-cy="detailRowLockButton"]')).toBeVisible()
		await page.keyboard.press('Escape')
		expect(await lockOf()).toBeNull()

		// The editor, who does not manage the table, gets no release button for the owner's lock.
		await ocs(baseURL, owner, 'POST', `/api/2/tables/${table.id}/rows/${row.id}/lock`)
		const editorContext = await browser.newContext({ baseURL })
		const editorPage = await editorContext.newPage()
		await login(editorPage, editor)
		await editorPage.goto(detailUrl)
		await expect(editorPage.locator('[data-cy="detailRowLockedByOther"]')).toContainText(`Locked by ${owner.userId}`)
		await openMore(editorPage)
		await expect(editorPage.locator('[data-cy="detailRowBreakLockButton"]')).toHaveCount(0)
		await editorPage.keyboard.press('Escape')

		await readerContext.close()
		await editorContext.close()
		await request.dispose()
		await Promise.all([...userContexts.values()].map(context => context.dispose()))
		userContexts.clear()
	})

	test('the activity names related rows, and the row title stays readable at 360 px', async ({ baseURL, userPage: { page, user: owner } }) => {
		const clients = (await ocs(baseURL, owner, 'POST', '/api/2/tables', { title: 'Clients' })).body.ocs.data
		const clientName = (await ocs(baseURL, owner, 'POST', '/api/2/columns/text', { baseNodeId: clients.id, baseNodeType: 'table', title: 'Name', subtype: 'line' })).body.ocs.data
		const client = (await ocs(baseURL, owner, 'POST', `/api/2/tables/${clients.id}/rows`, { data: { [clientName.id]: 'Garden association' } })).body.ocs.data
		const cases = (await ocs(baseURL, owner, 'POST', '/api/2/tables', { title: 'Cases' })).body.ocs.data
		const subject = (await ocs(baseURL, owner, 'POST', '/api/2/columns/text', { baseNodeId: cases.id, baseNodeType: 'table', title: 'Subject', subtype: 'line' })).body.ocs.data
		const request = await apiRequest.newContext({ baseURL })
		const relation = await (await request.post('/index.php/apps/tables/api/1/columns', {
			headers: { Authorization: 'Basic ' + Buffer.from(`${owner.userId}:${owner.password}`).toString('base64') },
			data: { tableId: cases.id, title: 'Client', type: 'relation', mandatory: false, customSettings: { relationType: 'table', targetId: clients.id, labelColumn: clientName.id } },
		})).json()
		await request.dispose()
		const title = 'Request for a new playground at the end of the long street'
		const row = (await ocs(baseURL, owner, 'POST', `/api/2/tables/${cases.id}/rows`, { data: { [subject.id]: title, [relation.id]: client.id } })).body.ocs.data
		const context = (await ocs(baseURL, owner, 'POST', '/api/2/applications', { name: 'Case app', iconName: 'equalizer', nodes: [{ id: cases.id, type: 0, permissions: 15 }, { id: clients.id, type: 0, permissions: 15 }] })).body.ocs.data
		const nodes = Object.values((await ocs(baseURL, owner, 'GET', `/api/2/applications/${context.id}`)).body.ocs.data.nodes) as { id: number, node_id: number }[]
		const detailPage = (await ocs(baseURL, owner, 'POST', `/api/2/applications/${context.id}/detail-pages`, { title: 'Case', nodeRelId: nodes.find(node => node.node_id === cases.id)!.id })).body.ocs.data

		await page.setViewportSize({ width: 360, height: 740 })
		await page.goto(`/index.php/apps/tables/#/application/${context.id}/page/${detailPage.id}/row/${row.id}`)
		const rowTitle = page.locator('[data-cy="detailPageRowTitle"]')
		await expect(rowTitle).toBeVisible()
		// The title of the row keeps room for more than a few characters
		expect((await rowTitle.boundingBox())!.width).toBeGreaterThan(120)
		expect(await page.evaluate(() => document.documentElement.scrollWidth <= window.innerWidth)).toBe(true)

		await page.locator('[data-cy="detailPageActivity"]').click()
		const entry = page.locator('[data-cy="rowActivity"] .row-activity__entry').first()
		await expect(entry).toContainText('Garden association')

		await Promise.all([...userContexts.values()].map(context => context.dispose()))
		userContexts.clear()
	})
})
