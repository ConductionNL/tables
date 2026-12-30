/*!
 * SPDX-FileCopyrightText: 2026 Nextcloud GmbH and Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

import type { APIRequestContext } from '@playwright/test'
import { test, expect } from '../support/fixtures'
import type { TestUser } from '../support/api'
import { createTable, loadTable, openCreateColumnModal } from '../support/commands'

const tableTitle = 'Test contact'

/**
 * Puts a contact in the user's default address book.
 *
 * @param request request context
 * @param user owner of the address book
 * @param uid vCard UID
 * @param name full name
 * @param organisation organisation
 */
async function putContact(request: APIRequestContext, user: TestUser, uid: string, name: string, organisation: string) {
	const res = await request.put(`/remote.php/dav/addressbooks/users/${user.userId}/contacts/${uid}.vcf`, {
		headers: {
			'Content-Type': 'text/vcard; charset=utf-8',
			Authorization: 'Basic ' + Buffer.from(`${user.userId}:${user.password}`).toString('base64'),
		},
		data: ['BEGIN:VCARD', 'VERSION:3.0', `UID:${uid}`, `FN:${name}`, `ORG:${organisation}`, 'END:VCARD', ''].join('\r\n'),
	})
	expect(res.status(), await res.text()).toBeLessThan(300)
}

test.describe('Contact column', () => {
	test('a contact is picked by keyboard and shown by name', async ({ userPage: { page, user } }) => {
		await page.goto('/index.php/apps/tables')
		await putContact(page.request, user, 'pw-contact-1', 'Jan Jansen', 'Gemeente Test')
		await putContact(page.request, user, 'pw-contact-2', 'Anna de Vries', 'Supplier BV')

		await createTable(page, tableTitle)
		await loadTable(page, tableTitle)

		await openCreateColumnModal(page, true)
		await page.locator('[data-cy="columnTypeFormInput"]').fill('Applicant')
		await page.locator('.columnTypeSelection').click()
		await page.locator('.vs__dropdown-menu li').filter({ hasText: 'Contact' }).click()
		await expect(page.locator('.columnTypeSelection')).toContainText('Contact')
		await page.locator('.modal-container button').filter({ hasText: 'Save' }).click()
		await expect(page.locator('.custom-table table tr th .cell').filter({ hasText: 'Applicant' }).first()).toBeVisible()

		await page.locator('button').filter({ hasText: 'Create row' }).click()
		const combobox = page.locator('.contact-select input')
		// The picker is named by its column, so two contact columns read apart
		await expect(page.getByRole('combobox', { name: 'Applicant' })).toBeVisible()
		await combobox.focus()
		await combobox.fill('jans')
		const options = page.locator('.vs__dropdown-menu li')
		await expect(options.filter({ hasText: 'Jan Jansen' })).toBeVisible()
		await expect(options.filter({ hasText: 'Anna de Vries' })).toHaveCount(0)
		// Accounts on the instance are not offered.
		await combobox.fill(user.userId)
		await expect(page.locator('.vs__no-options')).toHaveText('No contacts found')

		await combobox.fill('jans')
		await expect(options.filter({ hasText: 'Jan Jansen' })).toBeVisible()
		await combobox.press('ArrowDown')
		await combobox.press('Enter')
		// At phone width the picked contact keeps room next to its details
		await page.setViewportSize({ width: 360, height: 740 })
		const picked = page.locator('.contact-option--inline .contact-option__title')
		await expect(picked).toHaveText('Jan Jansen')
		expect(await picked.evaluate(element => element.scrollWidth <= element.clientWidth)).toBe(true)
		await page.setViewportSize({ width: 1280, height: 720 })
		await page.locator('.modal-container button').filter({ hasText: 'Save' }).click()

		await expect(page.locator('.custom-table table tr td').filter({ hasText: 'Jan Jansen' }).first()).toBeVisible()
	})
})
