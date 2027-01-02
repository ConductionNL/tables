/*!
 * SPDX-FileCopyrightText: 2026 Nextcloud GmbH and Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

import { type APIRequestContext } from '@playwright/test'
import { test, expect } from '../support/fixtures'
import { expectNoSidewaysScroll } from '../support/layout'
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

type ExtraColumn = { title: string, type: string, subtype: string, mandatory: boolean, onForm: boolean }

async function addColumn(request: APIRequestContext, user: TestUser, tableId: number, column: Omit<ExtraColumn, 'onForm'>): Promise<number> {
	const response = await ocsRequest(request, user, { method: 'POST', url: `/index.php/apps/tables/api/1/tables/${tableId}/columns`, data: column })
	expect(response.status()).toBe(200)
	return (await response.json()).id
}

async function createFormPage(request: APIRequestContext, user: TestUser, extra: ExtraColumn[] = []): Promise<{ contextId: number, pageId: number, tableId: number }> {
	const table = await ocsRequest(request, user, { method: 'POST', url: '/index.php/apps/tables/api/1/tables', data: { title: 'public sign-ups' } })
	const tableId = (await table.json()).id
	const nameId = await addColumn(request, user, tableId, { title: 'Name', type: 'text', subtype: 'line', mandatory: true })
	const onForm = [nameId]
	for (const { onForm: asked, ...column } of extra) {
		const id = await addColumn(request, user, tableId, column)
		if (asked) {
			onForm.push(id)
		}
	}
	const context = await ocsRequest(request, user, {
		method: 'POST',
		url: `${API}/contexts?format=json`,
		data: { name: 'public intake', iconName: 'equalizer', description: '', nodes: [{ id: tableId, type: 0, permissions: 15 }] },
	})
	const { id: contextId, nodes } = (await context.json()).ocs.data
	const page = await ocsRequest(request, user, {
		method: 'POST',
		url: `${API}/applications/${contextId}/form-pages?format=json`,
		data: {
			title: 'Sign up',
			nodeRelId: Object.values(nodes as Record<string, { id: number }>)[0].id,
			form: { steps: [{ title: 'About you', columns: onForm }], confirmation: 'Thanks for signing up.' },
		},
	})
	return { contextId, pageId: (await page.json()).ocs.data.id, tableId }
}

// Asks for a link of a form page, without failing on a refusal
async function requestLink(request: APIRequestContext, user: TestUser, contextId: number, pageId: number) {
	return request.post(`${API}/applications/${contextId}/pages/${pageId}/share?format=json`, {
		headers: { 'OCS-APIRequest': 'true', Authorization: 'Basic ' + Buffer.from(`${user.userId}:${user.password}`).toString('base64') },
		data: {},
	})
}

async function createSharedForm(request: APIRequestContext, user: TestUser): Promise<{ token: string, tableId: number }> {
	const { contextId, pageId, tableId } = await createFormPage(request, user)
	const share = await ocsRequest(request, user, { method: 'POST', url: `${API}/applications/${contextId}/pages/${pageId}/share?format=json`, data: {} })
	return { token: (await share.json()).ocs.data.shareToken, tableId }
}

test.describe('A form shared by link', () => {
	// The public forms setting is instance-wide, so no two tests of this spec may run at once.
	test.describe.configure({ mode: 'serial' })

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
			await expect(form.getByRole('heading', { level: 1, name: 'Sign up' })).toBeVisible()

			await form.locator('[data-cy="formPageSubmit"]').click()
			await expect(form.getByText('"Name" should not be empty')).toBeVisible()

			await form.locator('[data-cy="Name"] input').fill('Ada Lovelace')
			await form.locator('[data-cy="formPageSubmit"]').click()
			await expect(form.locator('[data-cy="formPageConfirmation"]')).toHaveText(/Thanks for signing up\./)
			await expectNoSidewaysScroll(form)

			const rows = await visitor.request.get(`${API}/public/${token}/rows`, { headers: { 'OCS-APIRequest': 'true' } })
			expect(rows.status()).toBe(404)
			await visitor.close()

			const owned = await ocsRequest(page.request, user, { method: 'GET', url: `/index.php/apps/tables/api/1/tables/${tableId}/rows` })
			const data = await owned.json()
			expect(data).toHaveLength(1)
			expect(data[0].data[0].value).toBe('Ada Lovelace')
		})
	}

	test('a visitor fills a mandatory time and a mandatory checkbox', async ({ userPage: { page, user }, browser, baseURL }) => {
		const { contextId, pageId, tableId } = await createFormPage(page.request, user)
		const addColumn = async (data: Record<string, unknown>) => (await (await ocsRequest(page.request, user, { method: 'POST', url: `/index.php/apps/tables/api/1/tables/${tableId}/columns`, data })).json()).id as number
		const columns = await (await ocsRequest(page.request, user, { method: 'GET', url: `/index.php/apps/tables/api/1/tables/${tableId}/columns` })).json()
		const nameId = columns[0].id
		const arrivalId = await addColumn({ title: 'Arrival', type: 'datetime', subtype: 'time', mandatory: true })
		const agreeId = await addColumn({ title: 'Agree', type: 'selection', subtype: 'check', mandatory: true })
		await ocsRequest(page.request, user, {
			method: 'PATCH',
			url: `${API}/contexts/${contextId}/pages/${pageId}?format=json`,
			data: { form: { steps: [{ title: 'About you', columns: [nameId, arrivalId, agreeId] }], confirmation: 'Thanks for signing up.' } },
		})
		const share = await ocsRequest(page.request, user, { method: 'POST', url: `${API}/applications/${contextId}/pages/${pageId}/share?format=json`, data: {} })
		const token = (await share.json()).ocs.data.shareToken

		const visitor = await browser.newContext({ baseURL })
		const form = await visitor.newPage()
		await form.goto(`/index.php/apps/tables/s/${token}`)
		await expect(form.locator('[data-cy="Name"] input')).toBeVisible({ timeout: 30000 })
		await form.locator('[data-cy="Name"] input').fill('Ada Lovelace')
		await form.locator('[data-cy="Arrival"] input[type="time"]').fill('12:30')
		await form.locator('[data-cy="Agree"] [data-cy="selectionCheckFormSwitch"] input').check({ force: true })
		await form.locator('[data-cy="formPageSubmit"]').click()
		await expect(form.locator('[data-cy="formPageConfirmation"]')).toHaveText(/Thanks for signing up\./)
		await visitor.close()

		const rows = await (await ocsRequest(page.request, user, { method: 'GET', url: `/index.php/apps/tables/api/1/tables/${tableId}/rows` })).json()
		expect(rows).toHaveLength(1)
		const value = (columnId: number) => rows[0].data.find((cell: { columnId: number }) => cell.columnId === columnId)?.value
		expect(value(arrivalId)).toBe('12:30')
		expect(value(agreeId)).toBe('true')
	})

	test('the owner makes the link from the form page and a visitor opens it', async ({ userPage: { page, user }, browser, baseURL }) => {
		const { contextId, pageId } = await createFormPage(page.request, user)

		await page.goto(`/index.php/apps/tables/#/application/${contextId}/page/${pageId}`)
		await page.locator('[data-cy="formShareLinkCreate"]').click()
		const url = page.locator('[data-cy="formShareLink"] input')
		await expect(url).toHaveValue(/\/apps\/tables\/s\/[a-zA-Z0-9]{16}$/)

		const link = await url.inputValue()

		const visitor = await browser.newContext({ baseURL })
		const form = await visitor.newPage()
		await form.goto(link)
		await expect(form.locator('[data-cy="Name"] input')).toBeVisible({ timeout: 30000 })

		await page.reload()
		await expect(page.locator('[data-cy="formShareLinkItem"]')).toHaveCount(1)
		await page.locator('[data-cy="formShareLinkDelete"]').click()
		await expect(page.locator('[data-cy="formShareLinkItem"]')).toHaveCount(0)
		const gone = await form.goto(link)
		expect(gone?.status()).toBe(404)
		await visitor.close()
	})

	test('the owner is told when public forms are off', async ({ userPage: { page, user }, request }) => {
		await setPublicForms(request, false)
		const { contextId, pageId } = await createFormPage(page.request, user)

		await page.goto(`/index.php/apps/tables/#/application/${contextId}/page/${pageId}`)
		// The capabilities say public forms are off, so the share part warns and offers no new link
		await expect(page.locator('[data-cy="formShareLinkOff"]')).toBeVisible({ timeout: 30000 })
		await expect(page.locator('[data-cy="formShareLinkCreate"]')).toHaveCount(0)
		await expect(page.locator('[data-cy="formShareLinkUrl"]')).toHaveCount(0)
	})

	test('a visitor fills and submits it with the keyboard only', async ({ userPage: { page, user }, browser, baseURL }) => {
		const { token, tableId } = await createSharedForm(page.request, user)

		const visitor = await browser.newContext({ baseURL })
		const form = await visitor.newPage()
		await form.goto(`/index.php/apps/tables/s/${token}`)
		const name = form.locator('[data-cy="Name"] input')
		await expect(name).toBeVisible({ timeout: 30000 })

		for (let presses = 0; presses < 30 && !(await name.evaluate((input) => input === document.activeElement)); presses++) {
			await form.keyboard.press('Tab')
		}
		await expect(name).toBeFocused()
		await form.keyboard.type('Grace Hopper')
		await form.keyboard.press('Enter')
		await expect(form.locator('[data-cy="formPageConfirmation"]')).toBeVisible()
		await visitor.close()

		const owned = await ocsRequest(page.request, user, { method: 'GET', url: `/index.php/apps/tables/api/1/tables/${tableId}/rows` })
		expect((await owned.json())[0].data[0].value).toBe('Grace Hopper')
	})

	test('no link is made for a form that leaves out a mandatory field its table got later, and the refusal names it', async ({ userPage: { page, user } }) => {
		const { contextId, pageId, tableId } = await createFormPage(page.request, user)
		await addColumn(page.request, user, tableId, { title: 'Email', type: 'text', subtype: 'line', mandatory: true })

		const share = await requestLink(page.request, user, contextId, pageId)

		expect(share.status()).toBe(400)
		expect((await share.json()).ocs.data.message).toContain('Email')
	})

	test('no link is made for a form with a tag field, and the refusal names it', async ({ userPage: { page, user } }) => {
		const { contextId, pageId } = await createFormPage(page.request, user, [{ title: 'Labels', type: 'tag', subtype: '', mandatory: false, onForm: true }])

		const share = await requestLink(page.request, user, contextId, pageId)

		expect(share.status()).toBe(400)
		expect((await share.json()).ocs.data.message).toContain('"Labels"')
	})

	test('a link keeps answering when its table gets a mandatory field, and the builder is told which', async ({ userPage: { page, user }, browser, baseURL }) => {
		const { contextId, pageId, tableId } = await createFormPage(page.request, user)
		const share = await ocsRequest(page.request, user, { method: 'POST', url: `${API}/applications/${contextId}/pages/${pageId}/share?format=json`, data: {} })
		const token = (await share.json()).ocs.data.shareToken
		await addColumn(page.request, user, tableId, { title: 'Phone', type: 'text', subtype: 'line', mandatory: true })

		const visitor = await browser.newContext({ baseURL })
		const form = await visitor.newPage()
		await form.goto(`/index.php/apps/tables/s/${token}`)
		await expect(form.locator('[data-cy="Name"] input')).toBeVisible({ timeout: 30000 })
		await visitor.close()

		await page.goto(`/index.php/apps/tables/#/application/${contextId}/page/${pageId}`)
		await expect(page.locator('[data-cy="formShareLinkProblem"]')).toContainText('Phone', { timeout: 30000 })
	})

	test('the form editor names a field that keeps a form off public links', async ({ userPage: { page, user } }) => {
		const table = await ocsRequest(page.request, user, { method: 'POST', url: '/index.php/apps/tables/api/1/tables', data: { title: 'link fields' } })
		const tableId = (await table.json()).id
		await ocsRequest(page.request, user, { method: 'POST', url: `/index.php/apps/tables/api/1/tables/${tableId}/columns`, data: { title: 'Website', type: 'text', subtype: 'link', mandatory: false } })
		await ocsRequest(page.request, user, { method: 'POST', url: `/index.php/apps/tables/api/1/tables/${tableId}/columns`, data: { title: 'Labels', type: 'tag', subtype: '', mandatory: false } })
		const context = await ocsRequest(page.request, user, {
			method: 'POST',
			url: `${API}/contexts?format=json`,
			data: { name: 'link intake', iconName: 'equalizer', description: '', nodes: [{ id: tableId, type: 0, permissions: 15 }] },
		})
		const contextId = (await context.json()).ocs.data.id

		await page.goto(`/index.php/apps/tables/#/application/${contextId}`)
		await page.locator('[data-cy="contextPageAdd"]').click()
		const dialog = page.locator('[data-cy="contextPageForm"]')
		await dialog.locator('[data-cy="contextPageTypeForm"]').click()
		await dialog.locator('[data-cy="contextPageTable"] input').click()
		await page.getByRole('listbox').getByRole('option').first().click()
		await expect(dialog.locator('[data-cy="formNotPublic"]')).toHaveCount(0)
		await dialog.locator('[data-cy="formStep0"] .vs__search').click()
		await page.getByRole('listbox').getByRole('option').filter({ hasText: /Website/ }).click()
		await page.keyboard.press('Escape')
		await dialog.locator('[data-cy="formStep0"] .vs__search').click()
		await page.getByRole('listbox').getByRole('option').filter({ hasText: /Labels/ }).click()
		await page.keyboard.press('Escape')
		await expect(dialog.locator('[data-cy="formNotPublic"]')).toContainText('Website')
		await expect(dialog.locator('[data-cy="formNotPublic"]')).toContainText('Labels')
	})
})
