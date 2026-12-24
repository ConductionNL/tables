/**
 * SPDX-FileCopyrightText: 2026 Nextcloud GmbH and Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

import { test, expect } from '../support/fixtures'
import { uploadFile } from '../support/api'
import { createTable, loadTable, openCreateColumnModal } from '../support/commands'

const columnTitle = 'scan'
const tableTitlePrefix = 'Test file'

test.describe('Test column file', () => {

	test('Create a file column, pick a file and open it', async ({ userPage: { page, user } }) => {
		await uploadFile(page.request, user, 'scan.txt', 'text/plain', 'a scanned page')
		const tableTitle = `${tableTitlePrefix} ${Date.now()}`
		await page.goto('/index.php/apps/tables')
		await createTable(page, tableTitle)
		await loadTable(page, tableTitle)

		await openCreateColumnModal(page, true)
		await page.locator('[data-cy="columnTypeFormInput"]').fill(columnTitle)
		await page.locator('.columnTypeSelection .vs__open-indicator').click()
		await page.locator('.vs__dropdown-menu .multiSelectOptionLabel').filter({ hasText: /^\s*File\s*$/ }).click()
		await page.getByLabel('Accepted file types').fill('text/plain, image/*')
		const columnCreated = page.waitForResponse(r => r.url().includes('/columns') && r.request().method() === 'POST')
		await page.locator('[data-cy="createColumnSaveBtn"]').click()
		expect(await (await columnCreated).text()).toContain('"acceptedMimeTypes":["text\\/plain","image\\/*"]')

		await page.locator('button').filter({ hasText: 'Create row' }).click()
		await page.locator('[data-cy="createRowModal"] button').filter({ hasText: 'Choose file' }).first().click()
		const picker = page.getByRole('dialog', { name: /Choose a file/ })
		await picker.getByText('scan.txt').first().click()
		await picker.getByRole('button', { name: 'Choose' }).click()
		await expect(page.locator('[data-cy="createRowModal"]')).toContainText('scan.txt')
		const rowCreated = page.waitForResponse(r => r.url().includes('/rows') && r.request().method() === 'POST')
		await page.locator('[data-cy="createRowSaveButton"]').click()
		expect((await rowCreated).ok()).toBeTruthy()

		const link = page.locator('[data-cy="ncTable"] .cell-file__link').first()
		await expect(link).toHaveAttribute('href', /\/f\/\d+$/)
		await page.reload()
		await expect(page.locator('[data-cy="ncTable"] .cell-file__link').first()).toHaveText('scan.txt')
	})
})
