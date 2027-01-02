/**
 * SPDX-FileCopyrightText: 2026 Nextcloud GmbH and Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

import { type APIRequestContext } from '@playwright/test'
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

test.describe('Links of a row', () => {
	test.setTimeout(90000)

	test('link a row to a file and to another row, and see the link from both rows', async ({ userPage: { page, user } }) => {
		const cases = await tableWithRow(page.request, user, 'Link cases', 'Case 12')
		const requests = await tableWithRow(page.request, user, 'Link requests', 'Request 7')
		const fileId = await uploadFile(page.request, user, 'permit-12.txt', 'text/plain', 'Permit 12')
		const base = new URL(page.url()).origin

		// From the case row: link the file and the request row by pasting their links
		await page.goto(`/index.php/apps/tables/#/table/${cases.tableId}/row/${cases.rowId}`)
		const dialog = page.locator('[data-cy="editRowModal"]')
		await expect(dialog).toBeVisible()
		await dialog.getByRole('button', { name: 'Links' }).click()
		const links = dialog.locator('[data-cy="rowLinks"]')
		await expect(links.getByText('No links yet')).toBeVisible()

		for (const url of [
			`${base}/index.php/f/${fileId}`,
			`${base}/index.php/apps/tables/#/table/${requests.tableId}/row/${requests.rowId}`,
		]) {
			await links.getByLabel(/Link to/).fill(url)
			await links.getByRole('button', { name: 'Add link' }).click()
			await expect(links.locator(`a[href="${url}"]`).first()).toBeVisible()
		}
		await expect(links.locator('li')).toHaveCount(2)

		// The file opens from the case row
		await expect(links.locator(`a[href="${base}/index.php/f/${fileId}"]`).first()).toHaveAttribute('href', /\/f\/\d+$/)

		// From the request row the link shows as one that points here, and opens the case row
		await page.goto(`/index.php/apps/tables/#/table/${requests.tableId}/row/${requests.rowId}`)
		await expect(dialog).toBeVisible()
		await dialog.getByRole('button', { name: 'Links' }).click()
		const incoming = dialog.locator('[data-cy="rowLinks"] li').filter({ hasText: 'Links here' })
		await expect(incoming).toHaveCount(1)
		await expect(incoming.locator('a').first()).toHaveAttribute('href', new RegExp(`#/table/${cases.tableId}/row/${cases.rowId}$`))

		// The case row's editor removes the file link again
		await page.goto(`/index.php/apps/tables/#/table/${cases.tableId}/row/${cases.rowId}`)
		await dialog.getByRole('button', { name: 'Links' }).click()
		await dialog.getByRole('button', { name: /Remove link to permit-12\.txt/ }).click()
		await expect(dialog.locator('[data-cy="rowLinks"] li')).toHaveCount(1)
	})
})
