/**
 * SPDX-FileCopyrightText: 2026 Nextcloud GmbH and Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

import type { APIRequestContext } from '@playwright/test'
import { test, expect } from '../support/fixtures'
import type { TestUser } from '../support/api'
import { createTable, loadTable, openCreateColumnModal } from '../support/commands'

const tableTitle = 'Test calendar item'

/**
 * Puts an event or a task in the user's personal calendar.
 *
 * @param request request context
 * @param user owner of the calendar
 * @param uid iCalendar UID
 * @param summary title
 * @param kind event or task
 */
async function putCalendarItem(request: APIRequestContext, user: TestUser, uid: string, summary: string, kind: 'event' | 'task') {
	const component = kind === 'event'
		? ['BEGIN:VEVENT', `UID:${uid}`, 'DTSTAMP:20270101T000000Z', 'DTSTART:20270112T090000Z', 'DTEND:20270112T100000Z', `SUMMARY:${summary}`, 'END:VEVENT']
		: ['BEGIN:VTODO', `UID:${uid}`, 'DTSTAMP:20270101T000000Z', 'DUE:20270115T170000Z', `SUMMARY:${summary}`, 'END:VTODO']
	const res = await request.put(`/remote.php/dav/calendars/${user.userId}/personal/${uid}.ics`, {
		headers: {
			'Content-Type': 'text/calendar; charset=utf-8',
			Authorization: 'Basic ' + Buffer.from(`${user.userId}:${user.password}`).toString('base64'),
		},
		data: ['BEGIN:VCALENDAR', 'VERSION:2.0', 'PRODID:-//Tables tests//EN', ...component, 'END:VCALENDAR', ''].join('\r\n'),
	})
	expect(res.status(), await res.text()).toBeLessThan(300)
}

test.describe('Calendar item column', () => {
	test('a task-only column offers only tasks and shows the picked task', async ({ userPage: { page, user } }) => {
		// The personal calendar is created on first login; the fixture has logged in.
		await page.goto('/index.php/apps/tables')
		await putCalendarItem(page.request, user, 'pw-hearing-1', 'Hearing Smith', 'event')
		await putCalendarItem(page.request, user, 'pw-todo-1', 'Hearing notes', 'task')

		await createTable(page, tableTitle)
		await loadTable(page, tableTitle)

		await openCreateColumnModal(page, true)
		await page.locator('[data-cy="columnTypeFormInput"]').fill('Follow-up')
		await page.locator('.columnTypeSelection').click()
		await page.locator('.vs__dropdown-menu li').filter({ hasText: 'Calendar item' }).click()

		const events = page.locator('[data-cy="calendarKindEvent"]').getByRole('checkbox')
		const tasks = page.locator('[data-cy="calendarKindTask"]').getByRole('checkbox')
		await expect(events).toBeChecked()
		await expect(tasks).toBeChecked()
		await events.uncheck({ force: true })
		await tasks.uncheck({ force: true })
		await expect(page.getByText('Select at least one kind of item.')).toBeVisible()
		await tasks.check({ force: true })
		await expect(page.getByText('Select at least one kind of item.')).toHaveCount(0)

		await page.locator('.modal-container button').filter({ hasText: 'Save' }).click()
		await expect(page.locator('.custom-table table tr th .cell').filter({ hasText: 'Follow-up' }).first()).toBeVisible()

		await page.locator('button').filter({ hasText: 'Create row' }).click()
		const combobox = page.locator('.calendar-item-select input')
		await combobox.focus()
		await combobox.fill('Hearing')
		const options = page.locator('.vs__dropdown-menu li')
		await expect(options.filter({ hasText: 'Hearing notes' })).toBeVisible()
		await expect(options.filter({ hasText: 'Hearing Smith' })).toHaveCount(0)

		// Keyboard only: pick the highlighted option.
		await combobox.press('ArrowDown')
		await combobox.press('Enter')
		await page.locator('.modal-container button').filter({ hasText: 'Save' }).click()

		await expect(page.locator('.custom-table table tr td').filter({ hasText: 'Hearing notes' }).first()).toBeVisible()
	})

	test('the api refuses an event in a task-only column', async ({ userPage: { page, user } }) => {
		await page.goto('/index.php/apps/tables')
		await putCalendarItem(page.request, user, 'pw-hearing-2', 'Hearing Jones', 'event')
		const requesttoken = await page.evaluate(() => (window as unknown as { OC: { requestToken: string } }).OC.requestToken)
		const headers = { 'OCS-APIRequest': 'true', Accept: 'application/json', requesttoken }

		const table = await page.request.post('/ocs/v2.php/apps/tables/api/2/tables', { headers, data: { title: 'Calendar api' } })
		const tableId = (await table.json()).ocs.data.id
		const column = await page.request.post('/ocs/v2.php/apps/tables/api/2/columns/text', {
			headers,
			data: { baseNodeId: tableId, baseNodeType: 'table', title: 'Task', subtype: 'calendar', customSettings: { calendarKinds: ['task'] } },
		})
		expect(column.status()).toBe(200)
		const columnId = (await column.json()).ocs.data.id

		const row = await page.request.post(`/ocs/v2.php/apps/tables/api/2/tables/${tableId}/rows`, {
			headers,
			data: { data: { [columnId]: 'pw-hearing-2' } },
		})
		expect(row.status()).toBe(400)

		const wrongKinds = await page.request.post('/ocs/v2.php/apps/tables/api/2/columns/text', {
			headers,
			data: { baseNodeId: tableId, baseNodeType: 'table', title: 'Bad', subtype: 'calendar', customSettings: { calendarKinds: [] } },
		})
		expect(wrongKinds.status()).toBe(400)
	})
})
