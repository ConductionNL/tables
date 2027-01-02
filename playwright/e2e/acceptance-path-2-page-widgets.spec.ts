/*!
 * SPDX-FileCopyrightText: 2026 Nextcloud GmbH and Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

import { type APIRequestContext, type Locator, type Page } from '@playwright/test'
import { test, expect } from '../support/fixtures'
import { createRandomUser, ocsRequest, type TestUser } from '../support/api'
import { login } from '../support/login'
import { expectNoSidewaysScroll, expectSidewaysCheckCanFail } from '../support/layout'

// Acceptance path 2: add pages and design a page with widgets, configuring each one in the
// widget dialog. It covers the header, text, data, tables, number and gauge widgets; the other
// widget types have specs of their own. Each test seeds its own table and application.

test.use({ viewport: { width: 1600, height: 1000 } })

const API = '/ocs/v2.php/apps/tables/api/2'

function basicAuth(user: TestUser) {
	return 'Basic ' + Buffer.from(`${user.userId}:${user.password}`).toString('base64')
}

async function data(request: APIRequestContext, user: TestUser, method: string, url: string, body?: Record<string, unknown>) {
	const res = await ocsRequest(request, user, { method, url: `${API}${url}${url.includes('?') ? '&' : '?'}format=json`, data: body })
	return (await res.json()).ocs.data
}

async function seedApplication(request: APIRequestContext, user: TestUser, name: string) {
	const tableId = (await data(request, user, 'POST', '/tables', { title: name + ' table' })).id
	const priceColumn = await data(request, user, 'POST', '/columns/number', { baseNodeId: tableId, baseNodeType: 'table', title: 'Price' })
	const price = priceColumn.id
	// The widget dialog stores the column it picks by its technical name
	const priceName = priceColumn.technicalName || String(price)
	for (const value of [3, 4, 5]) {
		await data(request, user, 'POST', `/tables/${tableId}/rows`, { data: { [price]: value } })
	}
	const contextId = (await data(request, user, 'POST', '/contexts', { name, iconName: 'star', description: '', nodes: [{ id: tableId, type: 0, permissions: 1 }] })).id
	return { tableId, contextId, price, priceName, tableTitle: name + ' table' }
}

async function pick(page: Page, scope: Locator, selectCy: string, option: string) {
	await scope.locator(`[data-cy="${selectCy}"] input`).click()
	await page.getByRole('option', { name: option, exact: true }).click()
}

async function addWidget(page: Page, type: string, configure: (dialog: Locator) => Promise<void>) {
	await page.locator('[data-cy="gridPageAddWidget"]').click()
	const dialog = page.locator('[data-cy="addWidgetModal"]')
	await expect(dialog).toBeVisible()
	await pick(page, dialog, 'addWidgetType', type)
	await configure(dialog)
	await dialog.locator('[data-cy="addWidgetSubmit"]').click()
	await expect(dialog).toBeHidden()
}

async function pickSource(page: Page, dialog: Locator, tableTitle: string) {
	await dialog.locator('[data-cy="addWidgetNode"] input').click()
	await page.getByRole('option', { name: tableTitle, exact: true }).click()
}

function widget(page: Page, title: string) {
	return page.locator('[data-cy="gridWidget"]', { has: page.locator('h3', { hasText: title }) })
}

test.describe('Acceptance path 2: pages designed with widgets', () => {
	test('The owner adds a page and configures a header, text, data, tables, number and gauge widget on it', async ({ userPage: { page, user } }) => {
		const { contextId, priceName, tableTitle } = await seedApplication(page.request, user, 'path2 widgets')
		await page.goto(`/index.php/apps/tables/app/${contextId}`)
		await expect(page.locator('[data-cy="contextPageBar"]')).toBeVisible({ timeout: 30000 })

		await page.locator('[data-cy="contextPageAdd"]').click()
		const pageForm = page.locator('[data-cy="contextPageForm"]')
		await pageForm.getByRole('textbox', { name: 'Title' }).fill('Dashboard')
		await page.locator('[data-cy="contextPageSubmit"]').click()
		await expect(page.locator('[data-cy="contextPageLink"]', { hasText: 'Dashboard' })).toHaveAttribute('aria-selected', 'true')

		await expect(page.locator('[data-cy="gridPageTitle"]')).toHaveText('Dashboard', { timeout: 30000 })
		// A click before the page is ready does nothing, so it is tried again while edit mode has not opened
		await expect(async () => {
			const edit = page.locator('[data-cy="gridPageEdit"]')
			if (await edit.isVisible()) {
				await edit.click({ timeout: 2000 })
			}
			await expect(page.locator('[data-cy="gridPageAddWidget"]')).toBeVisible({ timeout: 2000 })
		}).toPass({ timeout: 30000 })
		await addWidget(page, 'Header', async dialog => {
			await dialog.locator('[data-cy="widgetFieldHeading"] input').fill('Sales at a glance')
			await dialog.locator('[data-cy="widgetFieldSubheading"] input').fill('Updated live')
			await pick(page, dialog, 'widgetFieldTextAlign', 'Centered')
		})
		await addWidget(page, 'Text', async dialog => {
			await dialog.getByRole('textbox', { name: 'Title', exact: true }).fill('Read me')
			await dialog.locator('[data-cy="widgetFieldText"] textarea').fill('Prices include tax.')
		})
		await addWidget(page, 'Table or view', async dialog => {
			await pickSource(page, dialog, tableTitle)
			await dialog.getByRole('textbox', { name: 'Title', exact: true }).fill('All prices')
			await pick(page, dialog, 'widgetFieldPageSize', '10')
		})
		await addWidget(page, 'Tables and views', async dialog => {
			await dialog.getByRole('textbox', { name: 'Title', exact: true }).fill('Sources')
		})
		await addWidget(page, 'Number', async dialog => {
			await pickSource(page, dialog, tableTitle)
			await dialog.getByRole('textbox', { name: 'Title', exact: true }).fill('Total price')
			await pick(page, dialog, 'widgetFieldAggregate', 'Sum')
			await pick(page, dialog, 'widgetFieldField', 'Price')
		})
		await addWidget(page, 'Gauge', async dialog => {
			await pickSource(page, dialog, tableTitle)
			await dialog.getByRole('textbox', { name: 'Title', exact: true }).fill('Toward target')
			await pick(page, dialog, 'widgetFieldAggregate', 'Sum')
			await pick(page, dialog, 'widgetFieldField', 'Price')
			await dialog.locator('[data-cy="widgetFieldTarget"] input').fill('24')
		})

		const saved = page.waitForResponse(r => /\/pages\/\d+/.test(r.url()) && r.request().method() === 'PATCH')
		await page.locator('[data-cy="gridPageSave"]').click()
		expect((await saved).ok()).toBe(true)

		await page.reload()
		await expect(page.locator('[data-cy="gridPage"]')).toBeVisible({ timeout: 30000 })
		await expect(page.getByText('Sales at a glance')).toBeVisible()
		await expect(page.getByText('Updated live')).toBeVisible()
		await expect(widget(page, 'Read me').getByText('Prices include tax.')).toBeVisible()
		// Three rows fit on one page of ten, so the list shows them without a pager
		await expect(widget(page, 'All prices').getByRole('row')).toHaveCount(4, { timeout: 30000 })
		await expect(widget(page, 'All prices').locator('[data-cy="dataWidgetPager"]')).toHaveCount(0)
		await expect(widget(page, 'Sources').getByRole('heading', { name: tableTitle })).toBeVisible({ timeout: 30000 })
		await expect(widget(page, 'Total price').locator('[data-cy="statWidgetValue"]')).toHaveText('12', { timeout: 30000 })
		await expect(widget(page, 'Toward target').locator('[data-cy="statWidgetValue"]')).toHaveText('12', { timeout: 30000 })
		await expect(widget(page, 'Toward target').getByText('of 24')).toBeVisible()

		// Every widget keeps the settings chosen in the dialog
		const pages = Object.values((await data(page.request, user, 'GET', `/contexts/${contextId}`)).pages as Record<string, { title: string, id: number }>)
		const dashboard = pages.find(entry => entry.title === 'Dashboard')!
		const stored = await data(page.request, user, 'GET', `/contexts/${contextId}/pages/${dashboard.id}`)
		const byType = Object.fromEntries((stored.widgets as Array<{ type: string, settings: Record<string, unknown> }>).map(w => [w.type, w.settings]))
		expect(byType.header).toMatchObject({ heading: 'Sales at a glance', textAlign: 'center' })
		expect(byType.data).toMatchObject({ pageSize: '10' })
		expect(byType.stat).toMatchObject({ aggregate: 'sum', field: priceName })
		expect(byType.gauge).toMatchObject({ aggregate: 'sum', target: 24 })
	})

	test('A reader sees the designed page but cannot add a page or save widgets', async ({ userPage: { page, user }, browser, baseURL, request }) => {
		const reader = await createRandomUser(request)
		const { contextId } = await seedApplication(page.request, user, 'path2 reader')
		const pageId = (await data(page.request, user, 'POST', `/contexts/${contextId}/pages`, { title: 'Designed' })).id
		await data(page.request, user, 'PATCH', `/contexts/${contextId}/pages/${pageId}`, {
			version: 0,
			widgets: [{ type: 'header', gridX: 0, gridY: 0, gridWidth: 12, gridHeight: 2, settings: { heading: 'For everyone' } }],
		})
		await ocsRequest(page.request, user, {
			method: 'POST',
			url: '/index.php/apps/tables/api/1/shares',
			data: { nodeId: contextId, nodeType: 'context', receiver: reader.userId, receiverType: 'user', permissionRead: true, displayMode: 2 },
		})

		const readerContext = await browser.newContext({ baseURL, viewport: { width: 1600, height: 1000 } })
		const readerPage = await readerContext.newPage()
		await login(readerPage, reader)
		await readerPage.goto(`/index.php/apps/tables/#/application/${contextId}/page/${pageId}`)
		await expect(readerPage.getByText('For everyone')).toBeVisible({ timeout: 30000 })
		await expect(readerPage.locator('[data-cy="gridPageEdit"]')).toHaveCount(0)
		await expect(readerPage.locator('[data-cy="contextPageAdd"]')).toHaveCount(0)

		const writes: Array<{ method: string, url: string, data: Record<string, unknown> }> = [
			{ method: 'POST', url: `${API}/contexts/${contextId}/pages?format=json`, data: { title: 'Mine' } },
			{ method: 'PATCH', url: `${API}/contexts/${contextId}/pages/${pageId}?format=json`, data: { widgets: [{ type: 'text', gridX: 0, gridY: 0, gridWidth: 4, gridHeight: 2, settings: { text: 'x' } }] } },
		]
		for (const write of writes) {
			const response = await readerPage.request.fetch(write.url, {
				method: write.method,
				headers: { 'OCS-APIRequest': 'true', 'Content-Type': 'application/json', Authorization: basicAuth(reader) },
				data: write.data,
			})
			expect(response.status(), `${write.method} ${write.url} as a reader`).toBe(403)
		}

		// Nothing the reader tried changed the application: no page was added and the widgets stay
		const pages = Object.values((await data(page.request, user, 'GET', `/contexts/${contextId}`)).pages as Record<string, { title: string }>)
		expect(pages.map(entry => entry.title)).not.toContain('Mine')
		const stored = await data(page.request, user, 'GET', `/contexts/${contextId}/pages/${pageId}`)
		expect((stored.widgets as Array<{ type: string, settings: Record<string, unknown> }>).map(w => [w.type, w.settings.heading])).toEqual([['header', 'For everyone']])
		await readerContext.close()
	})

	test('At 360 px a designed page shows its widgets with nothing cut off and no sideways scroll', async ({ userPage: { page, user }, browser, baseURL }) => {
		const { contextId, price } = await seedApplication(page.request, user, 'path2 narrow')
		const nodeRelId = Number(Object.keys((await data(page.request, user, 'GET', `/contexts/${contextId}`)).nodes)[0])
		const pageId = (await data(page.request, user, 'POST', `/contexts/${contextId}/pages`, { title: 'Narrow' })).id
		await data(page.request, user, 'PATCH', `/contexts/${contextId}/pages/${pageId}`, {
			version: 0,
			widgets: [
				{ type: 'header', gridX: 0, gridY: 0, gridWidth: 12, gridHeight: 2, settings: { heading: 'Narrow heading' } },
				{ type: 'text', title: 'Narrow note', gridX: 0, gridY: 2, gridWidth: 6, gridHeight: 2, settings: { text: 'Fits the phone.' } },
				{ type: 'stat', title: 'Narrow total', gridX: 6, gridY: 2, gridWidth: 6, gridHeight: 2, source: { nodeRelId }, settings: { aggregate: 'sum', field: String(price) } },
				{ type: 'data', title: 'Narrow list', gridX: 0, gridY: 4, gridWidth: 12, gridHeight: 5, source: { nodeRelId }, settings: { pageSize: '10' } },
			],
		})

		const narrowContext = await browser.newContext({ baseURL, viewport: { width: 360, height: 800 } })
		const narrow = await narrowContext.newPage()
		await login(narrow, user)
		await narrow.goto(`/index.php/apps/tables/#/application/${contextId}/page/${pageId}`)
		await expect(narrow.locator('[data-cy="statWidgetValue"]')).toHaveText('12', { timeout: 30000 })
		await expect(narrow.getByText('Fits the phone.')).toBeVisible()
		await expectNoSidewaysScroll(narrow)
		await expectSidewaysCheckCanFail(narrow)
		for (const title of ['Narrow note', 'Narrow total', 'Narrow list']) {
			const box = await widget(narrow, title).boundingBox()
			expect(box, `${title} is laid out`).not.toBeNull()
			expect(box!.x).toBeGreaterThanOrEqual(0)
			expect(box!.x + box!.width, `${title} is cut off`).toBeLessThanOrEqual(361)
		}
		await narrowContext.close()
	})

	test('At 360 px the pager of a data widget with more than seven pages fits the widget', async ({ userPage: { page, user }, browser, baseURL }) => {
		const { contextId, tableId, price } = await seedApplication(page.request, user, 'path2 pager')
		for (let value = 6; value <= 80; value++) {
			await data(page.request, user, 'POST', `/tables/${tableId}/rows`, { data: { [price]: value } })
		}
		const nodeRelId = Number(Object.keys((await data(page.request, user, 'GET', `/contexts/${contextId}`)).nodes)[0])
		const pageId = (await data(page.request, user, 'POST', `/contexts/${contextId}/pages`, { title: 'Pager' })).id
		await data(page.request, user, 'PATCH', `/contexts/${contextId}/pages/${pageId}`, {
			version: 0,
			widgets: [{ type: 'data', title: 'Many rows', gridX: 0, gridY: 0, gridWidth: 12, gridHeight: 8, source: { nodeRelId }, settings: { pageSize: '10' } }],
		})

		const narrowContext = await browser.newContext({ baseURL, viewport: { width: 360, height: 800 } })
		const narrow = await narrowContext.newPage()
		await login(narrow, user)
		await narrow.goto(`/index.php/apps/tables/#/application/${contextId}/page/${pageId}`)
		const pager = widget(narrow, 'Many rows').locator('[data-cy="dataWidgetPager"]')
		await expect(pager).toContainText('Page 1 of 8, 78 rows', { timeout: 30000 })
		await expect(pager.getByRole('button', { name: 'Page 8' })).toBeVisible()
		await expectNoSidewaysScroll(narrow)
		// The pager wraps its buttons instead of growing past the widget, which would scroll it
		const nav = pager.locator('nav')
		expect(await nav.evaluate(element => element.scrollWidth - element.clientWidth), 'the pager overflows').toBeLessThanOrEqual(0)
		const widgetBox = (await widget(narrow, 'Many rows').boundingBox())!
		for (const button of await pager.getByRole('button').all()) {
			const box = (await button.boundingBox())!
			expect(box.x + box.width, 'a pager button is cut off').toBeLessThanOrEqual(widgetBox.x + widgetBox.width + 1)
		}
		await narrowContext.close()
	})
})
