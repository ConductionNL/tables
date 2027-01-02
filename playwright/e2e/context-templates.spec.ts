/*!
 * SPDX-FileCopyrightText: 2026 Nextcloud GmbH and Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

import { test, expect } from '../support/fixtures'
import { expectNoSidewaysScroll } from '../support/layout'
import { login } from '../support/login'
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

	test('Save as template names the template after the stored application, not an unsaved title', async ({ userPage: { page } }) => {
		const tableTitle = 'stored name table'
		const storedTitle = 'stored name application'

		await page.goto('/index.php/apps/tables')
		await createTable(page, tableTitle)
		await createContext(page, storedTitle, false, [tableTitle])

		await openContextEditModal(page, storedTitle)
		await page.locator('[data-cy="editContextTitle"]').fill('unsaved title')
		await page.locator('[data-cy="saveContextAsTemplateBtn"]').click()
		await expect(page.getByText(`Saved "${storedTitle}" as a template`)).toBeVisible()
		const templates = await page.request.get('/ocs/v2.php/apps/tables/api/2/templates?format=json', { headers: { 'OCS-APIRequest': 'true' } })
		const names = (await templates.json()).ocs.data.map((template: { name: string }) => template.name)
		expect(names).toContain(storedTitle)
		expect(names).not.toContain('unsaved title')
	})

	test('A user deletes their own template from the template choice, and an admin offers a template to everyone', async ({ userPage: { page, user }, browser, baseURL }) => {
		const tableTitle = 'curated template table'
		const sourceTitle = 'curated template application ' + user.userId

		await page.goto('/index.php/apps/tables')
		await createTable(page, tableTitle)
		await createContext(page, sourceTitle, false, [tableTitle])
		await openContextEditModal(page, sourceTitle)
		await page.locator('[data-cy="saveContextAsTemplateBtn"]').click()
		await expect(page.getByText(`Saved "${sourceTitle}" as a template`)).toBeVisible()
		await page.locator('[data-cy="saveContextAsTemplateBtn"]').click()
		await expect(page.getByText(`Saved "${sourceTitle}" as a template`).first()).toBeVisible()
		await page.keyboard.press('Escape')

		// the admin sees both templates and offers one of them to everyone
		const adminContext = await browser.newContext({ baseURL })
		const admin = await adminContext.newPage()
		await login(admin)
		await admin.goto('/index.php/settings/admin/additional')
		const listed = admin.locator('[data-cy="adminTemplate"]').filter({ hasText: sourceTitle })
		await expect(listed).toHaveCount(2, { timeout: 30000 })
		const saved = admin.waitForResponse(response => response.url().includes('/instance-wide') && response.request().method() === 'PUT')
		await listed.first().getByRole('switch').click({ force: true })
		expect((await saved).ok()).toBe(true)
		await adminContext.close()

		await ensureNavigationOpen(page)
		await (await openCreateApplicationEntry(page)).click()
		const modal = page.locator('[data-cy="createContextModal"]')
		const own = modal.locator('[data-cy="createContextTemplate"]').filter({ hasText: sourceTitle })
		await expect(own).toHaveCount(2)
		await expect(modal.getByRole('button', { name: `Delete template ${sourceTitle}` })).toHaveCount(2)
		await modal.getByRole('button', { name: `Delete template ${sourceTitle}` }).first().click()
		await expect(own).toHaveCount(1)
		const templates = await page.request.get('/ocs/v2.php/apps/tables/api/2/templates?format=json', { headers: { 'OCS-APIRequest': 'true' } })
		expect((await templates.json()).ocs.data.filter((template: { name: string }) => template.name === sourceTitle)).toHaveLength(1)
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
		await expectNoSidewaysScroll(page)
	})
})
