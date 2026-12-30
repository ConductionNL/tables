/*!
 * SPDX-FileCopyrightText: 2026 Nextcloud GmbH and Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

import { type APIRequestContext } from '@playwright/test'
import { test, expect } from '../support/fixtures'
import { ocsRequest, type TestUser } from '../support/api'

const API = '/ocs/v2.php/apps/tables/api/2'

type Example = {
	contextId: number
	pages: Record<string, number>
	tables: Record<string, number>
}

/**
 * Creates an application from a shipped example and reads its pages by slug.
 */
async function createExample(request: APIRequestContext, user: TestUser, slug: string): Promise<Example> {
	const created = await ocsRequest(request, user, { method: 'POST', url: `${API}/application-templates/${slug}?format=json`, data: {} })
	expect(created.ok()).toBe(true)
	const result = (await created.json()).ocs.data
	const context = (await (await ocsRequest(request, user, { method: 'GET', url: `${API}/contexts/${result.context}?format=json` })).json()).ocs.data
	const pages: Record<string, number> = {}
	for (const page of Object.values(context.pages) as Array<{ id: number, slug: string }>) {
		pages[page.slug] = page.id
	}
	return { contextId: result.context, pages, tables: result.tables }
}

/**
 * The case types table of the example, whose slug was written with a dash before.
 */
function caseTypesTable(example: Example): number {
	return example.tables.case_types ?? example.tables['case-types']
}

async function columnsByTitle(request: APIRequestContext, user: TestUser, tableId: number): Promise<Record<string, { id: number, selectionDefault?: string }>> {
	const columns = await (await ocsRequest(request, user, { method: 'GET', url: `/index.php/apps/tables/api/1/tables/${tableId}/columns` })).json()
	return Object.fromEntries(columns.map(column => [column.title, column]))
}

test.describe('An example application keeps the user inside the application', () => {
	test('Search in a list over every column type shows the matching rows', async ({ userPage: { page, user } }) => {
		const example = await createExample(page.request, user, 'case-management')
		const errors: string[] = []
		page.on('pageerror', error => errors.push(error.message))
		page.on('console', message => { if (message.type() === 'error') errors.push(message.text()) })

		await page.goto(`/index.php/apps/tables/#/application/${example.contextId}`)
		const search = page.getByRole('textbox', { name: 'Search' }).first()
		await expect(search).toBeVisible({ timeout: 30000 })
		await search.fill('Kerkstraat')
		await expect(page.getByText('Noise from the night shop on Kerkstraat')).toBeVisible()
		await expect(page.getByText('Terrace permit for Café De Brug')).toHaveCount(0)
		await expect(search).toBeVisible()
		expect(errors.filter(error => error.includes('toLowerCase'))).toEqual([])
	})

	test('A submitted form opens the new row on the detail page and stores the defaults the form does not ask', async ({ userPage: { page, user } }) => {
		const example = await createExample(page.request, user, 'case-management')
		const columns = await columnsByTitle(page.request, user, example.tables.cases)

		await page.goto(`/index.php/apps/tables/#/application/${example.contextId}/page/${example.pages.new_case}`)
		await page.locator('[data-cy="Title"] input').fill('Broken street light')
		const submit = page.locator('[data-cy="formPageSubmit"]')
		while (await submit.count() === 0) {
			await page.locator('[data-cy="formPageNext"]').click()
		}
		await submit.click()

		await expect(page).toHaveURL(new RegExp(`#/application/${example.contextId}/page/${example.pages.case}/row/\\d+$`))
		const rowId = Number(page.url().split('/').pop())
		await expect(page.locator('[data-cy="detailPageRowTitle"]')).toContainText('Broken street light')

		const row = (await (await ocsRequest(page.request, user, { method: 'GET', url: `${API}/tables/${example.tables.cases}/rows/${rowId}?format=json` })).json()).ocs.data
		const status = row.data.find(cell => cell.columnId === columns.Status.id)
		expect(String(status?.value)).toBe(String(columns.Status.selectionDefault))
	})

	test('A detail page shows the fields of its row and reads it from its own table only', async ({ userPage: { page, user } }) => {
		const example = await createExample(page.request, user, 'case-management')
		const cases = (await (await ocsRequest(page.request, user, { method: 'GET', url: `/index.php/apps/tables/api/1/tables/${example.tables.cases}/rows` })).json())
		const caseTypes = (await (await ocsRequest(page.request, user, { method: 'GET', url: `/index.php/apps/tables/api/1/tables/${caseTypesTable(example)}/rows` })).json())
		const rowReads: string[] = []
		page.on('request', request => {
			const match = request.url().match(/api\/2\/tables\/(\d+)\/rows\/(\d+)/)
			if (match) {
				rowReads.push(match[1] + ':' + match[2])
			}
		})

		await page.goto(`/index.php/apps/tables/#/application/${example.contextId}/page/${example.pages.case}/row/${cases[0].id}`)
		await expect(page.locator('[data-cy="rowWidget"]').first()).toBeVisible({ timeout: 30000 })
		await expect(page.locator('[data-cy="dataWidgetPager"]')).toHaveCount(0)
		await expect(page.getByRole('button', { name: 'Create row' })).toHaveCount(0)

		await page.goto(`/index.php/apps/tables/#/application/${example.contextId}/page/${example.pages.case_type}/row/${caseTypes[0].id}`)
		await expect(page.locator('[data-cy="relatedRow"]').first()).toBeVisible({ timeout: 30000 })
		expect(rowReads.filter(read => read !== `${example.tables.cases}:${cases[0].id}` && read !== `${caseTypesTable(example)}:${caseTypes[0].id}`)).toEqual([])
	})

	test('A related row opens on the detail page of its own table', async ({ userPage: { page, user } }) => {
		const example = await createExample(page.request, user, 'case-management')
		const caseTypes = (await (await ocsRequest(page.request, user, { method: 'GET', url: `/index.php/apps/tables/api/1/tables/${caseTypesTable(example)}/rows` })).json())

		await page.goto(`/index.php/apps/tables/#/application/${example.contextId}/page/${example.pages.case_type}/row/${caseTypes[0].id}`)
		const related = page.locator('[data-cy="relatedRow"]').first()
		await expect(related).toBeVisible({ timeout: 30000 })
		const link = related.locator('a').first()
		await expect(link).toHaveAttribute('href', new RegExp(`#/application/${example.contextId}/page/${example.pages.case}/row/\\d+$`))
		await link.click()
		await expect(page).toHaveURL(new RegExp(`#/application/${example.contextId}/page/${example.pages.case}/row/\\d+$`))
		await expect(page.locator('[data-cy="rowWidget"]').first()).toBeVisible()
	})
})
