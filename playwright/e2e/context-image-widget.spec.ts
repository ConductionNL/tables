/**
 * SPDX-FileCopyrightText: 2026 Nextcloud GmbH and Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

import { type APIRequestContext } from '@playwright/test'
import { test, expect } from '../support/fixtures'
import { createRandomUser, ocsRequest, uploadFile, type TestUser } from '../support/api'
import * as fs from 'fs'
import * as path from 'path'
import { fileURLToPath } from 'url'

const __dirname = path.dirname(fileURLToPath(import.meta.url))

test.use({ viewport: { width: 1600, height: 1000 } })

const API = '/ocs/v2.php/apps/tables/api/2'

function basicAuth(user: TestUser) {
	return 'Basic ' + Buffer.from(`${user.userId}:${user.password}`).toString('base64')
}

async function fileId(request: APIRequestContext, user: TestUser, fileName: string): Promise<string> {
	const res = await request.fetch(`/remote.php/dav/files/${user.userId}/${fileName}`, {
		method: 'PROPFIND',
		headers: { Authorization: basicAuth(user), Depth: '0', 'Content-Type': 'application/xml' },
		data: '<?xml version="1.0"?><d:propfind xmlns:d="DAV:" xmlns:oc="http://owncloud.org/ns"><d:prop><oc:fileid/></d:prop></d:propfind>',
	})
	const id = /<oc:fileid>(\d+)<\/oc:fileid>/.exec(await res.text())?.[1]
	if (!id) {
		throw new Error('No file id for ' + fileName)
	}
	return id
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
	const page = await ocsRequest(request, user, { method: 'POST', url: `${API}/contexts/${contextId}/pages?format=json`, data: { title: 'Media' } })
	return { contextId, pageId: (await page.json()).ocs.data.id }
}

function imageWidget(file: string, alt: string, gridY = 0) {
	return { type: 'image', gridX: 0, gridY, gridWidth: 6, gridHeight: 4, settings: { file, alt } }
}

test.describe('Image widget', () => {
	test('Shows an image from Files with its alternative text, and an empty state for a file the viewer cannot read', async ({ userPage: { page, user }, request }) => {
		const photo = fs.readFileSync(path.join(__dirname, '../fixtures/photo-test-1.jpeg'))
		await uploadFile(page.request, user, 'image-widget.jpeg', 'image/jpeg', photo)
		const ownId = await fileId(page.request, user, 'image-widget.jpeg')
		const stranger = await createRandomUser(request)
		await uploadFile(request, stranger, 'private.jpeg', 'image/jpeg', photo)
		const strangerId = await fileId(request, stranger, 'private.jpeg')

		const { contextId, pageId } = await createApplicationWithPage(page.request, user, 'image app')
		const saved = await ocsRequest(page.request, user, {
			method: 'PATCH',
			url: `${API}/contexts/${contextId}/pages/${pageId}?format=json`,
			data: { version: 0, widgets: [imageWidget(ownId, 'Our team photo'), imageWidget(strangerId, 'Not ours', 4)] },
		})
		expect(saved.ok()).toBe(true)

		await page.goto(`/index.php/apps/tables/#/application/${contextId}/page/${pageId}`)
		await expect(page.getByRole('img', { name: 'Our team photo' })).toBeVisible({ timeout: 30000 })
		const empty = page.locator('[data-cy="imageWidgetEmpty"]')
		await expect(empty).toHaveCount(1, { timeout: 30000 })
		await expect(empty).toContainText('Image not available')
		await expect(page.getByRole('img', { name: 'Not ours' })).toHaveCount(0)
	})

	test('An image without alternative text is refused, and a reader cannot save one', async ({ userPage: { page, user }, request }) => {
		const { contextId, pageId } = await createApplicationWithPage(page.request, user, 'image rules app')
		const noAlt = await page.request.fetch(`${API}/contexts/${contextId}/pages/${pageId}?format=json`, {
			method: 'PATCH',
			headers: { 'OCS-APIRequest': 'true', 'Content-Type': 'application/json', Authorization: basicAuth(user) },
			data: { version: 0, widgets: [imageWidget('42', '')] },
		})
		expect(noAlt.status()).toBe(400)

		const reader = await createRandomUser(request)
		await ocsRequest(page.request, user, {
			method: 'POST',
			url: '/index.php/apps/tables/api/1/shares',
			data: { nodeId: contextId, nodeType: 'context', receiver: reader.userId, receiverType: 'user', permissionRead: true, displayMode: 2 },
		})
		const readerContext = await page.context().browser()!.newContext()
		const forbidden = await readerContext.request.fetch(`${API}/contexts/${contextId}/pages/${pageId}?format=json`, {
			method: 'PATCH',
			headers: { 'OCS-APIRequest': 'true', 'Content-Type': 'application/json', Authorization: basicAuth(reader) },
			data: { widgets: [imageWidget('42', 'Logo')] },
		})
		expect(forbidden.status()).toBe(403)
		await readerContext.close()
	})

	test('The image is picked from Files in the widget dialog', async ({ userPage: { page, user } }) => {
		const photo = fs.readFileSync(path.join(__dirname, '../fixtures/photo-test-1.jpeg'))
		await uploadFile(page.request, user, 'picked.jpeg', 'image/jpeg', photo)
		const { contextId, pageId } = await createApplicationWithPage(page.request, user, 'image picker app')

		await page.goto(`/index.php/apps/tables/#/application/${contextId}/page/${pageId}`)
		await page.locator('[data-cy="gridPageEdit"]').click({ timeout: 30000 })
		await page.locator('[data-cy="gridPageAddWidget"]').click()
		await page.locator('[data-cy="addWidgetType"] input').click()
		await page.getByRole('option', { name: 'Image', exact: true }).click()
		await page.locator('[data-cy="fileFieldPick"]').click()
		await page.getByRole('dialog').getByText('picked.jpeg').click()
		await page.getByRole('button', { name: 'Choose', exact: true }).click()
		await expect(page.locator('[data-cy="fileFieldName"]')).toHaveText('picked.jpeg')
		await page.locator('[data-cy="widgetFieldAlt"] input').fill('A picked photo')
		await page.locator('[data-cy="addWidgetSubmit"]').click()
		await page.locator('[data-cy="gridPageSave"]').click()
		await expect(page.getByRole('img', { name: 'A picked photo' })).toBeVisible({ timeout: 30000 })
	})
})
