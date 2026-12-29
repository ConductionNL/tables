/**
 * SPDX-FileCopyrightText: 2026 Nextcloud GmbH and Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
import { useManifestEditor } from '../../../src/shared/adapter/useManifestEditor.js'

const application = () => ({ id: 1, name: 'Crm', description: '', pages: [{ id: 10, title: 'Home', widgets: [] }, { id: 11, title: 'Leads', widgets: [] }] })

describe('useManifestEditor', () => {
	it('returns to the snapshot on Cancel and reports no changes', () => {
		const editor = useManifestEditor(application())
		editor.begin()
		editor.draft.name = 'Sales'
		editor.draft.pages[0].title = 'Start'
		editor.cancel()
		expect(editor.draft).to.deep.equal(application())
		expect(editor.editing).to.equal(false)
		expect(editor.changes()).to.deep.equal({ application: {}, pagesAdded: [], pagesChanged: [], pagesRemoved: [] })
	})

	it('reports only what changed, grouped by the route that saves it', () => {
		const editor = useManifestEditor(application())
		editor.begin()
		editor.draft.name = 'Sales'
		editor.draft.pages[0].title = 'Start'
		editor.draft.pages.splice(1, 1)
		editor.draft.pages.push({ title: 'Reports', widgets: [] })
		const changes = editor.changes()
		expect(changes.application).to.deep.equal({ name: 'Sales' })
		expect(changes.pagesChanged.map(page => page.id)).to.deep.equal([10])
		expect(changes.pagesRemoved).to.deep.equal([11])
		expect(changes.pagesAdded.map(page => page.title)).to.deep.equal(['Reports'])
	})

	it('does not change the application it was given', () => {
		const loaded = application()
		const editor = useManifestEditor(loaded)
		editor.begin()
		editor.draft.pages[0].title = 'Start'
		expect(loaded.pages[0].title).to.equal('Home')
	})
})
