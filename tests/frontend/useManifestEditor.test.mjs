/*!
 * SPDX-FileCopyrightText: 2027 Nextcloud GmbH and Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

import assert from 'node:assert/strict'
import { beforeEach, describe, it } from 'node:test'

globalThis.window = { location: { protocol: 'https:', host: 'cloud.example' }, _oc_webroot: '' }
const axios = (await import('@nextcloud/axios')).default
const { useManifestEditor } = await import('../../src/shared/adapter/useManifestEditor.js')

let requests = []
let nextId = 900
let failOn = null
const answer = data => ({ data: { ocs: { data } } })

beforeEach(() => {
	requests = []
	failOn = null
	axios.put = async (url, body) => { requests.push(['PUT', url, body]); return answer({ id: 1, ...body }) }
	axios.patch = async (url, body) => {
		requests.push(['PATCH', url, body])
		if (failOn === 'PATCH') {
			throw new Error('refused')
		}
		return answer({ id: Number(url.split('/').pop()), ...body, version: (body.version ?? 0) + 1 })
	}
	axios.post = async (url, body) => { requests.push(['POST', url, body]); return answer({ id: nextId++, ...body, version: 0 }) }
	axios.delete = async (url) => {
		requests.push(['DELETE', url])
		if (failOn === 'DELETE') {
			throw new Error('refused')
		}
		return answer({})
	}
})

const application = () => ({ id: 1, name: 'Office', pages: { 5: { id: 5, title: 'Home', widgets: [], version: 3, slug: 'home', settings: null } } })

describe('saving the manifest editor twice', () => {
	it('creates a new page once, and a second save changes only what changed since', async () => {
		const editor = useManifestEditor(application())
		editor.begin()
		editor.draft.pages = [...Object.values(editor.draft.pages), { title: 'Reports' }]
		await editor.save()
		editor.begin()
		editor.draft.name = 'Office 2'
		requests = []
		await editor.save()

		assert.deepEqual(requests.map(([method]) => method), ['PUT'])
	})

	it('sends the version the server gave after the first widget save', async () => {
		const editor = useManifestEditor(application())
		editor.begin()
		editor.draft.pages[5].widgets = [{ type: 'text' }]
		await editor.save()
		editor.begin()
		editor.draft.pages = editor.draft.pages.map?.(page => ({ ...page, widgets: [{ type: 'header' }] })) ?? Object.values(editor.draft.pages).map(page => ({ ...page, widgets: [{ type: 'header' }] }))
		requests = []
		await editor.save()

		assert.equal(requests[0][2].version, 4)
	})

	it('repeats only what failed when a save is retried after a failure', async () => {
		const start = application()
		start.pages[6] = { id: 6, title: 'Old', widgets: [], version: 0 }
		const editor = useManifestEditor(start)
		editor.begin()
		const home = { ...editor.draft.pages[5], title: 'Start' }
		editor.draft.pages = [home, { title: 'Reports' }]
		failOn = 'DELETE'
		await assert.rejects(editor.save())
		failOn = null
		requests = []
		await editor.save()

		assert.deepEqual(requests.map(([method]) => method), ['DELETE'])
	})
})

describe('the page fields the editor saves', () => {
	it('saves a changed slug and settings, with the version of the page', async () => {
		const editor = useManifestEditor(application())
		editor.begin()
		editor.draft.pages[5].slug = 'start'
		editor.draft.pages[5].settings = { columns: 2 }
		await editor.save()

		assert.deepEqual(requests[0][2], { slug: 'start', settings: { columns: 2 }, version: 3 })
	})
})
