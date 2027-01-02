/**
 * SPDX-FileCopyrightText: 2026 Nextcloud GmbH and Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

import { type APIRequestContext } from '@playwright/test'
import { test, expect } from '../support/fixtures'
import { ocsRequest, type TestUser } from '../support/api'

function todo(uid: string, summary: string, due: string): string {
	return [
		'BEGIN:VCALENDAR',
		'VERSION:2.0',
		'PRODID:-//Tables test//EN',
		'BEGIN:VTODO',
		`UID:${uid}`,
		'DTSTAMP:20270101T000000Z',
		`SUMMARY:${summary}`,
		`DUE:${due}`,
		'STATUS:NEEDS-ACTION',
		'END:VTODO',
		'END:VCALENDAR',
		'',
	].join('\r\n')
}

const CALENDAR = 'tasks'

function basic(user: TestUser): string {
	return 'Basic ' + Buffer.from(`${user.userId}:${user.password}`).toString('base64')
}

async function createTaskCalendar(request: APIRequestContext, user: TestUser) {
	const res = await request.fetch(`/remote.php/dav/calendars/${user.userId}/${CALENDAR}/`, {
		method: 'MKCALENDAR',
		headers: { 'Content-Type': 'application/xml', Authorization: basic(user) },
		data: '<c:mkcalendar xmlns:d="DAV:" xmlns:c="urn:ietf:params:xml:ns:caldav"><d:set><d:prop><d:displayname>Tasks</d:displayname><c:supported-calendar-component-set><c:comp name="VTODO"/></c:supported-calendar-component-set></d:prop></d:set></c:mkcalendar>',
	})
	expect(res.status()).toBe(201)
}

async function putTask(request: APIRequestContext, user: TestUser, uri: string, body: string) {
	const res = await request.put(`/remote.php/dav/calendars/${user.userId}/${CALENDAR}/${uri}`, {
		headers: { 'Content-Type': 'text/calendar', Authorization: basic(user) },
		data: body,
	})
	expect(res.ok()).toBeTruthy()
}

test.describe('Tasks linked to a row', () => {
	test.setTimeout(90000)

	test('the tasks route lists the linked tasks by due date with the late one marked', async ({ userPage: { page, user } }) => {
		const table = await (await ocsRequest(page.request, user, { method: 'POST', url: '/index.php/apps/tables/api/1/tables', data: { title: 'Task cases' } })).json()
		const column = await (await ocsRequest(page.request, user, {
			method: 'POST',
			url: `/index.php/apps/tables/api/1/tables/${table.id}/columns`,
			data: { title: 'Name', type: 'text', subtype: 'line', mandatory: false },
		})).json()
		const row = await (await ocsRequest(page.request, user, {
			method: 'POST',
			url: `/index.php/apps/tables/api/1/tables/${table.id}/rows`,
			data: { data: { [column.id]: 'Case 12' } },
		})).json()
		await createTaskCalendar(page.request, user)
		await putTask(page.request, user, 'late.ics', todo('late-1', 'File the permit', '20200101T090000Z'))
		await putTask(page.request, user, 'later.ics', todo('later-1', 'Call the applicant', '20990101T090000Z'))
		const base = new URL(page.url()).origin
		const linksUrl = `/ocs/v2.php/apps/tables/api/2/tables/${table.id}/rows/${row.id}/links`

		for (const task of ['later.ics', 'late.ics']) {
			await ocsRequest(page.request, user, {
				method: 'POST',
				url: linksUrl,
				data: { url: `${base}/index.php/apps/tasks/#/calendars/tasks/tasks/${task}`, linkType: 'related' },
			})
		}

		const tasks = (await (await ocsRequest(page.request, user, { method: 'GET', url: `/ocs/v2.php/apps/tables/api/2/tables/${table.id}/rows/${row.id}/tasks?format=json` })).json()).ocs.data
		expect(tasks.map((task: { title: string }) => task.title)).toEqual(['File the permit', 'Call the applicant'])
		expect(tasks.map((task: { overdue: boolean }) => task.overdue)).toEqual([true, false])
	})
})
