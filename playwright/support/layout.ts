/*!
 * SPDX-FileCopyrightText: 2027 Nextcloud GmbH and Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

import { expect, type Page } from '@playwright/test'

// Nextcloud clips #content, so a page that is too wide never widens the document: the app
// content (#app-content-vue) is the element that scrolls sideways. The document is measured too.
const SCROLLERS = ['html', '#app-content-vue']

/**
 * How far each element that can scroll the page sideways does, in pixels; only those that do.
 *
 * @param page the page
 */
export async function sidewaysOverflow(page: Page): Promise<Record<string, number>> {
	return page.evaluate((selectors) => {
		const overflow: Record<string, number> = {}
		for (const selector of selectors) {
			const element = document.querySelector(selector)
			const by = element ? element.scrollWidth - element.clientWidth : 0
			if (by > 0) {
				overflow[selector] = by
			}
		}
		return overflow
	}, SCROLLERS)
}

/**
 * Nothing scrolls the page sideways.
 *
 * @param page the page
 */
export async function expectNoSidewaysScroll(page: Page) {
	expect(await sidewaysOverflow(page), 'the page scrolls sideways').toEqual({})
}

/**
 * The sideways check goes red for an element that is too wide, so a green check means
 * something. It widens the app content for a moment and removes the element again.
 *
 * @param page the page
 */
export async function expectSidewaysCheckCanFail(page: Page) {
	await page.evaluate(() => {
		const wide = document.createElement('div')
		wide.id = 'sideways-check'
		wide.style.width = '2000px'
		wide.style.height = '1px'
		document.querySelector('#app-content-vue')?.appendChild(wide)
	})
	expect(Object.keys(await sidewaysOverflow(page)), 'the sideways check sees a widened page').toContain('#app-content-vue')
	await page.evaluate(() => document.getElementById('sideways-check')?.remove())
}
