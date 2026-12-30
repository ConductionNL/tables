/**
 * SPDX-FileCopyrightText: 2026 Nextcloud GmbH and Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

import { type APIRequestContext } from '@playwright/test'
import { test, expect } from '../support/fixtures'
import { ocsRequest, type TestUser } from '../support/api'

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
			nodeRelId: (Object.values(nodes) as Array<{ id: number }>)[0].id,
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

		await page.locator('[data-cy="formPageNext"]').click()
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
		await dialog.getByRole('textbox', { name: 'Title', exact: true }).fill('Quick request')
		await dialog.locator('[data-cy="contextPageSubmit"]').click()

		await expect(page).toHaveURL(/\/application\/\d+\/page\/\d+$/)
		await expect(page.locator('[data-cy="Reason"] input')).toBeVisible()
		await page.locator('[data-cy="Reason"] input').fill('Printer')
		await page.locator('[data-cy="Name"] input').fill('Grace')
		await page.locator('[data-cy="formPageSubmit"]').click()
		await expect(page.locator('[data-cy="formPageConfirmation"]')).toBeVisible()

		const rows = await ocsRequest(page.request, user, { method: 'GET', url: `/index.php/apps/tables/api/1/tables/${tableId}/rows` })
		expect(await rows.json()).toHaveLength(1)
	})
})
