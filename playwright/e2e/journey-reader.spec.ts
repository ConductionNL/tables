/*!
 * SPDX-FileCopyrightText: 2026 Nextcloud GmbH and Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

import { test, expect } from '@playwright/test'
import {
	USE_CASES,
	createAccount,
	WIDTHS,
	deleteJourney,
	expectNoHorizontalScroll,
	openApplication,
	openPage,
	openRowFromList,
	setUpJourney,
	signIn,
	type JourneyApplication,
} from '../support/journeys'

// The reader journey of every use case (tests/COVERAGE.md, journeys J6 and J7): an
// account the application is shared with read only, outside the group a page is
// limited to, and an account the application is not shared with.

for (const useCase of USE_CASES) {
	for (const width of WIDTHS) {
		test.describe(`${useCase.name}, reader at ${width} px`, () => {
			test.describe.configure({ mode: 'default' })
			let journey: JourneyApplication

			test.beforeAll(async () => {
				const testInfo = test.info()
				testInfo.setTimeout(300000)
				journey = await setUpJourney(testInfo.project.use.baseURL, useCase, `reader ${width} ${Date.now()}`)
			})

			test.afterAll(async () => {
				const testInfo = test.info()
				await deleteJourney(testInfo.project.use.baseURL, journey)
			})

			test('sees the Home page without a way to change it', async ({ browser, baseURL }) => {
				const page = await signIn(browser, baseURL, journey.reader, width)
				await openApplication(page, journey.appId)
				for (const widget of useCase.startWidgets) {
					await expect(page.locator(`[data-cy="${widget}"]`).first(), `the ${widget} of the example`).toBeVisible({ timeout: 30000 })
				}
				await expect(page.locator('[data-cy="gridPageEdit"]')).toHaveCount(0)
				await expect(page.locator('[data-cy="contextPageAdd"]')).toHaveCount(0)
				await expect(page.locator('[data-cy="createRowBtn"]')).toHaveCount(0)
				await expectNoHorizontalScroll(page)
				await page.context().close()
			})

			test('does not see the page limited to a group, also not at its address', async ({ browser, baseURL }) => {
				const page = await signIn(browser, baseURL, journey.reader, width)
				await openApplication(page, journey.appId)
				await expect(page.locator('[data-cy="contextPageBar"]').getByText(useCase.formPage, { exact: true })).toBeVisible()
				await expect(page.locator('[data-cy="contextPageBar"]').getByText('Team only', { exact: true })).toHaveCount(0)
				await page.goto(`/index.php/apps/tables/#/application/${journey.appId}/page/${journey.limitedPageId}`)
				await page.waitForLoadState('networkidle')
				await expect(page.locator('[data-cy="gridPageTitle"]', { hasText: 'Team only' })).toHaveCount(0)
				await page.context().close()
			})

			test('opens a row of the list read only', async ({ browser, baseURL }) => {
				test.fail(!!useCase.known.openFromList, `${useCase.known.openFromList}: a card opens an "Edit row" dialog with inputs for a reader`)
				const page = await signIn(browser, baseURL, journey.reader, width)
				await openRowFromList(page, useCase, journey)
				await expect(page.locator('[data-cy="detailPageRowTitle"]')).toHaveText(journey.mainRowTitle, { timeout: 15000 })
				await expect(page.getByRole('dialog', { name: 'Edit row' })).toHaveCount(0)
				await expect(page.locator('[data-cy="editRowBtn"]')).toHaveCount(0)
				await page.context().close()
			})

			test('is told on the form that it cannot be sent, before filling it in', async ({ browser, baseURL }) => {
				test.fail(true, '#1375: the form is offered to a reader and only refused at Submit')
				const page = await signIn(browser, baseURL, journey.reader, width)
				await openApplication(page, journey.appId)
				await openPage(page, useCase.formPage)
				await expect(page.locator('[data-cy="formPage"]')).toBeVisible({ timeout: 30000 })
				await expect(page.locator('[data-cy="formPage"]')).toContainText(/cannot|may not|not allowed|no permission/i, { timeout: 10000 })
				await page.context().close()
			})

			test('an account without a share is told the application cannot be found', async ({ browser, baseURL }) => {
				test.setTimeout(240000)
				const outsider = await createAccount(baseURL)
				const page = await signIn(browser, baseURL, outsider, width)
				await page.goto(`/index.php/apps/tables/#/application/${journey.appId}`)
				await expect(page.getByText('This application could not be found')).toBeVisible({ timeout: 30000 })
				await expect(page.getByText(journey.mainRowTitle)).toHaveCount(0)
				await page.context().close()
			})
		})
	}
}
