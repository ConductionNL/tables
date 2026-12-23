/**
 * SPDX-FileCopyrightText: 2026 Nextcloud GmbH and Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

import type { APIRequestContext, Page } from '@playwright/test'
import { test, expect } from '../support/fixtures'
import { createTable, createTagColumn, loadTable, openRowActionMenu } from '../support/commands'

const columnTitle = 'tags'
const tableTitlePrefix = 'Test tags'

const createTag = async (request: APIRequestContext, name: string) => {
	const response = await request.post('/ocs/v2.php/apps/tables/api/2/tags?format=json', {
		headers: {
			'OCS-APIRequest': 'true',
			Authorization: 'Basic ' + Buffer.from('admin:admin').toString('base64'),
		},
		data: { name },
	})
	expect(response.ok()).toBeTruthy()
}

const tagSelect = (page: Page, container: string) => page.locator(`${container} [data-cy="tagSelect"]`)

const pickTag = async (page: Page, container: string, name: string) => {
	await tagSelect(page, container).locator('input').pressSequentially(name)
	await page.locator('.vs__dropdown-menu li').filter({ hasText: name }).first().click()
	await expect(tagSelect(page, container).locator('.vs__selected').filter({ hasText: name })).toBeVisible()
}

const cellTags = (page: Page) => page.locator('[data-cy="ncTable"] table tr td .cell-tag li')

test.describe('Test column ' + columnTitle, () => {

	test('Create rows with existing and new tags', async ({ userPage: { page }, request }) => {
		const existing = `Existing ${Date.now()}`
		const created = `Created ${Date.now()}`
		await createTag(request, existing)

		await page.goto('/index.php/apps/tables')
		await createTable(page, `${tableTitlePrefix} create`)
		await loadTable(page, `${tableTitlePrefix} create`)
		await createTagColumn(page, columnTitle, true)

		await page.locator('button').filter({ hasText: 'Create row' }).click()
		await pickTag(page, '[data-cy="createRowModal"]', existing)
		await pickTag(page, '[data-cy="createRowModal"]', created)
		await page.locator('[data-cy="createRowSaveButton"]').click()

		await expect(cellTags(page).filter({ hasText: existing })).toBeVisible()
		await expect(cellTags(page).filter({ hasText: created })).toBeVisible()
	})

	test('Remove a tag when editing a row', async ({ userPage: { page }, request }) => {
		const kept = `Kept ${Date.now()}`
		const removed = `Removed ${Date.now()}`
		await createTag(request, kept)
		await createTag(request, removed)

		await page.goto('/index.php/apps/tables')
		await createTable(page, `${tableTitlePrefix} edit`)
		await loadTable(page, `${tableTitlePrefix} edit`)
		await createTagColumn(page, columnTitle, true)

		await page.locator('button').filter({ hasText: 'Create row' }).click()
		await pickTag(page, '[data-cy="createRowModal"]', kept)
		await pickTag(page, '[data-cy="createRowModal"]', removed)
		await page.locator('[data-cy="createRowSaveButton"]').click()
		await expect(cellTags(page).filter({ hasText: removed })).toBeVisible()

		await openRowActionMenu(page, page.locator('[data-cy="ncTable"] [data-cy="customTableRow"]').first())
		await page.locator('[data-cy="editRowBtn"]').click()
		await tagSelect(page, '[data-cy="editRowModal"]').locator('.vs__selected').filter({ hasText: removed }).locator('button').click()
		const saved = page.waitForResponse(r => r.url().includes('/rows') && r.request().method() === 'PUT')
		await page.locator('[data-cy="editRowSaveButton"]').click()
		expect((await saved).ok()).toBeTruthy()

		await expect(cellTags(page).filter({ hasText: kept })).toBeVisible()
		await expect(cellTags(page).filter({ hasText: removed })).toHaveCount(0)
	})
})
