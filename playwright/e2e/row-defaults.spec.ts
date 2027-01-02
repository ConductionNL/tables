/*!
 * SPDX-FileCopyrightText: 2026 Nextcloud GmbH and Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

import { type APIRequestContext } from '@playwright/test'
import { test, expect } from '../support/fixtures'
import { ocsRequest, type TestUser } from '../support/api'

const API = '/ocs/v2.php/apps/tables/api/2'
const ADMIN: TestUser = { userId: 'admin', password: 'admin' } as TestUser

async function json(request: APIRequestContext, user: TestUser, options: Parameters<typeof ocsRequest>[2]) {
	return (await (await ocsRequest(request, user, options)).json())
}

/**
 * A table with a mandatory name and a status that defaults to its first option.
 */
async function createTable(request: APIRequestContext, user: TestUser): Promise<{ tableId: number, nameId: number, statusId: number }> {
	const tableId = (await json(request, user, { method: 'POST', url: '/index.php/apps/tables/api/1/tables', data: { title: 'defaults on the server' } })).id
	const nameId = (await json(request, user, { method: 'POST', url: `/index.php/apps/tables/api/1/tables/${tableId}/columns`, data: { title: 'Name', type: 'text', subtype: 'line', mandatory: true } })).id
	const statusId = (await json(request, user, {
		method: 'POST',
		url: `/index.php/apps/tables/api/1/tables/${tableId}/columns`,
		data: { title: 'Status', type: 'selection', mandatory: false, selectionOptions: JSON.stringify([{ id: 1, label: 'Open' }, { id: 2, label: 'Closed' }]), selectionDefault: '1' },
	})).id
	return { tableId, nameId, statusId }
}

function cell(row: { data: Array<{ columnId: number, value: unknown }> }, columnId: number): unknown {
	return row.data.find(item => item.columnId === columnId)?.value ?? null
}

test.describe('The server stores the default of a column a new row leaves out', () => {
	test('A row created through the API without the column holds its default; one given empty stays empty', async ({ userPage: { page, user } }) => {
		const { tableId, nameId, statusId } = await createTable(page.request, user)

		const leftOut = (await json(page.request, user, { method: 'POST', url: `${API}/tables/${tableId}/rows?format=json`, data: { data: { [nameId]: 'Left out' } } })).ocs.data
		expect(String(cell(leftOut, statusId))).toBe('1')

		const empty = (await json(page.request, user, { method: 'POST', url: `${API}/tables/${tableId}/rows?format=json`, data: { data: { [nameId]: 'Given empty', [statusId]: null } } })).ocs.data
		const stored = (await json(page.request, user, { method: 'GET', url: `${API}/tables/${tableId}/rows/${empty.id}?format=json` })).ocs.data
		expect(cell(stored, statusId)).toBeNull()
	})

	test('A public form that does not ask a column stores its default', async ({ userPage: { page, user }, browser, baseURL, request }) => {
		await ocsRequest(request, ADMIN, { method: 'POST', url: '/ocs/v2.php/apps/provisioning_api/api/v1/config/apps/tables/public_forms_enabled', form: { value: '1' } })
		try {
			const { tableId, nameId, statusId } = await createTable(page.request, user)
			const context = (await json(page.request, user, {
				method: 'POST',
				url: `${API}/contexts?format=json`,
				data: { name: 'defaults intake', iconName: 'equalizer', description: '', nodes: [{ id: tableId, type: 0, permissions: 15 }] },
			})).ocs.data
			const pageId = (await json(page.request, user, {
				method: 'POST',
				url: `${API}/applications/${context.id}/form-pages?format=json`,
				data: { title: 'Report', nodeRelId: Object.values(context.nodes as Record<string, { id: number }>)[0].id, form: { steps: [{ title: 'You', columns: [nameId] }], confirmation: 'Thanks.' } },
			})).ocs.data.id
			const token = (await json(page.request, user, { method: 'POST', url: `${API}/applications/${context.id}/pages/${pageId}/share?format=json`, data: {} })).ocs.data.shareToken

			const visitor = await browser.newContext({ baseURL })
			const form = await visitor.newPage()
			await form.goto(`/index.php/apps/tables/s/${token}`)
			await form.locator('[data-cy="Name"] input').fill('A visitor')
			await form.locator('[data-cy="formPageSubmit"]').click()
			await expect(form.locator('[data-cy="formPageConfirmation"]')).toBeVisible()
			await visitor.close()

			const rows = await json(page.request, user, { method: 'GET', url: `/index.php/apps/tables/api/1/tables/${tableId}/rows` })
			expect(rows).toHaveLength(1)
			expect(String(cell(rows[0], statusId))).toBe('1')
		} finally {
			await ocsRequest(request, ADMIN, { method: 'POST', url: '/ocs/v2.php/apps/provisioning_api/api/v1/config/apps/tables/public_forms_enabled', form: { value: '0' } })
		}
	})
})
