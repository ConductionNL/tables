/*!
 * SPDX-FileCopyrightText: 2026 Nextcloud GmbH and Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

import { request as apiRequest } from '@playwright/test'
import { test, expect } from '../support/fixtures'
import type { TestUser } from '../support/api'

async function call(baseURL: string | undefined, user: TestUser, method: string, path: string, data?: unknown, ocs = true) {
	const context = await apiRequest.newContext({ baseURL })
	const res = await context.fetch(path, {
		method,
		headers: {
			...(ocs ? { 'OCS-APIRequest': 'true' } : {}),
			Accept: 'application/json',
			Authorization: 'Basic ' + Buffer.from(`${user.userId}:${user.password}`).toString('base64'),
		},
		data,
	})
	const body = await res.json()
	await context.dispose()
	return ocs ? body.ocs.data : body
}

test.describe('Detail page sidebar: the tabs a manager chooses', () => {
	test('a manager hides the activity tab and puts related rows first, with the keyboard', async ({ baseURL, userPage: { page, user } }) => {
		const api = '/ocs/v2.php/apps/tables/api/2'
		const ocs = (method: string, path: string, data?: unknown) => call(baseURL, user, method, api + path, data)

		const cases = await ocs('POST', '/tables', { title: 'Cases' })
		const subject = await ocs('POST', '/columns/text', { baseNodeId: cases.id, baseNodeType: 'table', title: 'Subject', subtype: 'line' })
		const light = await ocs('POST', `/tables/${cases.id}/rows`, { data: { [subject.id]: 'Broken street light' } })
		const documents = await ocs('POST', '/tables', { title: 'Documents' })
		const name = await ocs('POST', '/columns/text', { baseNodeId: documents.id, baseNodeType: 'table', title: 'Name', subtype: 'line' })
		const relation = await call(baseURL, user, 'POST', '/index.php/apps/tables/api/1/columns', {
			tableId: documents.id, title: 'Case', type: 'relation', mandatory: false, customSettings: { relationType: 'table', targetId: cases.id, labelColumn: subject.id },
		}, false)
		await ocs('POST', `/tables/${documents.id}/rows`, { data: { [name.id]: 'Photo of the light', [relation.id]: light.id } })
		const context = await ocs('POST', '/applications', { name: 'Case app', iconName: 'equalizer', nodes: [{ id: cases.id, type: 0, permissions: 15 }, { id: documents.id, type: 0, permissions: 15 }] })
		const nodes = Object.values((await ocs('GET', `/applications/${context.id}`)).nodes) as { id: number, node_id: number }[]
		const casePage = await ocs('POST', `/applications/${context.id}/detail-pages`, { title: 'Case', nodeRelId: nodes.find(node => node.node_id === cases.id)!.id })

		await page.goto(`/index.php/apps/tables/#/application/${context.id}/page/${casePage.id}/row/${light.id}`)
		// The Activity button opens the activity, also when the row has related rows, whose tab comes first
		await page.locator('[data-cy="detailPageActivity"]').click()
		const rowSidebar = page.locator('[data-cy="detailRowSidebar"]')
		await expect(rowSidebar.getByRole('tab', { name: 'Related rows' })).toBeVisible()
		await expect(rowSidebar.getByRole('tab', { name: 'Activity' })).toHaveAttribute('aria-selected', 'true')

		await page.locator('[data-cy="detailPageMore"] button').first().click()
		await page.locator('[data-cy="detailPageSidebarEditor"]').click()
		const editor = page.locator('[data-cy="detailSidebarEditor"]')
		// Without a file column the editor does not offer the files tab
		await expect(editor.getByRole('checkbox')).toHaveCount(2)
		await expect(editor.getByText('Files', { exact: true })).toHaveCount(0)
		await editor.getByRole('button', { name: 'Move Related rows up' }).focus()
		await page.keyboard.press('Enter')
		// The switch's input is visually hidden behind its label, so the label is what a user clicks.
		await editor.getByText('Activity', { exact: true }).click()
		await expect(editor.getByRole('checkbox', { name: 'Activity' })).not.toBeChecked()
		await editor.locator('[data-cy="detailSidebarSave"]').click()
		await expect(editor).toHaveCount(0)

		const saved = await ocs('GET', `/applications/${context.id}/pages/${casePage.id}`)
		expect(saved.sidebar.map((tab: { tab: string, visible: boolean }) => [tab.tab, tab.visible])).toEqual([['files', true], ['relations', true], ['activity', false]])

		// the sidebar opened before the editor saved; closing and opening it again reads the new tabs
		await page.locator('[data-cy="detailPageActivity"]').click()
		await page.locator('[data-cy="detailPageActivity"]').click()
		const sidebar = page.locator('[data-cy="detailRowSidebar"]')
		await expect(sidebar.locator('[data-cy="rowRelation"]')).toHaveText(['Photo of the light'])
		await expect(sidebar.getByRole('tab', { name: 'Activity' })).toHaveCount(0)
	})

	test('the editor works with the keyboard alone', async ({ baseURL, userPage: { page, user } }) => {
		const api = '/ocs/v2.php/apps/tables/api/2'
		const ocs = (method: string, path: string, data?: unknown) => call(baseURL, user, method, api + path, data)

		const items = await ocs('POST', '/tables', { title: 'Items' })
		const title = await ocs('POST', '/columns/text', { baseNodeId: items.id, baseNodeType: 'table', title: 'Title', subtype: 'line' })
		const row = await ocs('POST', `/tables/${items.id}/rows`, { data: { [title.id]: 'First item' } })
		const context = await ocs('POST', '/applications', { name: 'Items app', iconName: 'equalizer', nodes: [{ id: items.id, type: 0, permissions: 15 }] })
		const nodes = Object.values((await ocs('GET', `/applications/${context.id}`)).nodes) as { id: number }[]
		const itemPage = await ocs('POST', `/applications/${context.id}/detail-pages`, { title: 'Item', nodeRelId: nodes[0].id })

		await page.goto(`/index.php/apps/tables/#/application/${context.id}/page/${itemPage.id}/row/${row.id}`)
		const more = page.locator('[data-cy="detailPageMore"] button').first()
		const opener = page.locator('[data-cy="detailPageSidebarEditor"]')
		const editor = page.locator('[data-cy="detailSidebarEditor"]')
		// Tab moves focus until the given element has it; fails when it is not reachable
		const tabTo = async (target: ReturnType<typeof page.locator>) => {
			for (let step = 0; step < 30; step++) {
				if (await target.evaluate(element => element === document.activeElement || element.contains(document.activeElement))) {
					return
				}
				await page.keyboard.press('Tab')
			}
			throw new Error('not reachable with Tab')
		}

		// The editor opens from the more menu of the header; Escape closes it without saving, and
		// focus returns to the menu it came from
		await more.focus()
		await page.keyboard.press('Enter')
		await expect(opener).toBeVisible()
		await opener.locator('button').focus()
		await page.keyboard.press('Enter')
		await expect(editor).toBeVisible()
		await expect.poll(() => editor.evaluate(element => element.contains(document.activeElement))).toBe(true)
		// Escape right after opening, with focus on the first switch
		await expect(editor.getByRole('checkbox').first()).toBeFocused()
		await page.keyboard.press('Escape')
		await expect(editor).toHaveCount(0)
		await expect(more).toBeFocused()

		// Space on the switch hides a tab, Enter on a move button moves one, Enter on Save saves
		await page.keyboard.press('Enter')
		await expect(opener).toBeVisible()
		await opener.locator('button').focus()
		await page.keyboard.press('Enter')
		await expect(editor).toBeVisible()
		const activity = editor.getByRole('checkbox', { name: 'Activity' })
		await tabTo(activity)
		await page.keyboard.press('Space')
		await expect(activity).not.toBeChecked()
		await tabTo(editor.getByRole('button', { name: 'Move Activity up' }))
		await page.keyboard.press('Enter')
		await tabTo(editor.locator('[data-cy="detailSidebarSave"]'))
		await page.keyboard.press('Enter')
		await expect(editor).toHaveCount(0)

		const saved = await ocs('GET', `/applications/${context.id}/pages/${itemPage.id}`)
		expect(saved.sidebar.map((tab: { tab: string, visible: boolean }) => [tab.tab, tab.visible])).toEqual([['files', true], ['activity', false], ['relations', true]])
	})

	test('the files tab shows, hides and orders by drag when the table has a file column, and keeps its setting when it has none', async ({ baseURL, userPage: { page, user } }) => {
		const api = '/ocs/v2.php/apps/tables/api/2'
		const ocs = (method: string, path: string, data?: unknown) => call(baseURL, user, method, api + path, data)
		const detailPage = async (withFile: boolean) => {
			const table = await ocs('POST', '/tables', { title: withFile ? 'Permits' : 'Notes' })
			const title = await ocs('POST', '/columns/text', { baseNodeId: table.id, baseNodeType: 'table', title: 'Title', subtype: 'line' })
			if (withFile) {
				await ocs('POST', '/columns/file', { baseNodeId: table.id, baseNodeType: 'table', title: 'Attachment' })
			}
			const row = await ocs('POST', `/tables/${table.id}/rows`, { data: { [title.id]: 'First' } })
			const context = await ocs('POST', '/applications', { name: table.title + ' app', iconName: 'equalizer', nodes: [{ id: table.id, type: 0, permissions: 15 }] })
			const nodes = Object.values((await ocs('GET', `/applications/${context.id}`)).nodes) as { id: number }[]
			const created = await ocs('POST', `/applications/${context.id}/detail-pages`, { title: 'Item', nodeRelId: nodes[0].id })
			return { context, page: created, url: `/index.php/apps/tables/#/application/${context.id}/page/${created.id}/row/${row.id}` }
		}
		const openEditor = async (url: string) => {
			await page.goto(url)
			await page.locator('[data-cy="detailPageMore"] button').first().click()
			await page.locator('[data-cy="detailPageSidebarEditor"]').click()
			const editor = page.locator('[data-cy="detailSidebarEditor"]')
			await expect(editor).toBeVisible()
			return editor
		}
		const tabsOf = async (target: { context: { id: number }, page: { id: number } }) => (await ocs('GET', `/applications/${target.context.id}/pages/${target.page.id}`)).sidebar
			.map((tab: { tab: string, visible: boolean }) => [tab.tab, tab.visible])

		const permits = await detailPage(true)
		let editor = await openEditor(permits.url)
		await expect(editor.getByRole('checkbox')).toHaveCount(3)
		await editor.getByText('Files', { exact: true }).click()
		await expect(editor.getByRole('checkbox', { name: 'Files' })).not.toBeChecked()
		await editor.locator('[data-cy="sidebarTabHandle-activity"]').dragTo(editor.locator('[data-cy="sidebarTab-files"]'))
		await expect(editor.locator('.sidebar-editor__tab').first()).toHaveAttribute('data-cy', 'sidebarTab-activity')
		await editor.locator('[data-cy="detailSidebarSave"]').click()
		await expect(editor).toHaveCount(0)
		expect(await tabsOf(permits)).toEqual([['activity', true], ['files', false], ['relations', true]])

		// A stored files setting survives a save in an editor that does not offer the tab
		const notes = await detailPage(false)
		await ocs('PUT', `/applications/${notes.context.id}/pages/${notes.page.id}/sidebar`, { tabs: [{ tab: 'files', visible: false }, { tab: 'relations' }, { tab: 'activity' }] })
		editor = await openEditor(notes.url)
		await expect(editor.getByText('Files', { exact: true })).toHaveCount(0)
		await editor.getByRole('button', { name: 'Move Activity up' }).click()
		await editor.locator('[data-cy="detailSidebarSave"]').click()
		await expect(editor).toHaveCount(0)
		expect(await tabsOf(notes)).toEqual([['files', false], ['activity', true], ['relations', true]])
	})

	test('a tab may only read columns of the table of the page', async ({ baseURL, userPage: { user } }) => {
		const api = '/ocs/v2.php/apps/tables/api/2'
		const table = await call(baseURL, user, 'POST', api + '/tables', { title: 'Items' })
		const other = await call(baseURL, user, 'POST', api + '/tables', { title: 'Other' })
		const foreign = await call(baseURL, user, 'POST', api + '/columns/text', { baseNodeId: other.id, baseNodeType: 'table', title: 'Elsewhere', subtype: 'line' })
		const context = await call(baseURL, user, 'POST', api + '/applications', { name: 'Items app', iconName: 'equalizer', nodes: [{ id: table.id, type: 0, permissions: 15 }] })
		const nodes = Object.values((await call(baseURL, user, 'GET', api + `/applications/${context.id}`)).nodes) as { id: number }[]
		const detailPage = await call(baseURL, user, 'POST', api + `/applications/${context.id}/detail-pages`, { title: 'Item', nodeRelId: nodes[0].id })

		const requestContext = await apiRequest.newContext({ baseURL })
		const res = await requestContext.fetch(api + `/applications/${context.id}/pages/${detailPage.id}/sidebar`, {
			method: 'PUT',
			headers: { 'OCS-APIRequest': 'true', Accept: 'application/json', Authorization: 'Basic ' + Buffer.from(`${user.userId}:${user.password}`).toString('base64') },
			data: { tabs: [{ tab: 'relations', columnIds: [foreign.id] }] },
		})
		expect(res.status()).toBe(400)
		await requestContext.dispose()
	})
})
