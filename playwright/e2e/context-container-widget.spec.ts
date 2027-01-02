/*!
 * SPDX-FileCopyrightText: 2026 Nextcloud GmbH and Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

import { type APIRequestContext } from '@playwright/test'
import { test, expect } from '../support/fixtures'
import { ocsRequest, type TestUser } from '../support/api'

test.use({ viewport: { width: 1600, height: 1000 } })

const API = '/ocs/v2.php/apps/tables/api/2'

function basicAuth(user: TestUser) {
	return 'Basic ' + Buffer.from(`${user.userId}:${user.password}`).toString('base64')
}

async function createApplicationWithPage(request: APIRequestContext, user: TestUser, name: string) {
	const table = await ocsRequest(request, user, { method: 'POST', url: '/index.php/apps/tables/api/1/tables', data: { title: name + ' table' } })
	const tableId = (await table.json()).id
	const context = await ocsRequest(request, user, {
		method: 'POST',
		url: `${API}/contexts?format=json`,
		data: { name, iconName: 'star', description: '', nodes: [{ id: tableId, type: 0, permissions: 1 }] },
	})
	const contextId = (await context.json()).ocs.data.id
	const page = await ocsRequest(request, user, { method: 'POST', url: `${API}/contexts/${contextId}/pages?format=json`, data: { title: 'Grouped' } })
	return { contextId, pageId: (await page.json()).ocs.data.id }
}

test.describe('Container widget', () => {
	test('Shows the widgets in a container, and offers no tabs or container inside one', async ({ userPage: { page, user } }) => {
		const { contextId, pageId } = await createApplicationWithPage(page.request, user, 'container app')
		const saved = await ocsRequest(page.request, user, {
			method: 'PATCH',
			url: `${API}/contexts/${contextId}/pages/${pageId}?format=json`,
			data: {
				version: 0,
				widgets: [
					{ type: 'container', title: 'Group', gridX: 0, gridY: 0, gridWidth: 12, gridHeight: 8, settings: {} },
					{ type: 'text', gridX: 0, gridY: 0, gridWidth: 6, gridHeight: 2, settings: { text: 'Inside the group' }, parentIndex: 0 },
				],
			},
		})
		expect(saved.ok()).toBe(true)

		await page.goto(`/index.php/apps/tables/#/application/${contextId}/page/${pageId}`)
		const container = page.locator('[data-cy="containerWidget"]')
		await expect(container.getByText('Inside the group')).toBeVisible({ timeout: 30000 })

		await page.locator('[data-cy="gridPageEdit"]').click()
		await expect(container.locator('[data-cy="containerWidgetAdd"]')).toHaveCount(0)
		await page.getByRole('button', { name: 'Actions for Group' }).click()
		await page.getByRole('menuitem', { name: 'Add widget to this container' }).click()
		await page.locator('[data-cy="addWidgetType"] input').click()
		await expect(page.getByRole('option', { name: 'Text', exact: true })).toBeVisible()
		await expect(page.getByRole('option', { name: 'Tabs', exact: true })).toHaveCount(0)
		await expect(page.getByRole('option', { name: 'Container', exact: true })).toHaveCount(0)
	})

	test('Removing a container that holds widgets asks first, and keeps them when the user declines', async ({ userPage: { page, user } }) => {
		const { contextId, pageId } = await createApplicationWithPage(page.request, user, 'remove container app')
		const saved = await ocsRequest(page.request, user, {
			method: 'PATCH',
			url: `${API}/contexts/${contextId}/pages/${pageId}?format=json`,
			data: {
				version: 0,
				widgets: [
					{ type: 'container', title: 'Group', gridX: 0, gridY: 0, gridWidth: 12, gridHeight: 8, settings: {} },
					{ type: 'text', gridX: 0, gridY: 0, gridWidth: 6, gridHeight: 2, settings: { text: 'Inside the group' }, parentIndex: 0 },
				],
			},
		})
		expect(saved.ok()).toBe(true)

		await page.goto(`/index.php/apps/tables/#/application/${contextId}/page/${pageId}`)
		const container = page.locator('[data-cy="containerWidget"]')
		await expect(container.getByText('Inside the group')).toBeVisible({ timeout: 30000 })
		await page.locator('[data-cy="gridPageEdit"]').click()

		const removeGroup = async () => {
			await page.getByRole('button', { name: 'Actions for Group' }).click()
			await page.getByRole('menuitem', { name: 'Remove widget' }).click()
		}
		await removeGroup()
		const dialog = page.getByRole('dialog', { name: 'Remove this widget and what it holds?' })
		await expect(dialog.getByText('The widget inside it is removed too.')).toBeVisible()
		await dialog.getByRole('button', { name: 'Keep them' }).click()
		await expect(container.getByText('Inside the group')).toBeVisible()

		await removeGroup()
		await dialog.getByRole('button', { name: 'Remove all' }).click()
		await expect(container).toHaveCount(0)
		await expect(page.getByText('Inside the group')).toHaveCount(0)
	})

	test('Moving a container that holds a widget takes the widget along', async ({ userPage: { page, user } }) => {
		const { contextId, pageId } = await createApplicationWithPage(page.request, user, 'move container app')
		const saved = await ocsRequest(page.request, user, {
			method: 'PATCH',
			url: `${API}/contexts/${contextId}/pages/${pageId}?format=json`,
			data: {
				version: 0,
				widgets: [
					{ type: 'container', title: 'Group', gridX: 0, gridY: 0, gridWidth: 12, gridHeight: 8, settings: {} },
					{ type: 'text', gridX: 0, gridY: 0, gridWidth: 6, gridHeight: 2, settings: { text: 'Inside the group' }, parentIndex: 0 },
				],
			},
		})
		expect(saved.ok()).toBe(true)

		await page.goto(`/index.php/apps/tables/#/application/${contextId}/page/${pageId}`)
		const container = page.locator('[data-cy="containerWidget"]')
		await expect(container.getByText('Inside the group')).toBeVisible({ timeout: 30000 })
		await page.locator('[data-cy="gridPageEdit"]').click()
		await page.getByRole('button', { name: 'Actions for Group' }).click()
		await page.getByRole('menuitem', { name: 'Move down' }).click()
		await page.locator('[data-cy="gridPageSave"]').click()
		await expect(page.getByText('Page saved')).toBeVisible()

		const read = await ocsRequest(page.request, user, { method: 'GET', url: `${API}/contexts/${contextId}/pages/${pageId}?format=json` })
		const widgets = (await read.json()).ocs.data.widgets as Array<{ id: number, type: string, gridY: number, parentId: number | null }>
		const group = widgets.find(widget => widget.type === 'container')
		const child = widgets.find(widget => widget.type === 'text')
		expect(group?.gridY).toBe(1)
		expect(child?.parentId).toBe(group?.id)
		expect(child?.gridY).toBe(0)
		await expect(container.getByText('Inside the group')).toBeVisible()
	})

	test('A container in a container is refused', async ({ userPage: { page, user } }) => {
		const { contextId, pageId } = await createApplicationWithPage(page.request, user, 'nested container app')
		const nested = await page.request.fetch(`${API}/contexts/${contextId}/pages/${pageId}?format=json`, {
			method: 'PATCH',
			headers: { 'OCS-APIRequest': 'true', 'Content-Type': 'application/json', Authorization: basicAuth(user) },
			data: {
				version: 0,
				widgets: [
					{ type: 'container', gridX: 0, gridY: 0, gridWidth: 12, gridHeight: 8, settings: {} },
					{ type: 'container', gridX: 0, gridY: 0, gridWidth: 6, gridHeight: 4, settings: {}, parentIndex: 0 },
				],
			},
		})
		expect(nested.status()).toBe(400)
	})

	test('The border setting switches the card frame of the container, with no second frame inside it', async ({ userPage: { page, user } }) => {
		const { contextId, pageId } = await createApplicationWithPage(page.request, user, 'container border app')
		const saved = await ocsRequest(page.request, user, {
			method: 'PATCH',
			url: `${API}/contexts/${contextId}/pages/${pageId}?format=json`,
			data: {
				version: 0,
				widgets: [
					{ type: 'container', title: 'Framed', gridX: 0, gridY: 0, gridWidth: 6, gridHeight: 6, settings: { border: 'line' } },
					{ type: 'container', title: 'Open', gridX: 6, gridY: 0, gridWidth: 6, gridHeight: 6, settings: { border: 'none' } },
				],
			},
		})
		expect(saved.ok()).toBe(true)

		await page.goto(`/index.php/apps/tables/#/application/${contextId}/page/${pageId}`)
		const card = (title: string) => page.locator('[data-cy="gridItem"]', { has: page.getByRole('heading', { name: title }) }).locator('[data-cy="gridItemContent"]').first()
		await expect(card('Framed')).toBeVisible({ timeout: 30000 })
		const borderOf = (title: string) => card(title).evaluate(element => getComputedStyle(element).borderTopColor)
		expect(await borderOf('Framed')).not.toBe('rgba(0, 0, 0, 0)')
		expect(await borderOf('Open')).toBe('rgba(0, 0, 0, 0)')
		for (const title of ['Framed', 'Open']) {
			const inner = await card(title).locator('[data-cy="containerWidget"]').evaluate(element => getComputedStyle(element).borderTopWidth)
			expect(inner).toBe('0px')
		}
	})
})
