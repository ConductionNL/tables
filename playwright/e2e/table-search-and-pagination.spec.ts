/*!
 * SPDX-FileCopyrightText: 2026 Nextcloud GmbH and Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

import { test, expect } from '../support/fixtures'
import { loadTable } from '../support/commands'

const TABLE_TITLE = 'Welcome to Nextcloud Tables!'

test.describe('Table search field and pagination', () => {

	test('The search field is named after its table', async ({ userPage: { page } }) => {
		await page.goto('/index.php/apps/tables')
		await loadTable(page, TABLE_TITLE)

		const search = page.getByRole('textbox', { name: `Search in ${TABLE_TITLE}` })
		await expect(search).toBeVisible()
		await expect(page.locator('.searchAndFilter label').first()).toHaveText('Search')
	})

	test('The pagination row stays on screen at 360 px', async ({ userPage: { page } }) => {
		await page.setViewportSize({ width: 360, height: 800 })
		await page.goto('/index.php/apps/tables')
		await loadTable(page, TABLE_TITLE)

		const row = page.locator('.pagination-items').first()
		await expect(row).toBeVisible()
		const box = await row.boundingBox()
		expect(box).not.toBeNull()
		expect(box!.x).toBeGreaterThanOrEqual(0)
		expect(box!.x + box!.width).toBeLessThanOrEqual(360)
		await expect(page.getByRole('button', { name: 'Go to first page' })).toBeInViewport()
	})
})
