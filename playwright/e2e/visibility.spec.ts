/*!
 * SPDX-FileCopyrightText: 2026 Nextcloud GmbH and Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

import { test, expect, type APIRequestContext } from '@playwright/test'
import { addUserToGroup, createGroup, createRandomUser, ocsRequest, type TestUser } from '../support/api'

/**
 * Acceptance path 6: a menu entry, page and widget limited to a group disappear for a
 * member outside the group, with three accounts: the manager, a member in the group and
 * a member outside it. The filtering is on the server, so the API answers are checked.
 */

const API = '/ocs/v2.php/apps/tables/api/2/applications'

async function ocsData(request: APIRequestContext, user: TestUser, method: string, url: string, data?: Record<string, unknown>) {
	const res = await ocsRequest(request, user, { method, url: url + (url.includes('?') ? '&' : '?') + 'format=json', data })
	return (await res.json()).ocs.data
}

async function status(request: APIRequestContext, user: TestUser, url: string) {
	const res = await request.get(url + '?format=json', {
		headers: {
			'OCS-APIRequest': 'true',
			Authorization: 'Basic ' + Buffer.from(`${user.userId}:${user.password}`).toString('base64'),
		},
	})
	return res.status()
}

test.describe('Group visibility (acceptance path 6)', () => {
	test('a menu entry, page and widget limited to a group disappear for a member outside it', async ({ playwright, baseURL }) => {
		// one request context per account: a shared one would keep the first session cookie
		const admin = await playwright.request.newContext({ baseURL })
		const manager = await createRandomUser(admin)
		const inside = await createRandomUser(admin)
		const outside = await createRandomUser(admin)
		const group = 'visibility_' + Date.now()
		await createGroup(admin, group)
		await addUserToGroup(admin, inside.userId, group)
		const contexts = new Map<string, APIRequestContext>()
		for (const user of [manager, inside, outside]) {
			contexts.set(user.userId, await playwright.request.newContext({ baseURL }))
		}
		const as = (user: TestUser) => contexts.get(user.userId) as APIRequestContext

		const app = await ocsData(as(manager), manager, 'POST', API, { name: 'Visibility', iconName: 'star', description: '' })
		for (const member of [inside, outside]) {
			await ocsRequest(as(manager), manager, {
				method: 'POST',
				url: '/index.php/apps/tables/api/1/shares',
				data: { nodeId: app.id, nodeType: 'context', receiver: member.userId, receiverType: 'user', permissionRead: true, displayMode: 2 },
			})
		}

		const page = await ocsData(as(manager), manager, 'POST', `${API}/${app.id}/pages`, { title: 'Intake', slug: 'intake' })
		const saved = await ocsData(as(manager), manager, 'PATCH', `${API}/${app.id}/pages/${page.id}`, {
			version: page.version,
			widgets: [
				{ type: 'text', gridX: 0, gridY: 0, gridWidth: 4, gridHeight: 2, settings: { text: 'For everyone' } },
				{ type: 'text', gridX: 0, gridY: 2, gridWidth: 4, gridHeight: 2, settings: { text: 'For the group' } },
			],
		})
		const widgetId = saved.widgets[1].id
		const item = await ocsData(as(manager), manager, 'POST', `${API}/${app.id}/menu`, { title: 'Group link', target: { url: 'https://nextcloud.com' } })

		// the grid page, one of its widgets and the link are limited
		await ocsData(as(manager), manager, 'PUT', `${API}/${app.id}/menu/${item.id}/groups`, { groups: [group] })
		await ocsData(as(manager), manager, 'PUT', `${API}/${app.id}/pages/${page.id}/widgets/${widgetId}/groups`, { groups: [group] })
		const limited = await ocsData(as(manager), manager, 'PUT', `${API}/${app.id}/pages/${page.id}/groups`, { groups: [group] })
		expect(limited.groups).toEqual([group])

		// a member outside the group writes nothing
		expect(await as(outside).put(`${API}/${app.id}/pages/${page.id}/groups?format=json`, {
			headers: { 'OCS-APIRequest': 'true', Authorization: 'Basic ' + Buffer.from(`${outside.userId}:${outside.password}`).toString('base64') },
			data: { groups: [] },
		}).then((res) => res.status())).toBe(403)

		// inside the group: everything is there, without the groups
		const insideMenu = await ocsData(as(inside), inside, 'GET', `${API}/${app.id}/menu`)
		expect(insideMenu.map((entry: { id: number }) => entry.id)).toContain(item.id)
		expect(insideMenu.every((entry: object) => !('groups' in entry))).toBe(true)
		const insidePage = await ocsData(as(inside), inside, 'GET', `${API}/${app.id}/pages/${page.id}`)
		expect(insidePage.widgets.map((widget: { settings: { text: string } }) => widget.settings.text)).toEqual(['For everyone', 'For the group'])
		expect(Object.keys((await ocsData(as(inside), inside, 'GET', `${API}/${app.id}`)).pages)).toContain(String(page.id))

		// outside the group: the menu entry, the page and its widget are gone, the page answers 404
		const outsideMenu = await ocsData(as(outside), outside, 'GET', `${API}/${app.id}/menu`)
		expect(outsideMenu.map((entry: { id: number }) => entry.id)).not.toContain(item.id)
		expect(Object.keys((await ocsData(as(outside), outside, 'GET', `${API}/${app.id}`)).pages)).not.toContain(String(page.id))
		expect(await status(as(outside), outside, `${API}/${app.id}/pages/${page.id}`)).toBe(404)
		expect(await status(as(outside), outside, `${API}/${app.id}/pages/intake`)).toBe(404)

		// with the page open to everyone again, the widget of the group stays hidden
		await ocsData(as(manager), manager, 'PUT', `${API}/${app.id}/pages/${page.id}/groups`, { groups: [] })
		const outsidePage = await ocsData(as(outside), outside, 'GET', `${API}/${app.id}/pages/${page.id}`)
		expect(outsidePage.widgets.map((widget: { settings: { text: string } }) => widget.settings.text)).toEqual(['For everyone'])

		// the manager always sees everything with its groups
		const managerMenu = await ocsData(as(manager), manager, 'GET', `${API}/${app.id}/menu`)
		expect(managerMenu.find((entry: { id: number }) => entry.id === item.id).groups).toEqual([group])

		for (const context of [admin, ...contexts.values()]) {
			await context.dispose()
		}
	})
})
