/*!
 * SPDX-FileCopyrightText: 2026 Nextcloud GmbH and Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

import { test, expect } from '../support/fixtures'
import {
	createContext,
	createTable,
	ensureNavigationOpen,
	openContextEditModal,
	openCreateApplicationEntry,
} from '../support/commands'

test.describe('Application templates', () => {
	test('Save an application as a template and create a new one from it', async ({ userPage: { page } }) => {
		const tableTitle = 'template source table'
		const sourceTitle = 'template source application'
		const copyTitle = 'application from template'

		await page.goto('/index.php/apps/tables')
		await createTable(page, tableTitle)
		await createContext(page, sourceTitle, false, [tableTitle])

		await openContextEditModal(page, sourceTitle)
		await page.locator('[data-cy="saveContextAsTemplateBtn"]').click()
		await expect(page.getByText(`Saved "${sourceTitle}" as a template`)).toBeVisible()
		await page.keyboard.press('Escape')
		await expect(page.getByRole('dialog', { name: /^Edit application$/ })).toBeHidden()

		await ensureNavigationOpen(page)
		await (await openCreateApplicationEntry(page)).click()
		const modal = page.locator('[data-cy="createContextModal"]')
		await expect(modal).toBeVisible()
		const template = modal.locator('[data-cy="createContextTemplate"]').filter({ hasText: sourceTitle })
		await expect(template).toBeVisible()
		await template.click()
		await expect(modal.locator('[data-cy="contextResourceForm"]')).toBeHidden()
		// an application from a template takes its icon, description and display from the template
		await expect(modal.locator('[data-cy="createContextDes"]')).toBeHidden()
		await expect(modal.locator('[data-cy="createContextShowInNavSwitch"]')).toBeHidden()
		await expect(modal.getByRole('button', { name: 'Select icon for the application' })).toBeHidden()

		await modal.locator('[data-cy="createContextTitle"]').fill(copyTitle)
		await modal.locator('[data-cy="createContextSubmitBtn"]').click()

		await expect(page.locator('[data-cy="navigationContextItem"]').filter({ hasText: copyTitle })).toBeVisible()
		await expect(page.locator('h1').filter({ hasText: copyTitle }).first()).toBeVisible()
		await expect(page.locator('[data-cy="gridWidget"]').getByRole('heading', { name: tableTitle })).toBeVisible()
	})

	test('The template choice fits a phone screen', async ({ userPage: { page } }) => {
		const sourceTitle = 'narrow template source'

		await page.goto('/index.php/apps/tables')
		await createContext(page, sourceTitle)
		await openContextEditModal(page, sourceTitle)
		await page.locator('[data-cy="saveContextAsTemplateBtn"]').click()
		await expect(page.getByText(`Saved "${sourceTitle}" as a template`)).toBeVisible()
		await page.keyboard.press('Escape')

		await ensureNavigationOpen(page)
		await (await openCreateApplicationEntry(page)).click()
		const modal = page.locator('[data-cy="createContextModal"]')
		await expect(modal.locator('[data-cy="createContextTemplate"]').first()).toBeVisible()

		await page.setViewportSize({ width: 360, height: 740 })
		await expect(modal.locator('[data-cy="createContextTemplate"]').first()).toBeInViewport()
		await expect(modal.locator('[data-cy="createContextSubmitBtn"]')).toBeVisible()
		const overflow = await page.evaluate(() => document.documentElement.scrollWidth - document.documentElement.clientWidth)
		expect(overflow).toBeLessThanOrEqual(0)
	})
})
