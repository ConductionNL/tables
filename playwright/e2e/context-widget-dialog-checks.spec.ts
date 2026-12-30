/*!
 * SPDX-FileCopyrightText: 2026 Nextcloud GmbH and Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

import { type APIRequestContext, type Page } from '@playwright/test'
import { test, expect } from '../support/fixtures'
import { ocsRequest, type TestUser } from '../support/api'

const API = '/ocs/v2.php/apps/tables/api/2'

type Setup = { contextId: number, pageId: number, nodeRelId: number }

async function json(request: APIRequestContext, user: TestUser, options: Parameters<typeof ocsRequest>[2]) {
	return (await (await ocsRequest(request, user, options)).json())
}

/**
 * An application with one table of a text and a number column, and an empty grid page.
 */
async function createSetup(request: APIRequestContext, user: TestUser, name: string): Promise<Setup> {
	const tableId = (await json(request, user, { method: 'POST', url: `${API}/tables?format=json`, data: { title: name + ' table' } })).ocs.data.id
	await json(request, user, { method: 'POST', url: `${API}/columns/text?format=json`, data: { baseNodeId: tableId, baseNodeType: 'table', title: 'Name', subtype: 'line' } })
	await json(request, user, { method: 'POST', url: `${API}/columns/number?format=json`, data: { baseNodeId: tableId, baseNodeType: 'table', title: 'Amount' } })
	const context = (await json(request, user, {
		method: 'POST',
		url: `${API}/contexts?format=json`,
		data: { name, iconName: 'star', description: '', nodes: [{ id: tableId, type: 0, permissions: 15 }] },
	})).ocs.data
	const nodeRelId = (Object.values(context.nodes) as { id: number }[])[0].id
	const pageId = (await json(request, user, { method: 'POST', url: `${API}/contexts/${context.id}/pages?format=json`, data: { title: 'Builder' } })).ocs.data.id
	return { contextId: context.id, pageId, nodeRelId }
}

async function pickOption(page: Page, selectCy: string, option: string | RegExp) {
	await page.locator(`[data-cy="${selectCy}"] input`).click()
	await page.getByRole('option', { name: option, exact: typeof option === 'string' }).first().click()
}

async function openWidgetDialog(page: Page, setup: Setup, type: string, hasSource: boolean) {
	await page.locator('[data-cy="gridPageAddWidget"]').click()
	await pickOption(page, 'addWidgetType', type)
	if (hasSource) {
		await pickOption(page, 'addWidgetNode', /table$/)
	}
}

async function startEditing(page: Page, setup: Setup) {
	await page.goto(`/index.php/apps/tables/#/application/${setup.contextId}/page/${setup.pageId}`)
	await page.locator('[data-cy="gridPageEdit"]').click()
}

test.describe('The widget dialog refuses what the server refuses', () => {
	test('A map needs the columns of the kind of places it shows', async ({ userPage: { page, user } }) => {
		const setup = await createSetup(page.request, user, 'dialog map')
		await startEditing(page, setup)
		await openWidgetDialog(page, setup, 'Map', true)

		const missing = page.locator('[data-cy="addWidgetMissing"]')
		await expect(missing).toContainText('Latitude column')
		await expect(missing).toContainText('Longitude column')
		await expect(page.locator('[data-cy="addWidgetSubmit"]')).toBeDisabled()
	})

	test('A number of a numbers widget needs a label', async ({ userPage: { page, user } }) => {
		const setup = await createSetup(page.request, user, 'dialog numbers')
		await startEditing(page, setup)
		await openWidgetDialog(page, setup, 'Numbers', true)

		const dialog = page.locator('[data-cy="addWidgetModal"]')
		await dialog.getByRole('button', { name: /Add number/ }).click()
		await expect(page.locator('[data-cy="addWidgetMissing"]')).toContainText('Numbers')
		await expect(page.locator('[data-cy="addWidgetSubmit"]')).toBeDisabled()
	})

	test('Every widget type with its default settings: the dialog accepts it exactly when the server does', async ({ userPage: { page, user } }) => {
		test.setTimeout(300000)
		const setup = await createSetup(page.request, user, 'dialog parity')
		const types = (await json(page.request, user, { method: 'GET', url: `${API}/widget-types?format=json` })).ocs.data as Array<{ type: string, title: string, hasSource: boolean }>
		expect(types.length).toBeGreaterThan(20)

		const verdicts: Record<string, { server: boolean, dialog: boolean }> = {}
		const version = { current: (await json(page.request, user, { method: 'GET', url: `${API}/contexts/${setup.contextId}/pages/${setup.pageId}?format=json` })).ocs.data.version }
		for (const type of types) {
			const widget = { type: type.type, gridX: 0, gridY: 0, gridWidth: 6, gridHeight: 4, ...(type.hasSource ? { source: { nodeRelId: setup.nodeRelId } } : {}) }
			const response = await page.request.fetch(`${API}/contexts/${setup.contextId}/pages/${setup.pageId}?format=json`, {
				method: 'PATCH',
				headers: { 'OCS-APIRequest': 'true', Authorization: 'Basic ' + Buffer.from(`${user.userId}:${user.password}`).toString('base64') },
				data: { version: version.current, widgets: [widget] },
			})
			if (response.ok()) {
				version.current = (await response.json()).ocs.data.version
			}
			verdicts[type.type] = { server: response.ok(), dialog: false }
		}
		await json(page.request, user, { method: 'PATCH', url: `${API}/contexts/${setup.contextId}/pages/${setup.pageId}?format=json`, data: { version: version.current, widgets: [] } })

		await startEditing(page, setup)
		await page.locator('[data-cy="gridPageAddWidget"]').click()
		await page.locator('[data-cy="addWidgetType"] input').click()
		const offered = (await page.getByRole('option').allInnerTexts()).map(label => label.trim())
		await page.keyboard.press('Escape')
		const checked = types.filter(type => offered.includes(type.title))
		expect(checked.length).toBeGreaterThan(20)
		for (const type of checked) {
			await pickOption(page, 'addWidgetType', type.title)
			const node = page.locator('[data-cy="addWidgetNode"]')
			if (type.hasSource && !(await node.innerText()).includes('table')) {
				await pickOption(page, 'addWidgetNode', /table$/)
			}
			verdicts[type.type].dialog = await page.locator('[data-cy="addWidgetSubmit"]').isEnabled()
		}
		for (const type of types.filter(type => !offered.includes(type.title))) {
			delete verdicts[type.type]
		}

		const disagreements = Object.entries(verdicts).filter(([, verdict]) => verdict.server !== verdict.dialog)
		expect(disagreements).toEqual([])
	})
})

test.describe('A builder keeps the work on a page', () => {
	test('A failed save keeps edit mode and every unsaved widget, and names the widget', async ({ userPage: { page, user } }) => {
		const setup = await createSetup(page.request, user, 'kept draft')
		await startEditing(page, setup)
		for (const heading of ['First', 'Second']) {
			await page.locator('[data-cy="gridPageAddWidget"]').click()
			await page.locator('[data-cy="widgetFieldHeading"] input').fill(heading)
			await page.locator('[data-cy="addWidgetSubmit"]').click()
		}
		await expect(page.locator('[data-cy="gridItem"]')).toHaveCount(2)

		await page.route(/\/pages\/\d+\?|\/pages\/\d+$/, async route => {
			if (route.request().method() !== 'PATCH') {
				return route.fallback()
			}
			const response = await route.fetch({ postData: JSON.stringify({ ...route.request().postDataJSON(), widgets: [{ type: 'map', title: 'Places', gridX: 0, gridY: 0, gridWidth: 12, gridHeight: 8, source: { nodeRelId: setup.nodeRelId } }] }) })
			await route.fulfill({ response })
		})
		await page.locator('[data-cy="gridPageSave"]').click()
		await expect(page.getByText('Widget 0 "Places": Widget setting map.latitudeField is required.', { exact: false })).toBeVisible()
		await expect(page.locator('[data-cy="gridPageSave"]')).toBeVisible()
		await expect(page.locator('[data-cy="gridItem"]')).toHaveCount(2)
	})

	test('Leaving a page with unsaved widgets asks first', async ({ userPage: { page, user } }) => {
		const setup = await createSetup(page.request, user, 'unsaved warning')
		await startEditing(page, setup)
		await page.locator('[data-cy="gridPageAddWidget"]').click()
		await page.locator('[data-cy="widgetFieldHeading"] input').fill('Not saved yet')
		await page.locator('[data-cy="addWidgetSubmit"]').click()
		await expect(page.locator('[data-cy="gridItem"]')).toHaveCount(1)

		const dialogs: string[] = []
		page.on('dialog', async dialog => {
			dialogs.push(dialog.type())
			await dialog.dismiss()
		})
		await page.reload({ timeout: 5000 }).catch(() => {})
		expect(dialogs).toContain('beforeunload')
		await expect(page.locator('[data-cy="gridItem"]')).toHaveCount(1)

		await page.goto(`/index.php/apps/tables/#/application/${setup.contextId}`)
		await expect(page.getByRole('dialog', { name: 'Discard unsaved changes?' })).toBeVisible()
	})

	test('A text widget shows Markdown', async ({ userPage: { page, user } }) => {
		const setup = await createSetup(page.request, user, 'markdown text')
		const version = (await json(page.request, user, { method: 'GET', url: `${API}/contexts/${setup.contextId}/pages/${setup.pageId}?format=json` })).ocs.data.version
		await json(page.request, user, {
			method: 'PATCH',
			url: `${API}/contexts/${setup.contextId}/pages/${setup.pageId}?format=json`,
			data: { version, widgets: [{ type: 'text', gridX: 0, gridY: 0, gridWidth: 6, gridHeight: 3, settings: { text: 'Read **this** first.\n\nThen the rest.' } }] },
		})
		await page.goto(`/index.php/apps/tables/#/application/${setup.contextId}/page/${setup.pageId}`)
		const text = page.locator('[data-cy="textWidgetText"]')
		await expect(text.locator('strong')).toHaveText('this')
		await expect(text).not.toContainText('**')
	})
})
