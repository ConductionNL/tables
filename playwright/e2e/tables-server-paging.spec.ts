/*!
 * SPDX-FileCopyrightText: 2026 Nextcloud GmbH and Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

import { type APIRequestContext } from '@playwright/test'
import { test, expect } from '../support/fixtures'
import { ocsRequest } from '../support/api'

const THRESHOLD_URL = '/ocs/v2.php/apps/provisioning_api/api/v1/config/apps/tables/rowsPagingThreshold'
const ADMIN = { Authorization: 'Basic ' + Buffer.from('admin:admin').toString('base64'), 'OCS-APIRequest': 'true' }

async function setThreshold(request: APIRequestContext, value: number) {
	const res = await request.post(THRESHOLD_URL, { headers: ADMIN, form: { value: String(value) } })
	expect(res.ok()).toBe(true)
}

test.describe('Server-side paging in the table view', () => {
	test.afterEach(async ({ request }) => {
		await request.delete(THRESHOLD_URL, { headers: ADMIN })
	})

	test('A table above the threshold reads one page at a time with one pager and searches on the server', async ({ userPage: { page, user }, request }) => {
		test.slow()
		await setThreshold(request, 50)
		const table = (await (await ocsRequest(page.request, user, { method: 'POST', url: '/index.php/apps/tables/api/1/tables', data: { title: 'paged table' } })).json()).id
		const columnId = (await (await ocsRequest(page.request, user, {
			method: 'POST',
			url: `/index.php/apps/tables/api/1/tables/${table}/columns`,
			data: { title: 'Name', type: 'text', subtype: 'line', mandatory: false },
		})).json()).id
		for (let index = 1; index <= 55; index++) {
			await ocsRequest(page.request, user, {
				method: 'POST',
				url: `/index.php/apps/tables/api/1/tables/${table}/rows`,
				data: { data: { [columnId]: `Paged row ${String(index).padStart(2, '0')}` } },
			})
		}

		const firstPage = page.waitForResponse(r => /\/api\/2\/tables\/\d+\/rows\?/.test(r.url()) && r.url().includes('page=1'))
		await page.goto(`/index.php/apps/tables/#/table/${table}`)
		expect((await firstPage).ok()).toBe(true)

		const rows = page.locator('[data-cy="customTableRow"]')
		await expect(rows).toHaveCount(50, { timeout: 30000 })
		const pager = page.locator('[data-cy="tableServerPager"]')
		await expect(pager).toHaveCount(1)
		await expect(pager).toContainText('Page 1 of 2, 55 rows')
		await expect(pager.getByRole('button', { name: 'Previous page' })).toBeDisabled()

		const secondPage = page.waitForResponse(r => /\/rows\?/.test(r.url()) && r.url().includes('page=2'))
		await pager.getByRole('button', { name: 'Next page' }).click()
		expect((await secondPage).ok()).toBe(true)
		await expect(rows).toHaveCount(5)
		await expect(pager).toContainText('Page 2 of 2, 55 rows')

		// With the keyboard only: the focus stays in the pager on the page it moved to.
		// Page 1 was read already, so the row store answers it without a request.
		let pageRequested = false
		const watchPages = (r: { url(): string }) => {
			if (/\/rows\?/.test(r.url())) {
				pageRequested = true
			}
		}
		page.on('request', watchPages)
		await pager.getByRole('button', { name: 'Page 1' }).focus()
		await page.keyboard.press('Enter')
		await expect(rows).toHaveCount(50)
		await expect(pager.getByRole('button', { name: 'Page 1' })).toHaveAttribute('aria-current', 'page')
		await expect(pager.getByRole('button', { name: 'Page 1' })).toBeFocused()
		page.off('request', watchPages)
		expect(pageRequested).toBe(false)

		const searched = page.waitForResponse(r => /\/rows\?/.test(r.url()) && r.url().includes('search=Paged+row+1'))
		await page.getByRole('textbox', { name: 'Search in paged table' }).fill('Paged row 1')
		expect((await searched).ok()).toBe(true)
		await expect(rows).toHaveCount(10)
	})

	test('A table at or below the threshold loads every row as before', async ({ userPage: { page, user }, request }) => {
		await setThreshold(request, 50)
		const table = (await (await ocsRequest(page.request, user, { method: 'POST', url: '/index.php/apps/tables/api/1/tables', data: { title: 'small table' } })).json()).id
		let listingCalled = false
		page.on('request', r => {
			if (/\/api\/2\/tables\/\d+\/rows\?/.test(r.url())) {
				listingCalled = true
			}
		})
		await page.goto(`/index.php/apps/tables/#/table/${table}`)
		await expect(page.getByText('small table').first()).toBeVisible({ timeout: 30000 })
		await expect(page.locator('[data-cy="tableServerPager"]')).toHaveCount(0)
		expect(listingCalled).toBe(false)
	})
})
