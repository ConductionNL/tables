/*!
 * SPDX-FileCopyrightText: 2027 Nextcloud GmbH and Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

import { request as apiRequest, type APIRequestContext } from '@playwright/test'
import { test, expect } from '../support/fixtures'
import { createRandomUser, type TestUser } from '../support/api'
import { login } from '../support/login'

const userContexts = new Map<string, APIRequestContext>()

// Each user calls through a request context of their own, so no session cookie of another
// user wins over the basic auth
async function ocs(baseURL: string | undefined, user: TestUser, method: string, path: string, data?: unknown, api = '/ocs/v2.php/apps/tables/api/2') {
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

test.afterAll(async () => {
	for (const context of userContexts.values()) {
		await context.dispose()
	}
	userContexts.clear()
})

test.describe('Stages widget', () => {
	test('moves the row of a detail page to the next stage, and a reader can only look', async ({ browser, baseURL, userPage: { page, user: owner } }) => {
		const adminRequest = await apiRequest.newContext({ baseURL })
		const reader = await createRandomUser(adminRequest)
		await adminRequest.dispose()
		const call = async (method: string, path: string, data?: unknown) => {
			const res = await ocs(baseURL, owner, method, path, data)
			expect(res.status, `${method} ${path}`).toBeLessThan(300)
			return res.data
		}

		const cases = await call('POST', '/tables', { title: 'Cases' })
		const subject = await call('POST', '/columns/text', { baseNodeId: cases.id, baseNodeType: 'table', title: 'Subject', subtype: 'line' })
		const stage = await call('POST', '/columns/selection', {
			baseNodeId: cases.id,
			baseNodeType: 'table',
			title: 'Stage',
			selectionOptions: JSON.stringify([{ id: 1, label: 'Received' }, { id: 2, label: 'Checked' }, { id: 3, label: 'Decided' }]),
		})
		const row = await call('POST', `/tables/${cases.id}/rows`, { data: { [subject.id]: 'Parking permit', [stage.id]: 1 } })
		const context = await call('POST', '/contexts', { name: 'Permits', iconName: 'equalizer', nodes: [{ id: cases.id, type: 0, permissions: 15 }] })
		const nodeRelId = (Object.values((await call('GET', `/contexts/${context.id}`)).nodes) as { id: number }[])[0].id
		const detailPage = await call('POST', `/applications/${context.id}/detail-pages`, { title: 'Case', nodeRelId })
		await call('PATCH', `/contexts/${context.id}/pages/${detailPage.id}`, {
			version: 0,
			widgets: [{ type: 'stages', title: 'Progress', gridX: 0, gridY: 0, gridWidth: 12, gridHeight: 2, source: { nodeRelId }, settings: { column: stage.id } }],
		})
		const share = await ocs(baseURL, owner, 'POST', '/shares', {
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
		expect(share.status).toBeLessThan(300)
		const detailUrl = `/index.php/apps/tables/#/application/${context.id}/page/${detailPage.id}/row/${row.id}`

		// The owner moves the row from Received to Checked
		await page.goto(detailUrl)
		const steps = page.locator('[data-cy="stagesWidgetSteps"]')
		await expect(steps.locator('[aria-current="step"]')).toHaveText('Received', { timeout: 30000 })
		await steps.getByRole('button', { name: 'Move this row to Checked' }).click()
		await expect(steps.locator('[aria-current="step"]')).toHaveText('Checked')
		const stored = await call('GET', `/tables/${cases.id}/rows/${row.id}`)
		expect(JSON.stringify(stored)).toContain(`"columnId":${stage.id},"value":2`)

		// The reader sees the stage without buttons, and the server refuses the move
		const readerContext = await browser.newContext({ baseURL })
		const readerPage = await readerContext.newPage()
		await login(readerPage, reader)
		await readerPage.goto(detailUrl)
		const readerSteps = readerPage.locator('[data-cy="stagesWidgetSteps"]')
		await expect(readerSteps.locator('[aria-current="step"]')).toHaveText('Checked', { timeout: 30000 })
		await expect(readerSteps.getByRole('button')).toHaveCount(0)
		const refused = await ocs(baseURL, reader, 'PUT', `/tables/${cases.id}/rows/${row.id}`, { data: [{ columnId: stage.id, value: 3 }] })
		expect(refused.status).toBe(403)
		expect(JSON.stringify(await call('GET', `/tables/${cases.id}/rows/${row.id}`))).toContain(`"columnId":${stage.id},"value":2`)
		await readerContext.close()
	})
})
