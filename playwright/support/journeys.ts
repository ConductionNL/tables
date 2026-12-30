/*!
 * SPDX-FileCopyrightText: 2026 Nextcloud GmbH and Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

import { type APIRequestContext, type Browser, type Page, expect, request as playwrightRequest } from '@playwright/test'
import { addUserToGroup, createGroup, createRandomUser, ocsRequest, type TestUser } from './api'
import { login } from './login'

const API = '/ocs/v2.php/apps/tables/api/2'

/**
 * A use case of the app builder: an example application and what a journey through
 * it expects. The journeys are the same for every use case; only this data differs.
 */
export interface UseCase {
	template: string
	name: string
	mainTable: string
	mainTableSlug: string
	lookupTable: string
	titleColumn: string
	titleField: string
	relationColumn: string
	relationField: string
	startWidgets: string[]
	formPage: string
	detailPage: string
	lookupDetailPage: string
	relatedRowsTitle: string
	listWidget: 'data' | 'cardgrid'
	/** Defect stories that still break a step of this use case, by step. */
	known: Partial<Record<'search' | 'openFromList', string>>
}

export const USE_CASES: UseCase[] = [
	{
		template: 'case-management',
		name: 'Case management',
		mainTable: 'Cases',
		mainTableSlug: 'cases',
		lookupTable: 'Case types',
		titleColumn: 'title',
		titleField: 'Title',
		relationColumn: 'case_type',
		relationField: 'Case type',
		startWidgets: ['statWidget', 'chartWidget', 'ncTable'],
		formPage: 'New case',
		detailPage: 'Case',
		lookupDetailPage: 'Case type',
		relatedRowsTitle: 'Cases of this type',
		listWidget: 'data',
		known: {},
	},
	{
		template: 'asset-management',
		name: 'Asset management',
		mainTable: 'Assets',
		mainTableSlug: 'assets',
		lookupTable: 'Locations',
		titleColumn: 'name',
		titleField: 'Name',
		relationColumn: 'location',
		relationField: 'Location',
		startWidgets: ['statWidget', 'chartWidget', 'cardGridWidget', 'mapWidget'],
		formPage: 'New asset',
		detailPage: 'Asset',
		lookupDetailPage: 'Location',
		relatedRowsTitle: 'Assets here',
		listWidget: 'cardgrid',
		known: { openFromList: '#1375' },
	},
]

export const WIDTHS = [1280, 360]

export interface JourneyApplication {
	name: string
	builder: TestUser
	user: TestUser
	reader: TestUser
	group: string
	appId: number
	mainTableId: number
	lookupTableId: number
	pages: Record<string, number>
	lookupRowId: number
	lookupRowTitle: string
	mainRowId: number
	mainRowTitle: string
	limitedPageId: number
	/** Applications made from this one on other accounts, deleted with it. */
	copies: { owner: TestUser, appId: number }[]
}

/**
 * An API client that signs in as one account only. A request context keeps the
 * session cookie of the first account it signs in with, and Nextcloud prefers that
 * session over the basic auth of a later account, so every account gets its own.
 */
export class Account {
	private constructor(public readonly user: TestUser, public readonly request: APIRequestContext) {}

	static async open(baseURL: string | undefined, user: TestUser): Promise<Account> {
		return new Account(user, await playwrightRequest.newContext({ baseURL }))
	}

	async ocs(method: string, url: string, data?: Record<string, unknown>) {
		const res = await ocsRequest(this.request, this.user, { method, url: `${API}${url}${url.includes('?') ? '&' : '?'}format=json`, data })
		return (await res.json()).ocs.data
	}

	headers(): Record<string, string> {
		return {
			'OCS-APIRequest': 'true',
			Authorization: 'Basic ' + Buffer.from(`${this.user.userId}:${this.user.password}`).toString('base64'),
		}
	}

	async send(method: string, url: string, data?: Record<string, unknown>) {
		return ocsRequest(this.request, this.user, { method, url, data })
	}

	async close() {
		await this.request.dispose()
	}
}

/**
 * Makes a builder, a user in a group of their own and a reader, creates the
 * application of the use case as the builder, and shares it: read only with the
 * reader and the group, with write rights on the main table for the group, and a
 * page limited to that group. Adds one lookup row and one main row linked to it.
 * @param baseURL address of the Nextcloud
 * @param useCase the use case to set up
 * @param runName name of the application, unique per run
 */
/**
 * Makes an account and signs it in once. The first request of a new account sets up
 * its home folder, which can take half a minute on a slow instance, longer than the
 * timeout of a single API call.
 *
 * @param baseURL address of the Nextcloud
 */
export async function createAccount(baseURL: string | undefined): Promise<TestUser> {
	const admin = await playwrightRequest.newContext({ baseURL })
	const user = await createRandomUser(admin)
	await admin.dispose()
	const first = await playwrightRequest.newContext({ baseURL })
	await first.get('/ocs/v2.php/cloud/user?format=json', {
		timeout: 180000,
		headers: { 'OCS-APIRequest': 'true', Authorization: 'Basic ' + Buffer.from(`${user.userId}:${user.password}`).toString('base64') },
	})
	await first.dispose()
	return user
}

export async function setUpJourney(baseURL: string | undefined, useCase: UseCase, runName: string): Promise<JourneyApplication> {
	const [builder, user, reader] = await Promise.all([createAccount(baseURL), createAccount(baseURL), createAccount(baseURL)])
	const admin = await playwrightRequest.newContext({ baseURL })
	const group = 'journey_' + Date.now() + '_' + Math.random().toString(36).slice(2, 8)
	await createGroup(admin, group)
	await addUserToGroup(admin, user.userId, group)
	await admin.dispose()
	const owner = await Account.open(baseURL, builder)
	const ocsData = (_request: unknown, _user: unknown, method: string, url: string, data?: Record<string, unknown>) => owner.ocs(method, url, data)
	const request = owner.request

	const created = await ocsData(request, builder, 'POST', `/application-templates/${useCase.template}`, { name: runName })
	const appId: number = created.context
	const app = await ocsData(request, builder, 'GET', `/applications/${appId}`)
	const tables = await ocsData(request, builder, 'GET', '/tables')
	const tableIds = Object.values(app.nodes as Record<string, { node_id: number, node_type: number }>).filter(n => n.node_type === 0).map(n => n.node_id)
	const ownTables = (tables as { id: number, title: string }[]).filter(t => tableIds.includes(t.id))
	const mainTableId = ownTables.find(t => t.title === useCase.mainTable)!.id
	const lookupTableId = ownTables.find(t => t.title === useCase.lookupTable)!.id
	const pages: Record<string, number> = {}
	for (const entry of Object.values(app.pages as Record<string, { id: number, title: string }>)) {
		pages[entry.title] = entry.id
	}

	const lookupRowTitle = `Journey ${runName}`
	const lookup = await ocsData(request, builder, 'POST', `/tables/${lookupTableId}/rows?shape=object`, { data: { name: lookupRowTitle } })
	const lookupRowId: number = lookup['@self'].id
	const mainRowTitle = `Journey row ${runName}`
	const main = await ocsData(request, builder, 'POST', `/tables/${mainTableId}/rows?shape=object`, { data: { [useCase.titleColumn]: mainRowTitle, [useCase.relationColumn]: lookupRowId } })
	const mainRowId: number = main['@self'].id

	const limited = await ocsData(request, builder, 'POST', `/applications/${appId}/pages`, { title: 'Team only', slug: 'team_only' })
	await ocsData(request, builder, 'PUT', `/applications/${appId}/pages/${limited.id}/groups`, { groups: [group] })

	const share = (data: Record<string, unknown>) => owner.send('POST', '/index.php/apps/tables/share', data)
	await share({ nodeType: 'context', nodeId: appId, receiver: reader.userId, receiverType: 'user', permissionRead: true, displayMode: 1 })
	await share({ nodeType: 'context', nodeId: appId, receiver: group, receiverType: 'group', permissionRead: true, displayMode: 1 })
	await share({ nodeType: 'table', nodeId: mainTableId, receiver: group, receiverType: 'group', permissionRead: true, permissionCreate: true, permissionUpdate: true, permissionDelete: true })

	await owner.close()
	return { name: runName, copies: [], builder, user, reader, group, appId, mainTableId, lookupTableId, pages, lookupRowId, lookupRowTitle, mainRowId, mainRowTitle, limitedPageId: limited.id }
}

/**
 * Opens a signed in page for an account at the given width.
 * @param browser the browser of the test
 * @param baseURL address of the Nextcloud
 * @param account the account to sign in as
 * @param width viewport width in pixels
 */
export async function signIn(browser: Browser, baseURL: string | undefined, account: TestUser, width: number): Promise<Page> {
	const context = await browser.newContext({ baseURL, viewport: { width, height: width < 600 ? 740 : 900 } })
	const page = await context.newPage()
	await login(page, account)
	return page
}

export async function openApplication(page: Page, appId: number, path = '') {
	await page.goto(`/index.php/apps/tables/#/application/${appId}${path}`)
	await expect(page.locator('[data-cy="contextPageBar"]')).toBeVisible({ timeout: 30000 })
}

/**
 * The page bar names every page as a tab; a phone width keeps them on one scrolling line.
 * @param page the signed in page
 * @param title title of the page
 */
export async function openPage(page: Page, title: string) {
	const tab = page.locator('[data-cy="contextPageBar"]').getByText(title, { exact: true })
	await tab.scrollIntoViewIfNeeded()
	await tab.click()
}

/**
 * Opens the main row of the journey from the list on the Home page: a card of a card
 * grid, or the "Open row" of a table row, which is a link for a reader and an entry
 * of the row menu for someone who may edit.
 * @param page the signed in page
 * @param useCase the use case of the journey
 * @param journey the journey whose main row is opened
 */
export async function openRowFromList(page: Page, useCase: UseCase, journey: JourneyApplication) {
	await openApplication(page, journey.appId)
	if (useCase.listWidget === 'cardgrid') {
		await page.locator('[data-cy="cardGridCard"]', { hasText: journey.mainRowTitle }).click()
		return
	}
	const row = page.locator('tr', { hasText: journey.mainRowTitle })
	await expect(row).toBeVisible({ timeout: 30000 })
	const link = row.getByRole('link', { name: 'Open row' })
	if (await link.count() > 0) {
		await link.click()
	} else {
		await row.locator('[data-cy="rowActionMenu"] button').click()
		await page.locator('[data-cy="openRowBtn"]').click()
	}
}

/**
 * Picks an entry of the menu next to the Applications heading in the navigation.
 * @param page the signed in page
 * @param entry the name of the menu entry
 */
export async function applicationsMenu(page: Page, entry: string) {
	const caption = page.locator('.app-navigation-caption', { hasText: 'Applications' })
	await caption.getByRole('button', { name: 'Actions' }).click()
	await page.getByRole('menuitem', { name: entry }).click()
}

export async function expectNoHorizontalScroll(page: Page) {
	const overflow = await page.evaluate(() => document.documentElement.scrollWidth - document.documentElement.clientWidth)
	expect(overflow, 'the page scrolls sideways').toBeLessThanOrEqual(0)
}

export async function rowsOf(baseURL: string | undefined, user: TestUser, tableId: number, search?: string) {
	const account = await Account.open(baseURL, user)
	const query = search ? `&search=${encodeURIComponent(search)}` : ''
	const rows = (await account.ocs('GET', `/tables/${tableId}/rows?shape=object&limit=100${query}`)).results as Record<string, unknown>[]
	await account.close()
	return rows
}

export async function deleteApplication(baseURL: string | undefined, user: TestUser, appId: number) {
	const account = await Account.open(baseURL, user)
	const app = await account.ocs('GET', `/applications/${appId}`).catch(() => null)
	await account.ocs('DELETE', `/applications/${appId}`).catch(() => {})
	for (const node of Object.values((app?.nodes ?? {}) as Record<string, { node_id: number, node_type: number }>)) {
		if (node.node_type === 0) {
			await account.ocs('DELETE', `/tables/${node.node_id}`).catch(() => {})
		}
	}
	await account.close()
}

export async function deleteJourney(baseURL: string | undefined, journey: JourneyApplication | undefined) {
	if (!journey) {
		return
	}
	for (const copy of journey.copies) {
		await deleteApplication(baseURL, copy.owner, copy.appId)
	}
	const owner = await Account.open(baseURL, journey.builder)
	await owner.ocs('DELETE', `/applications/${journey.appId}`).catch(() => {})
	for (const id of [journey.mainTableId, journey.lookupTableId]) {
		await owner.ocs('DELETE', `/tables/${id}`).catch(() => {})
	}
	await owner.close()
}
