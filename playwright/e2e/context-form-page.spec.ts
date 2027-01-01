/**
 * SPDX-FileCopyrightText: 2026 Nextcloud GmbH and Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

import { request as apiRequest, type APIRequestContext } from '@playwright/test'
import { test, expect } from '../support/fixtures'
import { createRandomUser, ocsRequest, type TestUser } from '../support/api'
import { login } from '../support/login'

const API = '/ocs/v2.php/apps/tables/api/2'

async function createColumn(request: APIRequestContext, user: TestUser, tableId: number, title: string, subtype: string, mandatory: boolean): Promise<number> {
	const res = await ocsRequest(request, user, {
		method: 'POST',
		url: `/index.php/apps/tables/api/1/tables/${tableId}/columns`,
		data: { title, type: 'text', subtype, mandatory },
	})
	return (await res.json()).id
}

async function createTwoStepForm(request: APIRequestContext, user: TestUser): Promise<{ contextId: number, pageId: number, tableId: number }> {
	const table = await ocsRequest(request, user, { method: 'POST', url: '/index.php/apps/tables/api/1/tables', data: { title: 'form requests' } })
	const tableId = (await table.json()).id
	const name = await createColumn(request, user, tableId, 'Name', 'line', true)
	const email = await createColumn(request, user, tableId, 'Email', 'line', false)
	const reason = await createColumn(request, user, tableId, 'Reason', 'line', true)
	const context = await ocsRequest(request, user, {
		method: 'POST',
		url: `${API}/contexts?format=json`,
		data: { name: 'form intake', iconName: 'equalizer', description: '', nodes: [{ id: tableId, type: 0, permissions: 15 }] },
	})
	const { id: contextId, nodes } = (await context.json()).ocs.data
	const created = await ocsRequest(request, user, {
		method: 'POST',
		url: `${API}/contexts/${contextId}/form-pages?format=json`,
		data: {
			title: 'Request access',
			nodeRelId: nodes[0].id,
			form: {
				steps: [{ title: 'About you', columns: [name, email] }, { title: 'Your request', columns: [reason] }],
				confirmation: 'Thanks, we got your request.',
			},
		},
	})
	return { contextId, pageId: (await created.json()).ocs.data.id, tableId }
}

test.describe('Form pages of an application', () => {
	test('A two-step form checks each step, keeps input on Back and creates one row', async ({ userPage: { page, user } }) => {
		const { contextId, pageId, tableId } = await createTwoStepForm(page.request, user)

		await page.goto(`/index.php/apps/tables/#/application/${contextId}/page/${pageId}`)
		const form = page.locator('[data-cy="formPage"] form')
		await expect(form).toBeVisible({ timeout: 30000 })

		await expect(page.locator('[data-cy="formPageStepper"]')).toContainText('About you')
		await page.locator('[data-cy="formPageNext"]').click()
		await expect(page.locator('[data-cy="formPageErrorSummary"]')).toHaveText(/1 field needs attention/)
		await expect(page.getByText('"Name" should not be empty')).toBeVisible()
		await expect(page.locator('[data-cy="Name"] input')).toBeFocused()

		await page.keyboard.type('Ada Lovelace')
		await page.locator('[data-cy="Email"] input').fill('ada@example.org')
		await page.keyboard.press('Enter')
		await expect(page.getByRole('heading', { name: 'Your request' })).toBeVisible()

		await page.locator('[data-cy="formPageBack"]').click()
		await expect(page.locator('[data-cy="Name"] input')).toHaveValue('Ada Lovelace')
		await page.locator('[data-cy="formPageNext"]').click()

		await page.locator('[data-cy="Reason"] input').fill('Archive access')
		await page.locator('[data-cy="formPageSubmit"]').click()
		await expect(page.locator('[data-cy="formPageConfirmation"]')).toHaveText(/Thanks, we got your request\./)
		await expect(page.locator('[data-cy="formPageOpen"]')).toBeVisible()
		await page.locator('[data-cy="formPageCreateAnother"]').click()
		await expect(page.locator('[data-cy="Name"] input')).toHaveValue('')

		const rows = await ocsRequest(page.request, user, { method: 'GET', url: `/index.php/apps/tables/api/1/tables/${tableId}/rows` })
		expect(await rows.json()).toHaveLength(1)
	})

	test('A form page is built from the page dialog', async ({ userPage: { page, user } }) => {
		test.setTimeout(120000)
		const { contextId, tableId } = await createTwoStepForm(page.request, user)

		await page.goto(`/index.php/apps/tables/#/application/${contextId}`)
		await expect(page.locator('[data-cy="contextPageBar"]')).toBeVisible({ timeout: 30000 })
		await page.locator('[data-cy="contextPageAdd"]').click()
		const dialog = page.locator('[data-cy="contextPageForm"]')
		await dialog.locator('[data-cy="contextPageTypeForm"]').click()
		await dialog.locator('[data-cy="contextPageTable"] input').click()
		await page.getByRole('listbox').getByRole('option').first().click()
		await expect(dialog.locator('[data-cy="contextPageSubmit"]')).toBeDisabled()

		await dialog.locator('[data-cy="formStep0"] .vs__search').click()
		await page.getByRole('listbox').getByRole('option').filter({ hasText: /Reason/ }).click()
		await page.keyboard.press('Escape')
		await expect(dialog.locator('[data-cy="formMissingMandatory"]')).toContainText('Name')
		await expect(dialog.locator('[data-cy="contextPageSubmit"]')).toBeDisabled()
		await dialog.locator('[data-cy="formStep0"] .vs__search').click()
		await page.getByRole('listbox').getByRole('option').filter({ hasText: /Name/ }).click()
		await page.keyboard.press('Escape')
		await expect(dialog.locator('[data-cy="formMissingMandatory"]')).toHaveCount(0)
		const order = dialog.locator('[data-cy="formStepOrder0"] li')
		await expect(order).toHaveText([/Reason/, /Name/])
		await dialog.getByRole('button', { name: 'Move Name up' }).click()
		await expect(order).toHaveText([/Name/, /Reason/])
		await dialog.getByRole('textbox', { name: 'Title', exact: true }).fill('Quick request')
		await dialog.locator('[data-cy="contextPageSubmit"]').click()

		await expect(page).toHaveURL(/\/application\/\d+\/page\/\d+$/)
		await expect(page.locator('[data-cy="Reason"] input')).toBeVisible()
		const nameTop = (await page.locator('[data-cy="Name"]').boundingBox())?.y ?? 0
		const reasonTop = (await page.locator('[data-cy="Reason"]').boundingBox())?.y ?? 0
		expect(nameTop).toBeLessThan(reasonTop)
		await page.locator('[data-cy="Reason"] input').fill('Printer')
		await page.locator('[data-cy="Name"] input').fill('Grace')
		await page.locator('[data-cy="formPageSubmit"]').click()
		await expect(page.locator('[data-cy="formPageConfirmation"]')).toBeVisible()

		const rows = await ocsRequest(page.request, user, { method: 'GET', url: `/index.php/apps/tables/api/1/tables/${tableId}/rows` })
		expect(await rows.json()).toHaveLength(1)
	})
})

async function createAmountForm(request: APIRequestContext, user: TestUser, name: string, permissions: number) {
	const tableId = (await (await ocsRequest(request, user, { method: 'POST', url: '/index.php/apps/tables/api/1/tables', data: { title: name } })).json()).id
	const amount = (await (await ocsRequest(request, user, {
		method: 'POST',
		url: `/index.php/apps/tables/api/1/tables/${tableId}/columns`,
		data: { title: 'Amount', type: 'number', numberMin: 0, numberMax: 1000, mandatory: false },
	})).json()).id
	const { id: contextId, nodes } = (await (await ocsRequest(request, user, {
		method: 'POST',
		url: `${API}/contexts?format=json`,
		data: { name, iconName: 'equalizer', description: '', nodes: [{ id: tableId, type: 0, permissions }] },
	})).json()).ocs.data
	const pageId = (await (await ocsRequest(request, user, {
		method: 'POST',
		url: `${API}/contexts/${contextId}/form-pages?format=json`,
		data: { title: 'Claim', nodeRelId: nodes[0].id, form: { steps: [{ title: 'Amount', columns: [amount] }] } },
	})).json()).ocs.data.id
	return { contextId, pageId, tableId }
}

test.describe('Form page checks', () => {
	test('A number outside the range of its column is shown before any request', async ({ userPage: { page, user } }) => {
		const { contextId, pageId } = await createAmountForm(page.request, user, 'form range', 15)
		const posts: string[] = []
		page.on('request', request => {
			if (request.method() === 'POST' && request.url().includes('/rows')) {
				posts.push(request.url())
			}
		})
		await page.goto(`/index.php/apps/tables/#/application/${contextId}/page/${pageId}`)
		await expect(page.locator('[data-cy="formPage"] form')).toBeVisible({ timeout: 30000 })
		await page.locator('[data-cy="Amount"] input').fill('-50')
		await page.locator('[data-cy="formPageSubmit"]').click()
		await expect(page.getByText('"Amount" should be at least 0')).toBeVisible()
		expect(posts).toHaveLength(0)
	})

	test('A reader who may not add rows is told so instead of getting the form', async ({ browser, baseURL, userPage: { page, user } }) => {
		const adminRequest = await apiRequest.newContext({ baseURL })
		const reader = await createRandomUser(adminRequest)
		await adminRequest.dispose()
		const { contextId, pageId } = await createAmountForm(page.request, user, 'form reader', 1)
		const share = await page.request.post('/index.php/apps/tables/api/1/shares', {
			headers: { Authorization: 'Basic ' + Buffer.from(`${user.userId}:${user.password}`).toString('base64') },
			data: { nodeId: contextId, nodeType: 'context', receiver: reader.userId, receiverType: 'user', permissionRead: true, permissionCreate: false, permissionUpdate: false, permissionDelete: false, permissionManage: false },
		})
		expect(share.status()).toBe(200)

		const readerContext = await browser.newContext({ baseURL })
		const readerPage = await readerContext.newPage()
		await login(readerPage, reader)
		await readerPage.goto(`/index.php/apps/tables/#/application/${contextId}/page/${pageId}`)
		await expect(readerPage.locator('[data-cy="formPageNoPermission"]')).toBeVisible({ timeout: 30000 })
		await expect(readerPage.locator('[data-cy="formPage"] form')).toHaveCount(0)
		await readerContext.close()
	})
})
