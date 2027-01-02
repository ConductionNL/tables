/*!
 * SPDX-FileCopyrightText: 2026 Nextcloud GmbH and Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

import { test, expect } from '../support/fixtures'
import { ocsRequest } from '../support/api'

const API = '/ocs/v2.php/apps/tables/api/2'

test.describe('Object table widget', () => {
	test('Shows the chosen columns one page at a time, sorts on the server and opens a row', async ({ userPage: { page, user } }) => {
		const tableId = (await (await ocsRequest(page.request, user, { method: 'POST', url: `${API}/tables?format=json`, data: { title: 'object table cases' } })).json()).ocs.data.id
		const column = async (title: string) => (await (await ocsRequest(page.request, user, { method: 'POST', url: `${API}/columns/text?format=json`, data: { baseNodeId: tableId, baseNodeType: 'table', title, subtype: 'line' } })).json()).ocs.data.id
		const title = await column('Title')
		const status = await column('Status')
		const notes = await column('Notes')
		for (let i = 1; i <= 12; i++) {
			await ocsRequest(page.request, user, { method: 'POST', url: `${API}/tables/${tableId}/rows?format=json`, data: { data: { [title]: 'Case ' + String(i).padStart(2, '0'), [status]: i % 2 ? 'closed' : 'open', [notes]: 'note ' + i } } })
		}
		const contextId = (await (await ocsRequest(page.request, user, {
			method: 'POST',
			url: `${API}/contexts?format=json`,
			data: { name: 'object table', iconName: 'star', description: '', nodes: [{ id: tableId, type: 0, permissions: 1 }] },
		})).json()).ocs.data.id
		const nodeRelId = Number(Object.keys((await (await ocsRequest(page.request, user, { method: 'GET', url: `${API}/contexts/${contextId}?format=json` })).json()).ocs.data.nodes)[0])
		const pageId = (await (await ocsRequest(page.request, user, { method: 'POST', url: `${API}/contexts/${contextId}/pages?format=json`, data: { title: 'Cases' } })).json()).ocs.data.id
		const saved = await ocsRequest(page.request, user, {
			method: 'PATCH',
			url: `${API}/contexts/${contextId}/pages/${pageId}?format=json`,
			data: {
				version: 0,
				widgets: [
					{ type: 'objecttable', gridX: 0, gridY: 0, gridWidth: 12, gridHeight: 8, source: { nodeRelId }, settings: { columns: `${title},${status}`, sort: `-${title}`, pageSize: '10' } },
				],
			},
		})
		expect(saved.ok()).toBe(true)
		await page.goto(`/index.php/apps/tables/#/application/${contextId}/page/${pageId}`)

		const widget = page.locator('[data-cy="objectTableWidget"]')
		const rows = widget.locator('[data-cy="objectTableRow"]')
		await expect(rows).toHaveCount(10, { timeout: 30000 })
		await expect(widget.locator('th')).toHaveText(['Title', 'Status', 'Actions'])
		await expect(widget.locator('th').first()).toHaveAttribute('aria-sort', 'descending')
		await expect(rows.first()).toContainText('Case 12')
		const pager = widget.locator('[data-cy="objectTablePager"]')
		await expect(pager.getByRole('button', { name: 'Page 1' })).toHaveAttribute('aria-current', /page|true/)

		await pager.getByRole('button', { name: 'Next page' }).click()
		await expect(rows).toHaveCount(2)

		await widget.locator('th').first().getByRole('button').click()
		await expect(widget.locator('th').first()).toHaveAttribute('aria-sort', 'none')
		await expect(pager.getByRole('button', { name: 'Page 1' })).toHaveAttribute('aria-current', /page|true/)
		await widget.locator('th').first().getByRole('button').click()
		await expect(widget.locator('th').first()).toHaveAttribute('aria-sort', 'ascending')
		await expect(rows.first()).toContainText('Case 01')

		await rows.first().focus()
		await page.keyboard.press('Enter')
		await expect(page).toHaveURL(new RegExp(`/application/${contextId}/page/${pageId}/row/\\d+$`))
		await expect(page.locator('[data-cy="editRowModal"]').getByRole('textbox').first()).toHaveValue('Case 01')

		// closing the dialog takes the row off the address again
		await page.keyboard.press('Escape')
		await expect(page.locator('[data-cy="editRowModal"]')).toBeHidden()
		await expect(page).toHaveURL(new RegExp(`/application/${contextId}/page/${pageId}$`))
	})

	test('A card grid shows a title, a subtitle and an image per row and opens a row', async ({ userPage: { page, user } }) => {
		const tableId = (await (await ocsRequest(page.request, user, { method: 'POST', url: `${API}/tables?format=json`, data: { title: 'card grid products' } })).json()).ocs.data.id
		const name = (await (await ocsRequest(page.request, user, { method: 'POST', url: `${API}/columns/text?format=json`, data: { baseNodeId: tableId, baseNodeType: 'table', title: 'Name', subtype: 'line' } })).json()).ocs.data.id
		const maker = (await (await ocsRequest(page.request, user, { method: 'POST', url: `${API}/columns/text?format=json`, data: { baseNodeId: tableId, baseNodeType: 'table', title: 'Maker', subtype: 'line' } })).json()).ocs.data.id
		const picture = (await (await ocsRequest(page.request, user, { method: 'POST', url: `${API}/columns/text?format=json`, data: { baseNodeId: tableId, baseNodeType: 'table', title: 'Picture', subtype: 'link', textAllowedPattern: 'url' } })).json()).ocs.data.id
		// a link column only takes http(s) addresses; the logo of the server under test stands in for a product picture
		const logo = new URL('/core/img/logo/logo.png', String(test.info().project.use.baseURL)).href
		for (const [product, by] of [['Chair', 'Oak & Co'], ['Desk', 'Pine Ltd'], ['Lamp', 'Bright']]) {
			await ocsRequest(page.request, user, { method: 'POST', url: `${API}/tables/${tableId}/rows?format=json`, data: { data: { [name]: product, [maker]: by, [picture]: JSON.stringify({ title: product, value: logo, providerId: 'url' }) } } })
		}
		const contextId = (await (await ocsRequest(page.request, user, {
			method: 'POST',
			url: `${API}/contexts?format=json`,
			data: { name: 'card grid', iconName: 'star', description: '', nodes: [{ id: tableId, type: 0, permissions: 1 }] },
		})).json()).ocs.data.id
		const nodeRelId = Number(Object.keys((await (await ocsRequest(page.request, user, { method: 'GET', url: `${API}/contexts/${contextId}?format=json` })).json()).ocs.data.nodes)[0])
		const pageId = (await (await ocsRequest(page.request, user, { method: 'POST', url: `${API}/contexts/${contextId}/pages?format=json`, data: { title: 'Products' } })).json()).ocs.data.id
		const saved = await ocsRequest(page.request, user, {
			method: 'PATCH',
			url: `${API}/contexts/${contextId}/pages/${pageId}?format=json`,
			data: {
				version: 0,
				widgets: [
					{ type: 'cardgrid', gridX: 0, gridY: 0, gridWidth: 12, gridHeight: 8, source: { nodeRelId }, settings: { titleField: String(name), subtitleField: String(maker), imageField: String(picture), sort: String(name), pageSize: '10' } },
				],
			},
		})
		expect(saved.ok()).toBe(true)
		await page.goto(`/index.php/apps/tables/#/application/${contextId}/page/${pageId}`)

		const cards = page.locator('[data-cy="cardGridCard"]')
		await expect(cards).toHaveCount(3, { timeout: 30000 })
		await expect(cards.first()).toContainText('Chair')
		await expect(cards.first()).toContainText('Oak & Co')
		await expect(cards.first().locator('img')).toHaveAttribute('src', logo)

		await cards.nth(1).getByRole('link', { name: 'Desk' }).focus()
		await page.keyboard.press('Enter')
		await expect(page).toHaveURL(new RegExp(`/application/${contextId}/page/${pageId}/row/\\d+$`))
		await expect(page.locator('[data-cy="editRowModal"]').getByRole('textbox').first()).toHaveValue('Desk')
	})

	test('A row of an object table or a card grid opens in the detail page of its table', async ({ userPage: { page, user } }) => {
		const tableId = (await (await ocsRequest(page.request, user, { method: 'POST', url: `${API}/tables?format=json`, data: { title: 'detail list cases' } })).json()).ocs.data.id
		const title = (await (await ocsRequest(page.request, user, { method: 'POST', url: `${API}/columns/text?format=json`, data: { baseNodeId: tableId, baseNodeType: 'table', title: 'Title', subtype: 'line' } })).json()).ocs.data.id
		const rowId = (await (await ocsRequest(page.request, user, { method: 'POST', url: `${API}/tables/${tableId}/rows?format=json`, data: { data: { [title]: 'Leaking roof' } } })).json()).ocs.data.id
		const contextId = (await (await ocsRequest(page.request, user, {
			method: 'POST',
			url: `${API}/contexts?format=json`,
			data: { name: 'detail lists', iconName: 'star', description: '', nodes: [{ id: tableId, type: 0, permissions: 1 }] },
		})).json()).ocs.data.id
		const nodeRelId = Number(Object.keys((await (await ocsRequest(page.request, user, { method: 'GET', url: `${API}/contexts/${contextId}?format=json` })).json()).ocs.data.nodes)[0])
		const detailPageId = (await (await ocsRequest(page.request, user, { method: 'POST', url: `${API}/applications/${contextId}/detail-pages?format=json`, data: { title: 'Case', nodeRelId } })).json()).ocs.data.id
		const pageId = (await (await ocsRequest(page.request, user, { method: 'POST', url: `${API}/contexts/${contextId}/pages?format=json`, data: { title: 'Lists' } })).json()).ocs.data.id
		const saved = await ocsRequest(page.request, user, {
			method: 'PATCH',
			url: `${API}/contexts/${contextId}/pages/${pageId}?format=json`,
			data: {
				version: 0,
				widgets: [
					{ type: 'objecttable', gridX: 0, gridY: 0, gridWidth: 12, gridHeight: 5, source: { nodeRelId }, settings: { columns: String(title) } },
					{ type: 'cardgrid', gridX: 0, gridY: 5, gridWidth: 12, gridHeight: 5, source: { nodeRelId }, settings: { titleField: String(title) } },
				],
			},
		})
		expect(saved.ok()).toBe(true)
		const detailUrl = new RegExp(`/application/${contextId}/page/${detailPageId}/row/${rowId}$`)

		await page.goto(`/index.php/apps/tables/#/application/${contextId}/page/${pageId}`)
		const row = page.locator('[data-cy="objectTableRow"]').first()
		await expect(row).toContainText('Leaking roof', { timeout: 30000 })
		await row.focus()
		await page.keyboard.press('Enter')
		await expect(page).toHaveURL(detailUrl)
		await expect(page.locator('[data-cy="detailPageRowTitle"]')).toHaveText('Leaking roof')
		await expect(page.locator('[data-cy="editRowModal"]')).toHaveCount(0)

		await page.goto(`/index.php/apps/tables/#/application/${contextId}/page/${pageId}`)
		await page.locator('[data-cy="cardGridCard"]').first().click()
		await expect(page).toHaveURL(detailUrl)
		await expect(page.locator('[data-cy="editRowModal"]')).toHaveCount(0)
	})
})
