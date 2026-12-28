/**
 * SPDX-FileCopyrightText: 2026 Nextcloud GmbH and Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

import { type APIRequestContext, type Page } from '@playwright/test'
import { test, expect } from '../support/fixtures'
import { ocsRequest, uploadFile, type TestUser } from '../support/api'

async function tableWithRow(request: APIRequestContext, user: TestUser, title: string, value: string) {
	const table = await (await ocsRequest(request, user, { method: 'POST', url: '/index.php/apps/tables/api/1/tables', data: { title } })).json()
	const column = await (await ocsRequest(request, user, {
		method: 'POST',
		url: `/index.php/apps/tables/api/1/tables/${table.id}/columns`,
		data: { title: 'Name', type: 'text', subtype: 'line', mandatory: false },
	})).json()
	const row = await (await ocsRequest(request, user, {
		method: 'POST',
		url: `/index.php/apps/tables/api/1/tables/${table.id}/rows`,
		data: { data: { [column.id]: value } },
	})).json()
	return { tableId: table.id as number, rowId: row.id as number }
}

async function openRowsTab(page: Page, fileId: number) {
	await page.goto(`/index.php/apps/files/files/${fileId}?dir=/&opendetails=true`)
	const tab = page.getByRole('tab', { name: 'Rows' })
	await expect(tab).toBeVisible()
	await tab.click()
	return page.locator('tables-file-row-links')
}

test.describe('Rows tab in the Files sidebar', () => {
	test.setTimeout(90000)

	test('a file that no row links to says so', async ({ userPage: { page, user } }) => {
		const fileId = await uploadFile(page.request, user, 'unlinked.txt', 'text/plain', 'Nothing links here')

		const rows = await openRowsTab(page, fileId)
		await expect(rows.getByText('No rows link to this file')).toBeVisible()
	})

	test('a file linked from a row lists that row with its note, and the row opens', async ({ userPage: { page, user } }) => {
		const cases = await tableWithRow(page.request, user, 'File link cases', 'Case 31')
		const fileId = await uploadFile(page.request, user, 'permit-31.txt', 'text/plain', 'Permit 31')
		const base = new URL(page.url()).origin

		const created = await ocsRequest(page.request, user, {
			method: 'POST',
			url: `/ocs/v2.php/apps/tables/api/2/tables/${cases.tableId}/rows/${cases.rowId}/links`,
			data: { url: `${base}/index.php/f/${fileId}`, note: 'Signed permit' },
		})
		expect(created.ok()).toBeTruthy()

		const rows = await openRowsTab(page, fileId)
		const items = rows.locator('li.file-row-links__item')
		await expect(items).toHaveCount(1)
		await expect(items.first().getByText('Signed permit')).toBeVisible()

		const rowLink = items.first().locator('a.file-row-links__title')
		await expect(rowLink).toHaveAttribute('href', new RegExp(`#/table/${cases.tableId}/row/${cases.rowId}$`))
		await rowLink.click()
		await expect(page.locator('[data-cy="editRowModal"]')).toBeVisible()
	})
})
