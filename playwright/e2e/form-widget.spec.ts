/**
 * SPDX-FileCopyrightText: 2026 Nextcloud GmbH and Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

import { type APIRequestContext } from '@playwright/test'
import { test, expect } from '../support/fixtures'
import { createRandomUser, ocsRequest, type TestUser } from '../support/api'
import { login } from '../support/login'

const API = '/ocs/v2.php/apps/tables/api/2'

/**
 * An application with a table, a form page on it and a grid page that shows that form as a widget.
 */
async function createFormWidget(request: APIRequestContext, user: TestUser, nodePermissions = 15): Promise<{ contextId: number, gridPageId: number, formPageId: number, tableId: number }> {
	const table = await ocsRequest(request, user, { method: 'POST', url: '/index.php/apps/tables/api/1/tables', data: { title: 'calls' } })
	const tableId = (await table.json()).id
	const column = await ocsRequest(request, user, {
		method: 'POST',
		url: `/index.php/apps/tables/api/1/tables/${tableId}/columns`,
		data: { title: 'Caller', type: 'text', subtype: 'line', mandatory: true },
	})
	const callerId = (await column.json()).id
	const context = await ocsRequest(request, user, {
		method: 'POST',
		url: `${API}/contexts?format=json`,
		data: { name: 'front desk', iconName: 'equalizer', description: '', nodes: [{ id: tableId, type: 0, permissions: nodePermissions }] },
	})
	const { id: contextId, nodes } = (await context.json()).ocs.data
	const formPage = await ocsRequest(request, user, {
		method: 'POST',
		url: `${API}/contexts/${contextId}/form-pages?format=json`,
		data: {
			title: 'Log a call',
			nodeRelId: Object.values(nodes as Record<string, { id: number }>)[0].id,
			form: { steps: [{ title: null, columns: [callerId] }] },
		},
	})
	const formPageId = (await formPage.json()).ocs.data.id
	const gridPage = await ocsRequest(request, user, { method: 'POST', url: `${API}/contexts/${contextId}/pages?format=json`, data: { title: 'Desk' } })
	const { id: gridPageId, version } = (await gridPage.json()).ocs.data
	const saved = await ocsRequest(request, user, {
		method: 'PATCH',
		url: `${API}/contexts/${contextId}/pages/${gridPageId}?format=json`,
		data: {
			version,
			widgets: [{ type: 'form', title: 'Log a call', gridX: 0, gridY: 0, gridWidth: 6, gridHeight: 8, settings: { formPage: String(formPageId) } }],
		},
	})
	expect(saved.status()).toBe(200)
	return { contextId, gridPageId, formPageId, tableId }
}

test.describe('A form widget on a grid page', () => {
	for (const width of [1280, 360]) {
		test(`creates a row in the form's table at ${width} px`, async ({ userPage: { page, user } }) => {
			await page.setViewportSize({ width, height: 900 })
			const { contextId, gridPageId, tableId } = await createFormWidget(page.request, user)

			await page.goto(`/index.php/apps/tables/#/application/${contextId}/page/${gridPageId}`)
			const widget = page.locator('[data-cy="formWidget"]')
			await expect(widget.locator('[data-cy="Caller"] input')).toBeVisible({ timeout: 30000 })
			await expect(page.getByRole('heading', { name: 'Log a call' })).toHaveCount(1)

			await widget.locator('[data-cy="formPageSubmit"]').click()
			await expect(widget.getByText('"Caller" should not be empty')).toBeVisible()

			await widget.locator('[data-cy="Caller"] input').fill('Ada Lovelace')
			await widget.locator('[data-cy="formPageSubmit"]').click()
			await expect(widget.locator('[data-cy="formPageConfirmation"]')).toBeVisible()
			expect(await page.evaluate(() => document.documentElement.scrollWidth <= window.innerWidth)).toBe(true)

			const rows = await ocsRequest(page.request, user, { method: 'GET', url: `/index.php/apps/tables/api/1/tables/${tableId}/rows` })
			expect((await rows.json()).map((row: { data: { value: string }[] }) => row.data[0].value)).toEqual(['Ada Lovelace'])
		})
	}

	test('refuses a form page of another application', async ({ userPage: { page, user } }) => {
		const own = await createFormWidget(page.request, user)
		const other = await createFormWidget(page.request, user)
		const otherPage = await ocsRequest(page.request, user, { method: 'GET', url: `${API}/contexts/${other.contextId}?format=json` })
		const otherFormId = Object.values((await otherPage.json()).ocs.data.pages as Record<string, { id: number, page_type: string }>)
			.find(listed => listed.page_type === 'form')!.id
		const current = await ocsRequest(page.request, user, { method: 'GET', url: `${API}/contexts/${own.contextId}/pages/${own.gridPageId}?format=json` })
		await expect(ocsRequest(page.request, user, {
			method: 'PATCH',
			url: `${API}/contexts/${own.contextId}/pages/${own.gridPageId}?format=json`,
			data: {
				version: (await current.json()).ocs.data.version,
				widgets: [{ type: 'form', title: null, gridX: 0, gridY: 0, gridWidth: 6, gridHeight: 8, settings: { formPage: String(otherFormId) } }],
			},
		})).rejects.toThrow(/is not a form page of the application/)
	})

	test('a reader who may not add rows sees a notice instead of the form', async ({ userPage: { page, user }, browser, baseURL, request }) => {
		const sharee = await createRandomUser(request)
		const { contextId, gridPageId, formPageId } = await createFormWidget(page.request, user, 1)
		await ocsRequest(page.request, user, {
			method: 'POST',
			url: '/index.php/apps/tables/api/1/shares',
			data: { nodeId: contextId, nodeType: 'context', receiver: sharee.userId, receiverType: 'user', permissionRead: true, displayMode: 2 },
		})

		const shareeContext = await browser.newContext({ baseURL })
		const shareePage = await shareeContext.newPage()
		await login(shareePage, sharee)

		await shareePage.goto(`/index.php/apps/tables/#/application/${contextId}/page/${gridPageId}`)
		const widget = shareePage.locator('[data-cy="formWidget"]')
		await expect(widget.locator('[data-cy="formPageNoCreate"]')).toBeVisible({ timeout: 30000 })
		await expect(widget.locator('[data-cy="formPageSubmit"]')).toHaveCount(0)

		await shareePage.goto(`/index.php/apps/tables/#/application/${contextId}/page/${formPageId}`)
		await expect(shareePage.locator('[data-cy="formPageNoCreate"]')).toBeVisible({ timeout: 30000 })
		await expect(shareePage.locator('[data-cy="formPageSubmit"]')).toHaveCount(0)

		await shareeContext.close()
	})
})

test.describe('A quick log form on a detail page', () => {
	test('links each new row to the row the page is open on', async ({ userPage: { page, user } }) => {
		const request = page.request
		const projects = (await (await ocsRequest(request, user, { method: 'POST', url: '/index.php/apps/tables/api/1/tables', data: { title: 'projects' } })).json()).id
		const name = (await (await ocsRequest(request, user, { method: 'POST', url: `/index.php/apps/tables/api/1/tables/${projects}/columns`, data: { title: 'Name', type: 'text', subtype: 'line', mandatory: false } })).json()).id
		const calls = (await (await ocsRequest(request, user, { method: 'POST', url: '/index.php/apps/tables/api/1/tables', data: { title: 'calls' } })).json()).id
		const topic = (await (await ocsRequest(request, user, { method: 'POST', url: `/index.php/apps/tables/api/1/tables/${calls}/columns`, data: { title: 'Topic', type: 'text', subtype: 'line', mandatory: false } })).json()).id
		const link = (await (await ocsRequest(request, user, {
			method: 'POST',
			url: `/index.php/apps/tables/api/1/tables/${calls}/columns`,
			data: { title: 'Project', type: 'relation', mandatory: false, customSettings: { relationType: 'table', targetId: projects, labelColumn: name } },
		})).json()).id
		const row = (await (await ocsRequest(request, user, { method: 'POST', url: `${API}/tables/${projects}/rows?format=json`, data: { data: { [name]: 'Bridge' } } })).json()).ocs.data.id
		const context = await ocsRequest(request, user, {
			method: 'POST',
			url: `${API}/contexts?format=json`,
			data: { name: 'project desk', iconName: 'equalizer', description: '', nodes: [{ id: projects, type: 0, permissions: 31 }, { id: calls, type: 0, permissions: 31 }] },
		})
		const { id: contextId, nodes } = (await context.json()).ocs.data
		const relOf = (tableId: number) => (Object.values(nodes) as { id: number, nodeId: number }[]).find(node => node.nodeId === tableId)!.id
		const formPageId = (await (await ocsRequest(request, user, {
			method: 'POST',
			url: `${API}/contexts/${contextId}/form-pages?format=json`,
			data: { title: 'Log a call', nodeRelId: relOf(calls), form: { steps: [{ title: null, columns: [topic, link] }] } },
		})).json()).ocs.data.id
		const detail = (await (await ocsRequest(request, user, { method: 'POST', url: `${API}/contexts/${contextId}/detail-pages?format=json`, data: { title: 'Project', nodeRelId: relOf(projects) } })).json()).ocs.data
		const widget = (linkColumn: number) => ({ type: 'form', title: 'Log a call', gridX: 0, gridY: 0, gridWidth: 6, gridHeight: 8, settings: { formPage: String(formPageId), linkColumn: String(linkColumn) } })
		await expect(ocsRequest(request, user, { method: 'PATCH', url: `${API}/contexts/${contextId}/pages/${detail.id}?format=json`, data: { version: detail.version, widgets: [widget(topic)] } }))
			.rejects.toThrow('is not a relation column')
		const saved = await ocsRequest(request, user, { method: 'PATCH', url: `${API}/contexts/${contextId}/pages/${detail.id}?format=json`, data: { version: detail.version, widgets: [widget(link)] } })
		expect(saved.status()).toBe(200)

		await page.goto(`/index.php/apps/tables/#/application/${contextId}/page/${detail.id}/row/${row}`)
		const form = page.locator('[data-cy="formWidget"]')
		await expect(form.locator('[data-cy="Topic"] input')).toBeVisible({ timeout: 30000 })
		await expect(form.locator('[data-cy="Project"]')).toHaveCount(0)
		await form.locator('[data-cy="Topic"] input').fill('Kick-off call')
		await form.locator('[data-cy="formPageSubmit"]').click()
		await expect(form.locator('[data-cy="formPageConfirmation"]')).toBeVisible()

		const rows = await ocsRequest(request, user, { method: 'GET', url: `/index.php/apps/tables/api/1/tables/${calls}/rows` })
		const values = Object.fromEntries(((await rows.json())[0].data as { columnId: number, value: unknown }[]).map(cell => [cell.columnId, cell.value]))
		expect(values).toEqual({ [topic]: 'Kick-off call', [link]: row })
	})
})
