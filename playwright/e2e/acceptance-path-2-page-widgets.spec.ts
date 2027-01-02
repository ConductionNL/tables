/*!
 * SPDX-FileCopyrightText: 2026 Nextcloud GmbH and Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

import { type APIRequestContext, type Locator, type Page } from '@playwright/test'
import { test, expect } from '../support/fixtures'
import { basicAuth, createRandomUser, fileId, ocsData, ocsRequest, TABLES_API as API, uploadFile, type TestUser } from '../support/api'
import { login } from '../support/login'
import { expectNoSidewaysScroll, expectSidewaysCheckCanFail } from '../support/layout'
import * as fs from 'fs'
import * as path from 'path'
import { fileURLToPath } from 'url'

const __dirname = path.dirname(fileURLToPath(import.meta.url))

// Acceptance path 2: add pages and design a page with widgets, configuring each one in the
// widget dialog. The dialog test covers the header, text, data, tables, number and gauge
// widgets; a second test puts every type of the widget registry on a page through the API,
// so a new type without coverage fails it. Each test seeds its own table and application.

test.use({ viewport: { width: 1600, height: 1000 } })

async function seedApplication(request: APIRequestContext, user: TestUser, name: string) {
	const tableId = (await ocsData(request, user, 'POST', '/tables', { title: name + ' table' })).id
	const priceColumn = await ocsData(request, user, 'POST', '/columns/number', { baseNodeId: tableId, baseNodeType: 'table', title: 'Price' })
	const price = priceColumn.id
	// The widget dialog stores the column it picks by its technical name
	const priceName = priceColumn.technicalName || String(price)
	for (const value of [3, 4, 5]) {
		await ocsData(request, user, 'POST', `/tables/${tableId}/rows`, { data: { [price]: value } })
	}
	const contextId = (await ocsData(request, user, 'POST', '/contexts', { name, iconName: 'star', description: '', nodes: [{ id: tableId, type: 0, permissions: 1 }] })).id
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

/**
 * The widget types the client can render, read from the widget registry: its type constants,
 * its lists of types, and the keys of its components. A line of the component map this does
 * not understand throws, so a new way of registering a type is not skipped silently.
 */
function registeredWidgetTypes(): string[] {
	const source = fs.readFileSync(path.join(__dirname, '../../src/modules/grid/widgetRegistry.js'), 'utf8')
	const constants = new Map([...source.matchAll(/export const (\w+) = '([^']+)'/g)].map(m => [m[1], m[2]]))
	const lists = new Map([...source.matchAll(/export const (\w+) = \[([^\]]*)\]/g)].map(m => [m[1], m[2]]))
	const resolveList = (name: string): string[] => (lists.get(name) ?? '').split(',').map(item => item.trim()).filter(Boolean).flatMap(item => {
		const spread = /^\.\.\.(\w+)$/.exec(item)
		if (spread) {
			return resolveList(spread[1])
		}
		const literal = /^'([^']+)'$/.exec(item)
		if (!literal) {
			throw new Error(`The widget registry lists ${item}, which this test cannot read`)
		}
		return [literal[1]]
	})
	const start = source.indexOf('const widgetComponents = {')
	const body = source.slice(start, source.indexOf('\n}', start)).split('\n').slice(1)
	return body.map(line => line.trim()).filter(Boolean).flatMap(line => {
		const key = /^\[(\w+)\]:/.exec(line)
		if (key && constants.has(key[1])) {
			return [constants.get(key[1])!]
		}
		const spread = /^\.\.\.Object\.fromEntries\((\w+)\.map\(/.exec(line)
		if (spread && lists.has(spread[1])) {
			return resolveList(spread[1])
		}
		throw new Error(`The widget registry has a line this test cannot read: ${line}`)
	})
}

interface WidgetField { type: string, default?: unknown, required?: boolean, requiredWhen?: { setting: string, in: unknown[] }, hint?: string, columnType?: string, mimeTypes?: string[], options?: Array<{ value: unknown }> }
interface WidgetType { type: string, hasSource: boolean, defaultHeight: number, settings: Record<string, WidgetField> }
interface SeededColumns { text: string, number: string, relation: string, selectionId: number, imageId: string, videoId: string }

/**
 * The least a widget of a type needs to be valid, read from the server's schema of the type:
 * each required setting, and each setting another setting makes required, gets its default
 * when that is set and otherwise a value of its type. A setting whose hint names a column
 * gets a column of the seeded table of the kind the hint names.
 */
function minimalSettings(widgetType: WidgetType, columns: SeededColumns): Record<string, unknown> {
	const settings: Record<string, unknown> = {}
	const isRequired = (field: WidgetField) => field.required === true
		|| (field.requiredWhen !== undefined && field.requiredWhen.in.includes(settings[field.requiredWhen.setting] ?? widgetType.settings[field.requiredWhen.setting]?.default))
	const valueOf = (key: string, field: WidgetField): unknown => {
		const hasDefault = field.default !== undefined && field.default !== null && field.default !== '' && !(Array.isArray(field.default) && field.default.length === 0)
		if (hasDefault) {
			return field.default
		}
		switch (field.type) {
		case 'string':
			if (/column/i.test(field.hint ?? '')) {
				if (/relation column/i.test(field.hint!)) {
					return columns.relation
				}
				return /number column/i.test(field.hint!) ? columns.number : columns.text
			}
			return 'Minimal ' + key
		case 'text':
			return 'Minimal ' + key
		case 'number':
			return 1
		case 'enum':
			return field.options?.[0]?.value
		case 'column':
			return field.columnType === 'selection' ? columns.selectionId : Number(columns.number)
		case 'stats':
			return [{ label: 'Rows', aggregate: field.options?.[0]?.value ?? 'count' }]
		case 'tabs':
			return [{ title: 'First tab' }]
		case 'file':
			return (field.mimeTypes ?? []).some(mime => mime.startsWith('video/')) ? columns.videoId : columns.imageId
		case 'link':
			return { kind: 'url', target: 'https://nextcloud.com' }
		case 'links':
			return [{ label: 'Nextcloud', link: { kind: 'url', target: 'https://nextcloud.com' } }]
		default:
			throw new Error(`Widget type ${widgetType.type} requires setting ${key} of type ${field.type}, which this test has no minimal value for`)
		}
	}
	// twice, so a setting made required by another one's value is filled as well
	for (let pass = 0; pass < 2; pass++) {
		for (const [key, field] of Object.entries(widgetType.settings)) {
			if (!(key in settings) && isRequired(field)) {
				settings[key] = valueOf(key, field)
			}
		}
	}
	return settings
}

/** What a widget shows when it cannot show its content. */
const WIDGET_ERROR = /could not|not available|cannot see it|in the widget settings|Try again|is not in the table or view/i

async function expectWidgetsWithoutError(page: Page, types: string[]) {
	const widgets = page.locator('[data-cy="gridWidget"]')
	await expect(widgets).toHaveCount(types.length, { timeout: 30000 })
	// every widget is scrolled into view and has loaded what it shows before any is judged
	for (let index = 0; index < types.length; index++) {
		await widgets.nth(index).scrollIntoViewIfNeeded()
	}
	await page.waitForLoadState('networkidle')
	for (const [index, type] of types.entries()) {
		const rendered = widgets.nth(index)
		await rendered.scrollIntoViewIfNeeded()
		await expect(rendered.locator('.grid-widget__unknown'), `${type} is a known type`).toHaveCount(0)
		await expect(rendered.locator('[data-cy$="LoadFailed"], [data-cy$="Broken"]'), `${type} loaded`).toHaveCount(0)
		await expect(rendered, `${type} shows no error`).not.toContainText(WIDGET_ERROR, { timeout: 10000 })
	}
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
		const pages = Object.values((await ocsData(page.request, user, 'GET', `/contexts/${contextId}`)).pages as Record<string, { title: string, id: number }>)
		const dashboard = pages.find(entry => entry.title === 'Dashboard')!
		const stored = await ocsData(page.request, user, 'GET', `/contexts/${contextId}/pages/${dashboard.id}`)
		const byType = Object.fromEntries((stored.widgets as Array<{ type: string, settings: Record<string, unknown> }>).map(w => [w.type, w.settings]))
		expect(byType.header).toMatchObject({ heading: 'Sales at a glance', textAlign: 'center' })
		expect(byType.data).toMatchObject({ pageSize: '10' })
		expect(byType.stat).toMatchObject({ aggregate: 'sum', field: priceName })
		expect(byType.gauge).toMatchObject({ aggregate: 'sum', target: 24 })
	})

	test('A reader sees the designed page but cannot add a page or save widgets', async ({ userPage: { page, user }, browser, baseURL, request }) => {
		const reader = await createRandomUser(request)
		const { contextId } = await seedApplication(page.request, user, 'path2 reader')
		const pageId = (await ocsData(page.request, user, 'POST', `/contexts/${contextId}/pages`, { title: 'Designed' })).id
		await ocsData(page.request, user, 'PATCH', `/contexts/${contextId}/pages/${pageId}`, {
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
		const pages = Object.values((await ocsData(page.request, user, 'GET', `/contexts/${contextId}`)).pages as Record<string, { title: string }>)
		expect(pages.map(entry => entry.title)).not.toContain('Mine')
		const stored = await ocsData(page.request, user, 'GET', `/contexts/${contextId}/pages/${pageId}`)
		expect((stored.widgets as Array<{ type: string, settings: Record<string, unknown> }>).map(w => [w.type, w.settings.heading])).toEqual([['header', 'For everyone']])
		await readerContext.close()
	})

	test('At 360 px a designed page shows its widgets with nothing cut off and no sideways scroll', async ({ userPage: { page, user }, browser, baseURL }) => {
		const { contextId, price } = await seedApplication(page.request, user, 'path2 narrow')
		const nodeRelId = Number(Object.keys((await ocsData(page.request, user, 'GET', `/contexts/${contextId}`)).nodes)[0])
		const pageId = (await ocsData(page.request, user, 'POST', `/contexts/${contextId}/pages`, { title: 'Narrow' })).id
		await ocsData(page.request, user, 'PATCH', `/contexts/${contextId}/pages/${pageId}`, {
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
			await ocsData(page.request, user, 'POST', `/tables/${tableId}/rows`, { data: { [price]: value } })
		}
		const nodeRelId = Number(Object.keys((await ocsData(page.request, user, 'GET', `/contexts/${contextId}`)).nodes)[0])
		const pageId = (await ocsData(page.request, user, 'POST', `/contexts/${contextId}/pages`, { title: 'Pager' })).id
		await ocsData(page.request, user, 'PATCH', `/contexts/${contextId}/pages/${pageId}`, {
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
	test('A page shows a widget of every registered type, each with the least settings the server asks for', async ({ userPage: { page, user } }) => {
		const registered = registeredWidgetTypes()
		const schema = (await ocsData(page.request, user, 'GET', '/widget-types')) as WidgetType[]
		const byType = new Map(schema.map(entry => [entry.type, entry]))
		expect([...registered].sort(), 'the client renders every type the server knows, and no other').toEqual([...byType.keys()].sort())

		const call = (method: string, route: string, body?: Record<string, unknown>) => ocsData(page.request, user, method, route, body)
		const customers = await call('POST', '/tables', { title: 'Every widget customers' })
		const customerName = await call('POST', '/columns/text', { baseNodeId: customers.id, baseNodeType: 'table', title: 'Customer name', subtype: 'line' })
		const acme = await call('POST', `/tables/${customers.id}/rows`, { data: { [customerName.id]: 'Acme' } })
		const orders = await call('POST', '/tables', { title: 'Every widget orders' })
		const title = await call('POST', '/columns/text', { baseNodeId: orders.id, baseNodeType: 'table', title: 'Order', subtype: 'line' })
		const amount = await call('POST', '/columns/number', { baseNodeId: orders.id, baseNodeType: 'table', title: 'Amount' })
		const stage = await call('POST', '/columns/selection', { baseNodeId: orders.id, baseNodeType: 'table', title: 'Stage', selectionOptions: JSON.stringify([{ id: 1, label: 'New' }, { id: 2, label: 'Done' }]) })
		const relation = await page.request.post('/index.php/apps/tables/api/1/columns', {
			headers: { Authorization: basicAuth(user) },
			data: { tableId: orders.id, title: 'Customer', type: 'relation', mandatory: false, customSettings: { relationType: 'table', targetId: customers.id, labelColumn: customerName.id } },
		})
		expect(relation.ok()).toBe(true)
		const customer = await relation.json()
		await call('POST', `/tables/${orders.id}/rows`, { data: { [title.id]: 'O-1', [amount.id]: 52, [stage.id]: 1, [customer.id]: acme.id } })

		await uploadFile(page.request, user, 'every-widget.jpeg', 'image/jpeg', fs.readFileSync(path.join(__dirname, '../fixtures/photo-test-1.jpeg')))
		await uploadFile(page.request, user, 'every-widget.mp4', 'video/mp4', fs.readFileSync(path.join(__dirname, '../fixtures/clip-test-1.mp4')))
		const columns: SeededColumns = {
			text: title.technicalName || String(title.id),
			number: amount.technicalName || String(amount.id),
			relation: customer.technicalName || String(customer.id),
			selectionId: stage.id,
			imageId: await fileId(page.request, user, 'every-widget.jpeg'),
			videoId: await fileId(page.request, user, 'every-widget.mp4'),
		}

		const context = await call('POST', '/contexts', { name: 'Every widget', iconName: 'star', description: '', nodes: [{ id: orders.id, type: 0, permissions: 15 }, { id: customers.id, type: 0, permissions: 15 }] })
		const nodes = (await call('GET', `/contexts/${context.id}`)).nodes as Record<string, { id: number, node_id: number }>
		const relOf = (tableId: number) => Object.values(nodes).find(node => node.node_id === tableId)!.id
		// The row and related rows widgets show the open row and the rows pointing at it, so they sit on the
		// detail page of the customers, opened on a customer; every other type sits on a grid page
		const detailTypes = registered.filter(type => type === 'row' || type === 'relatedrows')
		const gridTypes = registered.filter(type => !detailTypes.includes(type))
		const layout = (types: string[]) => {
			let y = 0
			return types.map(type => {
				const widgetType = byType.get(type)!
				const placed = {
					type,
					title: 'Widget ' + type,
					gridX: 0,
					gridY: y,
					gridWidth: 12,
					gridHeight: widgetType.defaultHeight,
					settings: minimalSettings(widgetType, columns),
					...(widgetType.hasSource ? { source: { nodeRelId: relOf(orders.id) } } : {}),
				}
				y += widgetType.defaultHeight
				return placed
			})
		}
		const gridPage = await call('POST', `/contexts/${context.id}/pages`, { title: 'Every widget' })
		const detailPage = await call('POST', `/applications/${context.id}/detail-pages`, { title: 'Customer', nodeRelId: relOf(customers.id) })
		for (const [pageId, types] of [[gridPage.id, gridTypes], [detailPage.id, detailTypes]] as Array<[number, string[]]>) {
			const saved = await ocsRequest(page.request, user, { method: 'PATCH', url: `${API}/contexts/${context.id}/pages/${pageId}?format=json`, data: { version: 0, widgets: layout(types) } })
			expect(saved.ok(), `the server takes ${types.join(', ')} with the least settings: ${await saved.text()}`).toBe(true)
		}

		await page.setViewportSize({ width: 1600, height: 1000 })
		await page.goto(`/index.php/apps/tables/#/application/${context.id}/page/${gridPage.id}`)
		await expectWidgetsWithoutError(page, gridTypes)
		await page.goto(`/index.php/apps/tables/#/application/${context.id}/page/${detailPage.id}/row/${acme.id}`)
		await expectWidgetsWithoutError(page, detailTypes)
		await expect(page.locator('[data-cy="relatedRow"]')).toHaveText(['O-1'], { timeout: 30000 })
	})
})
