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

function videoWidget(file: string, description = '', gridY = 0) {
	return { type: 'video', gridX: 0, gridY, gridWidth: 6, gridHeight: 5, settings: { file, description } }
}

async function shareApplication(request: APIRequestContext, owner: TestUser, contextId: number, receiver: TestUser) {
	await ocsRequest(request, owner, {
		method: 'POST',
		url: '/index.php/apps/tables/api/1/shares',
		data: { nodeId: contextId, nodeType: 'context', receiver: receiver.userId, receiverType: 'user', permissionRead: true, displayMode: 2 },
	})
}

async function openPageAs(browser, baseURL: string | undefined, user: TestUser, contextId: number, pageId: number) {
	const context = await browser.newContext({ baseURL })
	const page = await context.newPage()
	await page.goto('login')
	await page.fill('#user', user.userId)
	await page.fill('#password', user.password)
	await page.click('button[type=submit]')
	await page.waitForURL(url => !url.toString().includes('/login'))
	await page.goto(`apps/tables/#/application/${contextId}/page/${pageId}`)
	return { context, page }
}

test.describe('Video widget', () => {
	test('Plays a video from Files for the owner and for a reader it is shared with, and seeks', async ({ userPage: { page, user }, request, browser, baseURL }) => {
		const clip = fs.readFileSync(path.join(__dirname, '../fixtures/clip-test-1.mp4'))
		await uploadFile(page.request, user, 'video-widget.mp4', 'video/mp4', clip)
		const clipId = await fileId(page.request, user, 'video-widget.mp4')
		const { contextId, pageId } = await createApplicationWithPage(page.request, user, 'video app')
		const saved = await ocsRequest(page.request, user, {
			method: 'PATCH',
			url: `${API}/contexts/${contextId}/pages/${pageId}?format=json`,
			data: { version: 0, widgets: [videoWidget(clipId, 'Test pattern')] },
		})
		expect(saved.ok()).toBe(true)

		await page.goto(`/index.php/apps/tables/#/application/${contextId}/page/${pageId}`)
		const video = page.locator('[data-cy="videoWidgetVideo"]')
		await expect(video).toBeVisible({ timeout: 30000 })
		await expect(video).toHaveAttribute('aria-label', 'Test pattern')
		const seeked = await video.evaluate((v: HTMLVideoElement) => new Promise<number>(resolve => {
			const seek = () => {
				v.addEventListener('seeked', () => resolve(Math.round(v.currentTime)), { once: true })
				v.currentTime = 2
			}
			if (v.readyState >= 1) {
				seek()
			} else {
				v.addEventListener('loadedmetadata', seek, { once: true })
			}
		}))
		expect(seeked).toBe(2)

		const reader = await createRandomUser(request)
		await shareApplication(page.request, user, contextId, reader)
		await ocsRequest(page.request, user, {
			method: 'POST',
			url: '/ocs/v2.php/apps/files_sharing/api/v1/shares',
			data: { path: '/video-widget.mp4', shareType: 0, shareWith: reader.userId, permissions: 1 },
		})
		const asReader = await openPageAs(browser, baseURL, reader, contextId, pageId)
		await expect(asReader.page.locator('[data-cy="videoWidgetVideo"]')).toBeVisible({ timeout: 30000 })
		await expect(asReader.page.locator('[data-cy="videoWidgetVideo"]')).toHaveAttribute('src', new RegExp(`/files/${reader.userId}/`))
		await asReader.context.close()
	})

	test('A reader of the application who cannot read the file sees the empty state', async ({ userPage: { page, user }, request, browser, baseURL }) => {
		const clip = fs.readFileSync(path.join(__dirname, '../fixtures/clip-test-1.mp4'))
		await uploadFile(page.request, user, 'private.mp4', 'video/mp4', clip)
		const clipId = await fileId(page.request, user, 'private.mp4')
		const { contextId, pageId } = await createApplicationWithPage(page.request, user, 'private video app')
		await ocsRequest(page.request, user, {
			method: 'PATCH',
			url: `${API}/contexts/${contextId}/pages/${pageId}?format=json`,
			data: { version: 0, widgets: [videoWidget(clipId)] },
		})
		const reader = await createRandomUser(request)
		await shareApplication(page.request, user, contextId, reader)

		const asReader = await openPageAs(browser, baseURL, reader, contextId, pageId)
		const empty = asReader.page.locator('[data-cy="videoWidgetEmpty"]')
		await expect(empty).toBeVisible({ timeout: 30000 })
		await expect(empty).toContainText('Video not available')
		await expect(asReader.page.locator('[data-cy="videoWidgetVideo"]')).toHaveCount(0)
		await asReader.context.close()
	})

	test('A URL instead of a Files id is refused, and a reader cannot save a video widget', async ({ userPage: { page, user }, request }) => {
		const { contextId, pageId } = await createApplicationWithPage(page.request, user, 'video rules app')
		const url = await page.request.fetch(`${API}/contexts/${contextId}/pages/${pageId}?format=json`, {
			method: 'PATCH',
			headers: { 'OCS-APIRequest': 'true', 'Content-Type': 'application/json', Authorization: basicAuth(user) },
			data: { version: 0, widgets: [videoWidget('https://example.com/clip.mp4')] },
		})
		expect(url.status()).toBe(400)

		const reader = await createRandomUser(request)
		await shareApplication(page.request, user, contextId, reader)
		const forbidden = await request.fetch(`${API}/contexts/${contextId}/pages/${pageId}?format=json`, {
			method: 'PATCH',
			headers: { 'OCS-APIRequest': 'true', 'Content-Type': 'application/json', Authorization: basicAuth(reader) },
			data: { widgets: [videoWidget('42')] },
		})
		expect(forbidden.status()).toBe(403)
	})
})
