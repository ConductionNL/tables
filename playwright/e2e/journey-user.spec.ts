/*!
 * SPDX-FileCopyrightText: 2026 Nextcloud GmbH and Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

import { test, expect, type Page } from '@playwright/test'
import {
	USE_CASES,
	WIDTHS,
	deleteJourney,
	expectNoHorizontalScroll,
	openApplication,
	openPage,
	openRowFromList,
	rowsOf,
	setUpJourney,
	signIn,
	type JourneyApplication,
	type UseCase,
} from '../support/journeys'

// The user journey of every use case (tests/COVERAGE.md, journey J5): a member of the
// group the application is shared with reads the Home page, fills in the form, opens
// rows on their detail page, searches, and follows related rows.

async function submitForm(page: Page, useCase: UseCase, journey: JourneyApplication, title: string) {
	await openApplication(page, journey.appId)
	await openPage(page, useCase.formPage)
	await expect(page.locator('[data-cy="formPage"] form')).toBeVisible({ timeout: 30000 })
	await page.locator(`[data-cy="${useCase.titleField}"] input`).fill(title)
	while (await page.locator('[data-cy="formPageNext"]').isVisible()) {
		await page.locator('[data-cy="formPageNext"]').click()
	}
	await page.locator('[data-cy="formPageSubmit"]').click()
}

for (const useCase of USE_CASES) {
	for (const width of WIDTHS) {
		test.describe(`${useCase.name}, user at ${width} px`, () => {
			test.describe.configure({ mode: 'default' })
			let journey: JourneyApplication

			test.beforeAll(async () => {
				const testInfo = test.info()
				testInfo.setTimeout(300000)
				journey = await setUpJourney(testInfo.project.use.baseURL, useCase, `user ${width} ${Date.now()}`)
			})

			test.afterAll(async () => {
				const testInfo = test.info()
				await deleteJourney(testInfo.project.use.baseURL, journey)
			})

			test('sees the figure, the chart and the list on the Home page', async ({ browser, baseURL }) => {
				const page = await signIn(browser, baseURL, journey.user, width)
				await openApplication(page, journey.appId)
				await expect(page.locator('[data-cy="statWidgetValue"]').first()).toHaveText(/\d/, { timeout: 30000 })
				await expect(page.locator('[data-cy="chartWidget"]').first()).toBeVisible()
				const list = useCase.listWidget === 'cardgrid' ? page.locator('[data-cy="cardGridCard"]') : page.locator('tr')
				await expect(list.filter({ hasText: journey.mainRowTitle })).toBeVisible()
				await expect(page.locator('[data-cy="contextPageBar"]').getByText('Team only', { exact: true })).toBeVisible()
				await expectNoHorizontalScroll(page)
				await page.context().close()
			})

			test('fills in the form, and the row is stored', async ({ browser, baseURL }) => {
				const page = await signIn(browser, baseURL, journey.user, width)
				const title = `Form ${width} ${Date.now()}`
				await submitForm(page, useCase, journey, title)
				await expect.poll(async () => (await rowsOf(baseURL, journey.user, journey.mainTableId, title)).length, { timeout: 15000 }).toBe(1)
				await page.context().close()
			})

			test('after the form, the new row opens on its detail page', async ({ browser, baseURL }) => {
				const page = await signIn(browser, baseURL, journey.user, width)
				const title = `Form open ${width} ${Date.now()}`
				await submitForm(page, useCase, journey, title)
				await expect(page).toHaveURL(new RegExp(`#/application/${journey.appId}/page/${journey.pages[useCase.detailPage]}/row/\\d+$`), { timeout: 15000 })
				await expect(page.locator('[data-cy="detailPageRowTitle"]')).toHaveText(title)
				await page.context().close()
			})

			test('opens a row of the list on its detail page', async ({ browser, baseURL }) => {
				test.fail(!!useCase.known.openFromList, `${useCase.known.openFromList}: a card opens the row dialog instead of the detail page`)
				const page = await signIn(browser, baseURL, journey.user, width)
				await openRowFromList(page, useCase, journey)
				await expect(page).toHaveURL(new RegExp(`#/application/${journey.appId}/page/${journey.pages[useCase.detailPage]}/row/${journey.mainRowId}$`), { timeout: 15000 })
				await expect(page.locator('[data-cy="detailPageRowTitle"]')).toHaveText(journey.mainRowTitle)
				await expectNoHorizontalScroll(page)
				await page.context().close()
			})

			test('searches the rows of the main table', async ({ browser, baseURL }) => {
				test.fail(!!useCase.known.search, `${useCase.known.search}: search in this table blanks the list`)
				const page = await signIn(browser, baseURL, journey.user, width)
				await page.goto(`/index.php/apps/tables/#/table/${journey.mainTableId}`)
				const search = page.getByRole('textbox', { name: /search/i }).or(page.getByPlaceholder('Search')).first()
				await search.fill(journey.mainRowTitle)
				await expect(page.locator('tr', { hasText: journey.mainRowTitle })).toBeVisible({ timeout: 15000 })
				await expect(search).toBeVisible()
				await page.context().close()
			})

			test('the detail page of a lookup row lists the rows that link to it', async ({ browser, baseURL }) => {
				const page = await signIn(browser, baseURL, journey.user, width)
				await openApplication(page, journey.appId, `/page/${journey.pages[useCase.lookupDetailPage]}/row/${journey.lookupRowId}`)
				const widget = page.locator('[data-cy="relatedRowsWidget"]')
				await expect(widget.locator('[data-cy="relatedRow"]', { hasText: journey.mainRowTitle })).toBeVisible({ timeout: 30000 })
				await page.context().close()
			})

			test('a related row opens on its detail page', async ({ browser, baseURL }) => {
				const page = await signIn(browser, baseURL, journey.user, width)
				await openApplication(page, journey.appId, `/page/${journey.pages[useCase.lookupDetailPage]}/row/${journey.lookupRowId}`)
				await page.locator('[data-cy="relatedRowsWidget"] [data-cy="relatedRow"]', { hasText: journey.mainRowTitle }).click()
				await expect(page).toHaveURL(new RegExp(`#/application/${journey.appId}/page/${journey.pages[useCase.detailPage]}/row/${journey.mainRowId}$`), { timeout: 15000 })
				await page.context().close()
			})
		})
	}
}
