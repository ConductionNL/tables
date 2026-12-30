/*!
 * SPDX-FileCopyrightText: 2026 Nextcloud GmbH and Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

import * as fs from 'fs'
import type { Page } from '@playwright/test'
import { test, expect } from '../support/fixtures'
import { clickOnTableThreeDotMenu, createTable, loadTable, openCreateColumnModal } from '../support/commands'

const columnTitle = 'settings'
const tableTitlePrefix = 'Test json'

const createJsonColumn = async (page: Page, title: string) => {
	await openCreateColumnModal(page, true)
	await page.locator('[data-cy="columnTypeFormInput"]').fill(title)
	await page.locator('.columnTypeSelection .vs__open-indicator').click()
	await page.locator('.vs__dropdown-menu .multiSelectOptionLabel').filter({ hasText: 'JSON' }).click()
	await page.locator('[data-cy="createColumnSaveBtn"]').click()
	await expect(page.locator('.toast-success, [class*="toast_success"]').first()).toBeVisible()
	await expect(page.locator('[data-cy="ncTable"] table tr th').filter({ hasText: title }).first()).toBeVisible()
}

const jsonCell = (page: Page) => page.locator('[data-cy="ncTable"] table tr td .cell-json').first()

test.describe('Test column json', () => {

	test('Create, edit and export a json value', async ({ userPage: { page } }) => {
		const tableTitle = `${tableTitlePrefix} ${Date.now()}`
		await page.goto('/index.php/apps/tables')
		await createTable(page, tableTitle)
		await loadTable(page, tableTitle)
		await createJsonColumn(page, columnTitle)

		await page.locator('button').filter({ hasText: 'Create row' }).click()
		const modalInput = page.locator('[data-cy="createRowModal"] textarea').first()
		await modalInput.fill('{"theme": "dark", "size": 3}')
		await page.locator('[data-cy="createRowSaveButton"]').click()
		await expect(jsonCell(page).locator('code')).toContainText('"theme"')

		await jsonCell(page).locator('.cell-json__value').click()
		const cellInput = jsonCell(page).locator('textarea')
		await cellInput.fill('{"theme": ')
		await expect(jsonCell(page).getByRole('button', { name: 'Save' })).toBeDisabled()
		await cellInput.fill('{"theme": "light"}')
		const saved = page.waitForResponse(r => r.url().includes('/rows') && r.request().method() === 'PUT')
		await jsonCell(page).getByRole('button', { name: 'Save' }).click()
		expect((await saved).ok()).toBeTruthy()
		await expect(jsonCell(page).locator('code')).toHaveText('{"theme":"light"}')

		const [download] = await Promise.all([
			page.waitForEvent('download'),
			clickOnTableThreeDotMenu(page, 'Export all rows'),
		])
		const content = fs.readFileSync(await download.path(), 'utf8')
		expect(content).toContain(columnTitle)
		expect(content).toContain('""theme"":""light""')
	})
})
