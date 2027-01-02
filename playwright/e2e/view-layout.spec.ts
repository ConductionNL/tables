/*!
 * SPDX-FileCopyrightText: 2026 Nextcloud GmbH and Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

import { test, expect } from '../support/fixtures'
import type { Page } from '@playwright/test'
import {
	clickOnTableThreeDotMenu,
	createTable,
	createTextLineColumn,
	fillInValueTextLine,
	loadTable,
	loadView,
} from '../support/commands'
import { ocsRequest } from '../support/api'

const tableTitle = 'Layout mode test table'
const defaultViewTitle = 'Layout default table view'
const tilesViewTitle = 'Layout tiles view'
const galleryViewTitle = 'Layout gallery view'

async function setupLayoutTable(page: Page) {
	await createTable(page, tableTitle)
	await createTextLineColumn(page, 'preview', '', '', true)
	await createTextLineColumn(page, 'title', '', '', false)
	await createTextLineColumn(page, 'category', '', '', false)

	const addRow = async (preview: string, title: string, category: string) => {
		await page.locator('[data-cy="createRowBtn"]').click()
		await fillInValueTextLine(page, 'preview', preview)
		await fillInValueTextLine(page, 'title', title)
		await fillInValueTextLine(page, 'category', category)
		await page.locator('[data-cy="createRowSaveButton"]').click()
	}

	await addRow('not-a-preview-url', 'First layout row', 'Catalogue')
}

async function createLayoutView(page: Page, title: string, layout?: 'tiles' | 'gallery') {
	await loadTable(page, tableTitle)
	await clickOnTableThreeDotMenu(page, 'Create view')

	const titleInput = page.locator('[data-cy="viewSettingsDialogTitleInput"]')
	await titleInput.waitFor({ state: 'visible', timeout: 10000 })
	await titleInput.fill(title)

	if (layout) {
		await page.locator(`[data-cy="viewLayout${layout === 'tiles' ? 'Tiles' : 'Gallery'}"]`).click()
	}

	const createViewReqPromise = page.waitForResponse(
		response => response.url().includes('/apps/tables/view') && response.request().method() === 'POST',
	)
	await page.locator('[data-cy="modifyViewBtn"]').click()
	await createViewReqPromise

	await expect(page.locator('[data-cy="navigationViewItem"]').filter({ hasText: title }).first()).toBeVisible()
}

async function expectTableLayout(page: Page) {
	await expect(page.locator('[data-cy="customTableRow"]').filter({ hasText: 'First layout row' }).first()).toBeVisible()
	await expect(page.locator('[data-cy="tilesLayoutCard"]')).toHaveCount(0)
	await expect(page.locator('[data-cy="galleryLayoutCard"]')).toHaveCount(0)
}

async function expectTilesLayout(page: Page) {
	const cards = page.locator('[data-cy="tilesLayoutCard"]')
	await expect(cards).toHaveCount(1)
	await expect(cards.filter({ hasText: 'First layout row' }).first()).toBeVisible()
	await expect(page.locator('[data-cy="galleryLayoutBody"]')).toHaveCount(0)
	await expect(page.locator('[data-cy="customTableRow"]')).toHaveCount(0)
}

async function expectGalleryLayout(page: Page) {
	const cards = page.locator('[data-cy="galleryLayoutCard"]')
	await expect(cards).toHaveCount(1)

	const firstCard = cards.filter({ hasText: 'First layout row' }).first()
	await expect(firstCard).toBeVisible()
	await expect(firstCard.locator('[data-cy="galleryMetadataItem"]').filter({ hasText: 'category' })).toContainText('Catalogue')
	await expect(page.locator('[data-cy="customTableRow"]')).toHaveCount(0)
}

test.describe('View layout modes', () => {
	test('renders and persists table, tiles, and gallery layouts for views', async ({ userPage: { page } }) => {
		test.setTimeout(120000)
		await page.goto('/index.php/apps/tables')
		await setupLayoutTable(page)
		await loadTable(page, tableTitle)

		await createLayoutView(page, defaultViewTitle)
		await loadView(page, defaultViewTitle)
		await expectTableLayout(page)

		await createLayoutView(page, tilesViewTitle, 'tiles')
		await loadView(page, tilesViewTitle)
		await expectTilesLayout(page)

		await page.reload({ waitUntil: 'domcontentloaded' })
		await expect(page.locator('.icon-loading').first()).toBeHidden({ timeout: 10000 })
		await expectTilesLayout(page)

		await createLayoutView(page, galleryViewTitle, 'gallery')
		await loadView(page, galleryViewTitle)
		await expectGalleryLayout(page)

		await loadTable(page, tableTitle)
		await loadView(page, galleryViewTitle)
		await expectGalleryLayout(page)
	})

	test('a rich text card loads no image its text names and keeps only safe links', async ({ userPage: { page, user } }) => {
		const api1 = '/index.php/apps/tables/api/1'
		const tableId = (await (await ocsRequest(page.request, user, { method: 'POST', url: `${api1}/tables`, data: { title: 'Rich cards' } })).json()).id
		const columnIds: number[] = []
		for (const title of ['Notes', 'Heading']) {
			columnIds.push((await (await ocsRequest(page.request, user, { method: 'POST', url: `${api1}/tables/${tableId}/columns`, data: { title, type: 'text', subtype: 'rich', mandatory: false } })).json()).id)
		}
		const viewId = (await (await ocsRequest(page.request, user, { method: 'POST', url: `${api1}/tables/${tableId}/views`, data: { title: 'Rich gallery', layout: 'gallery' } })).json()).id
		await ocsRequest(page.request, user, { method: 'PUT', url: `${api1}/views/${viewId}`, data: { data: { columns: JSON.stringify(columnIds) } } })
		await ocsRequest(page.request, user, {
			method: 'POST',
			url: `${api1}/tables/${tableId}/rows`,
			data: {
				data: {
					[columnIds[0]]: 'Notes ![notes pixel](https://images.example.invalid/notes.png) [script](javascript:alert(1)) [site](https://example.invalid/)',
					[columnIds[1]]: 'Heading ![heading pixel](https://images.example.invalid/heading.png)',
				},
			},
		})

		const remoteRequests: string[] = []
		await page.route('https://images.example.invalid/**', route => {
			remoteRequests.push(route.request().url())
			return route.abort()
		})

		await page.goto(`/index.php/apps/tables/#/view/${viewId}`)
		const card = page.locator('[data-cy="galleryLayoutCard"]').first()
		await expect(card).toContainText('Heading')
		await expect(card.locator('[data-cy="galleryMetadataItem"]')).toContainText('Notes')

		await expect(card.locator('img[src*="example.invalid"]')).toHaveCount(0)
		await expect(card.getByRole('link', { name: 'heading pixel' })).toHaveAttribute('href', 'https://images.example.invalid/heading.png')
		await expect(card.getByRole('link', { name: 'notes pixel' })).toHaveAttribute('href', 'https://images.example.invalid/notes.png')
		await expect(card.getByRole('link', { name: 'site' })).toHaveAttribute('href', 'https://example.invalid/')
		await expect(card.getByRole('link', { name: 'script' })).toHaveCount(0)
		await expect(card.locator('[href^="javascript:"]')).toHaveCount(0)
		expect(remoteRequests).toEqual([])
	})
})
