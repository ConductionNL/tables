/*!
 * SPDX-FileCopyrightText: 2026 Nextcloud GmbH and Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

import * as fs from 'fs'
import type { Page } from '@playwright/test'
import { test, expect } from '../support/fixtures'
import { clickOnTableThreeDotMenu, createTable, createTextLineColumn, fillInValueTextLine, loadTable, openCreateColumnModal, openCreateRowModal, openRowActionMenu } from '../support/commands'

const columnTitle = 'settings'
const tableTitlePrefix = 'Test json'

const createJsonColumn = async (page: Page, title: string, isFirstColumn = true) => {
	await openCreateColumnModal(page, isFirstColumn)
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

	test('A row with an empty json cell is edited in the dialog, and the json keeps its numbers', async ({ userPage: { page } }) => {
		const tableTitle = `${tableTitlePrefix} ${Date.now()}`
		await page.goto('/index.php/apps/tables')
		await createTable(page, tableTitle)
		await loadTable(page, tableTitle)
		await createTextLineColumn(page, 'title', '', '', true)
		await createJsonColumn(page, columnTitle, false)

		await openCreateRowModal(page)
		await fillInValueTextLine(page, 'title', 'Without json')
		await page.locator('[data-cy="createRowSaveButton"]').click()
		await expect(page.locator('[data-cy="createRowModal"]')).toBeHidden()

		const row = page.locator('[data-cy="ncTable"] [data-cy="customTableRow"]').filter({ hasText: 'Without json' }).first()
		await openRowActionMenu(page, row)
		await page.locator('[data-cy="editRowBtn"]').click()
		const modal = page.locator('[data-cy="editRowModal"]')
		await modal.locator('.slot input').first().fill('Renamed')
		const json = modal.locator('textarea').first()
		await json.fill('{"id": 12345678901234567890')
		await expect(page.locator('[data-cy="editRowSaveButton"]')).toBeDisabled()
		await json.fill('')
		const saved = page.waitForResponse(r => r.url().includes('/rows') && r.request().method() === 'PUT')
		await page.locator('[data-cy="editRowSaveButton"]').click()
		expect((await saved).ok()).toBeTruthy()
		await expect(modal).toBeHidden()

		const renamed = page.locator('[data-cy="ncTable"] [data-cy="customTableRow"]').filter({ hasText: 'Renamed' }).first()
		await renamed.locator('.cell-json__value').click()
		await renamed.locator('.cell-json textarea').fill('{"id": 12345678901234567890, "price": 1.50}')
		const cellSaved = page.waitForResponse(r => r.url().includes('/rows') && r.request().method() === 'PUT')
		await renamed.locator('.cell-json').getByRole('button', { name: 'Save' }).click()
		expect((await cellSaved).ok()).toBeTruthy()
		await expect(renamed.locator('.cell-json code')).toHaveText('{"id":12345678901234567890,"price":1.50}')
	})
})
