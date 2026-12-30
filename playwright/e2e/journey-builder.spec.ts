/*!
 * SPDX-FileCopyrightText: 2026 Nextcloud GmbH and Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

import { test, expect } from '@playwright/test'
import * as fs from 'fs'
import { ensureNavigationOpen } from '../support/commands'
import {
	Account,
	USE_CASES,
	createAccount,
	applicationsMenu,
	WIDTHS,
	deleteJourney,
	expectNoHorizontalScroll,
	openApplication,
	deleteApplication,
	setUpJourney,
	signIn,
	type JourneyApplication,
} from '../support/journeys'

// The builder journey of every use case (tests/COVERAGE.md, journeys J1, J3 and J8):
// create the application from its example, design a page, and copy the application
// to another account with its application file.

for (const useCase of USE_CASES) {
	for (const width of WIDTHS) {
		test.describe(`${useCase.name}, builder at ${width} px`, () => {
			test.describe.configure({ mode: 'default' })
			let journey: JourneyApplication

			test.beforeAll(async () => {
				const testInfo = test.info()
				testInfo.setTimeout(300000)
				journey = await setUpJourney(testInfo.project.use.baseURL, useCase, `builder ${width} ${Date.now()}`)
			})

			test.afterAll(async () => {
				const testInfo = test.info()
				await deleteJourney(testInfo.project.use.baseURL, journey)
			})

			test('creates the application from the example and lands on its Home page', async ({ browser, baseURL }) => {
				test.setTimeout(240000)
				const builder = await createAccount(baseURL)
				const page = await signIn(browser, baseURL, builder, width)
				const name = `${useCase.name} ${Date.now()}`

				await page.goto('/index.php/apps/tables')
				await ensureNavigationOpen(page)
				await applicationsMenu(page, 'Create application')
				const modal = page.locator('[data-cy="createContextModal"]')
				await modal.locator('[data-cy="createContextExample"]').filter({ hasText: useCase.name }).click()
				await expect(modal.locator('[data-cy="createContextTitle"]')).toHaveValue(useCase.name)
				await modal.locator('[data-cy="createContextTitle"]').fill(name)
				await modal.locator('[data-cy="createContextSubmitBtn"]').click()

				await expect(page).toHaveURL(/#\/application\/\d+/, { timeout: 30000 })
				await expect(page.getByRole('heading', { name, level: 1 })).toBeVisible()
				for (const widget of useCase.startWidgets) {
					await expect(page.locator(`[data-cy="${widget}"]`).first(), `the ${widget} of the example`).toBeVisible({ timeout: 30000 })
				}
				await expectNoHorizontalScroll(page)

				const appId = Number(/#\/application\/(\d+)/.exec(page.url())![1])
				const owner = await Account.open(baseURL, builder)
				expect((await owner.ocs('GET', `/applications/${appId}`)).name).toBe(name)
				await owner.close()
				await deleteApplication(baseURL, builder, appId)
				await page.context().close()
			})

			test('the navigation shows a visible Create application entry', async ({ browser, baseURL }) => {
				test.fail(true, '#1371: the entry is an icon in the Applications menu, without visible text')
				const page = await signIn(browser, baseURL, journey.builder, width)
				await page.goto('/index.php/apps/tables')
				await ensureNavigationOpen(page)
				await expect(page.getByRole('button', { name: 'Create application', exact: true })).toBeVisible({ timeout: 10000 })
				await page.context().close()
			})

			test('adds a page with a header, and it stays after a reload', async ({ browser, baseURL }) => {
				test.setTimeout(120000)
				const page = await signIn(browser, baseURL, journey.builder, width)
				await openApplication(page, journey.appId)
				const title = `Overview ${width}`

				await page.locator('[data-cy="contextPageAdd"]').click()
				const pageForm = page.locator('[data-cy="contextPageForm"]')
				await pageForm.getByRole('textbox', { name: 'Title' }).fill(title)
				await pageForm.getByRole('textbox', { name: 'Slug' }).fill(`overview_${width}`)
				await page.locator('[data-cy="contextPageSubmit"]').click()
				await expect(page).toHaveURL(/\/application\/\d+\/page\/\d+/)
				await expect(page.locator('[data-cy="gridPageTitle"]')).toHaveText(title)

				await page.locator('[data-cy="gridPageEdit"]').click()
				await page.locator('[data-cy="gridPageAddWidget"]').click()
				const dialog = page.locator('[data-cy="addWidgetModal"]')
				await dialog.locator('[data-cy="widgetFieldHeading"] input').fill('Work at a glance')
				await page.locator('[data-cy="addWidgetSubmit"]').click()
				await expect(dialog).toBeHidden()
				const saved = page.waitForResponse(r => /\/pages\/\d+/.test(r.url()) && r.request().method() === 'PATCH')
				await page.locator('[data-cy="gridPageSave"]').click()
				expect((await saved).ok()).toBe(true)

				await page.reload()
				await expect(page.locator('[data-cy="gridPage"]')).toBeVisible({ timeout: 30000 })
				await expect(page.getByText('Work at a glance')).toBeVisible()
				await expectNoHorizontalScroll(page)
				await page.context().close()
			})

			test('downloads the application file, and another account imports it as a copy', async ({ browser, baseURL }, testInfo) => {
				test.setTimeout(150000)
				const page = await signIn(browser, baseURL, journey.builder, width)
				await openApplication(page, journey.appId)
				await ensureNavigationOpen(page)
				const item = page.locator('[data-cy="navigationContextItem"]').filter({ hasText: journey.name })
				await item.hover()
				await item.getByRole('button', { name: /actions/i }).click()
				const download = page.waitForEvent('download')
				await page.locator('[data-cy="navigationContextDownloadFileBtn"]').click()
				const file = testInfo.outputPath('application.tablesapp')
				await (await download).saveAs(file)
				expect(fs.statSync(file).size).toBeGreaterThan(0)
				await page.context().close()

				const other = await signIn(browser, baseURL, journey.user, width)
				await other.goto('/index.php/apps/tables')
				await ensureNavigationOpen(other)
				await other.locator('[data-cy="navigationContextItem"]').first().waitFor({ timeout: 30000 })
				await applicationsMenu(other, 'Import an application')
				const modal = other.locator('[data-cy="importApplicationFileModal"]')
				await modal.locator('[data-cy="importApplicationFileInput"]').setInputFiles(file)
				await expect(modal.locator('[data-cy="importApplicationFilePreview"]')).toContainText(useCase.mainTableSlug)
				await modal.locator('[data-cy="importApplicationFileSubmit"]').click()

				await expect(other).toHaveURL(/#\/application\/\d+/, { timeout: 30000 })
				const copyId = Number(/#\/application\/(\d+)/.exec(other.url())![1])
				expect(copyId).not.toBe(journey.appId)
				await expect(other.getByRole('heading', { name: journey.name, level: 1 })).toBeVisible()
				await expect(other.locator('[data-cy="contextPageBar"]').getByText(useCase.formPage, { exact: true })).toBeVisible()
				journey.copies.push({ owner: journey.user, appId: copyId })
				await other.context().close()
			})

			test('the copy on another account holds the rows of the original', async ({ baseURL }) => {
				test.fail(true, '#1369: an import on the same instance keeps the row uuids of the original and inserts no rows')
				const builder = await Account.open(baseURL, journey.builder)
				const archive = await builder.request.get(`/ocs/v2.php/apps/tables/api/2/applications/${journey.appId}/archive`, { headers: builder.headers() })
				expect(archive.ok()).toBe(true)
				await builder.close()

				const other = await Account.open(baseURL, journey.user)
				const imported = await other.request.post('/ocs/v2.php/apps/tables/api/2/archive/import?format=json', {
					headers: other.headers(),
					multipart: { archive: { name: 'application.tablesapp', mimeType: 'application/vnd.nextcloud.tables.app+zip', buffer: await archive.body() } },
				})
				expect(imported.ok()).toBe(true)
				const copyId: number = (await imported.json()).ocs.data.context
				journey.copies.push({ owner: journey.user, appId: copyId })
				const app = await other.ocs('GET', `/applications/${copyId}`)
				const tables = await other.ocs('GET', '/tables')
				await other.close()
				const ids = Object.values(app.nodes as Record<string, { node_id: number, node_type: number }>).filter(n => n.node_type === 0).map(n => n.node_id)
				const main = (tables as { id: number, title: string, rowsCount: number }[]).find(t => ids.includes(t.id) && t.title === useCase.mainTable)
				expect(main?.rowsCount, 'rows in the copied main table').toBeGreaterThan(0)
			})
		})
	}
}
