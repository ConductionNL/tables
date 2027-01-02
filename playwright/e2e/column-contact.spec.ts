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
	const res = await request.put(`/remote.php/dav/addressbooks/users/${user.userId}/contacts/${encodeURIComponent(uid)}.vcf`, {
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

	test('a UID from another system is accepted on a write and on an application import', async ({ userPage: { page, user } }) => {
		await page.goto('/index.php/apps/tables')
		const suffix = Math.random().toString(36).slice(2, 8)
		const uid = `<crm contact ${suffix}>@example.com`
		await putContact(page.request, user, uid, 'Lee Okafor', 'Other system BV')
		const requesttoken = await page.evaluate(() => (window as unknown as { OC: { requestToken: string } }).OC.requestToken)
		const headers = { 'OCS-APIRequest': 'true', Accept: 'application/json', requesttoken }

		const table = await page.request.post('/ocs/v2.php/apps/tables/api/2/tables', { headers, data: { title: 'Contact uid' } })
		const tableId = (await table.json()).ocs.data.id
		const column = await page.request.post('/ocs/v2.php/apps/tables/api/2/columns/text', {
			headers,
			data: { baseNodeId: tableId, baseNodeType: 'table', title: 'Applicant', subtype: 'contact' },
		})
		const columnId = (await column.json()).ocs.data.id

		const row = await page.request.post(`/ocs/v2.php/apps/tables/api/2/tables/${tableId}/rows`, { headers, data: { data: { [columnId]: uid } } })
		expect(row.status(), await row.text()).toBe(200)
		const tooLong = await page.request.post(`/ocs/v2.php/apps/tables/api/2/tables/${tableId}/rows`, { headers, data: { data: { [columnId]: 'x'.repeat(256) } } })
		expect(tooLong.status()).toBe(400)
		expect((await tooLong.json()).ocs.data.message).toContain('must be a UID of at most 255 characters')

		await page.goto(`/index.php/apps/tables/#/table/${tableId}`)
		await expect(page.locator('.custom-table table tr td').filter({ hasText: 'Lee Okafor' }).first()).toBeVisible()

		const manifest = {
			format: 'nextcloud-tables-application',
			formatVersion: 1,
			application: { slug: `contact-uid-${suffix}`, name: `Contact uid ${suffix}`, icon: 'folder', description: '' },
			tables: [{
				slug: 'people',
				title: 'People',
				emoji: null,
				description: '',
				columns: [{ technicalName: 'applicant', title: 'Applicant', type: 'text', subtype: 'contact', mandatory: false, description: '', settings: {} }],
				views: [],
			}],
			dependencies: [],
			nodes: [{ type: 'table', table: 'people', permissions: 31 }],
			pages: [],
			menu: [],
			links: [],
			rows: { people: [{ uuid: crypto.randomUUID(), cells: { applicant: uid } }] },
		}
		const imported = await page.request.post('/ocs/v2.php/apps/tables/api/2/manifest/import', { headers, data: { manifest } })
		expect(imported.status(), await imported.text()).toBe(200)
		const importedData = (await imported.json()).ocs.data
		expect(importedData.rows.inserted).toBe(1)
		const rows = await page.request.get(`/ocs/v2.php/apps/tables/api/2/tables/${importedData.tables.people}/rows`, { headers })
		const cell = (await rows.json()).ocs.data.results[0].data[0].value
		expect(cell.uid).toBe(uid)
		expect(cell.displayName).toBe('Lee Okafor')
	})
})
