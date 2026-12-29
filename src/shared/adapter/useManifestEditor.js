/**
 * SPDX-FileCopyrightText: 2026 Nextcloud GmbH and Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
import { reactive } from 'vue'

const copy = value => JSON.parse(JSON.stringify(value ?? null))
const same = (a, b) => JSON.stringify(a) === JSON.stringify(b)

/**
 * Edit-in-place state for an application as `api/2` loads it: a working copy, the snapshot it
 * started from, and the parts that changed, so Save sends each part to its own route.
 *
 * @param {object} application The application with its pages, each page with an id
 * @return {object} The reactive editor with begin, cancel and changes
 */
export function useManifestEditor(application) {
	const editor = reactive({
		editing: false,
		snapshot: copy(application),
		draft: copy(application),

		/**
		 * Starts editing from the application as it is now.
		 *
		 * @param {object} [current] The application, when it was loaded again
		 */
		begin(current = undefined) {
			if (current !== undefined) {
				editor.snapshot = copy(current)
			}
			editor.draft = copy(editor.snapshot)
			editor.editing = true
		},

		/**
		 * Returns the working copy to the snapshot, without a request.
		 */
		cancel() {
			editor.draft = copy(editor.snapshot)
			editor.editing = false
		},

		/**
		 * What changed against the snapshot, grouped by the route that saves it.
		 *
		 * @return {{application: object, pagesAdded: Array<object>, pagesChanged: Array<object>, pagesRemoved: Array<number>}} The changes; empty when nothing changed
		 */
		changes() {
			const before = editor.snapshot ?? {}
			const after = editor.draft ?? {}
			const fields = {}
			for (const key of Object.keys(after)) {
				if (key !== 'pages' && !same(before[key], after[key])) {
					fields[key] = after[key]
				}
			}
			const beforePages = new Map((before.pages ?? []).map(page => [page.id, page]))
			const afterIds = new Set((after.pages ?? []).map(page => page.id))
			return {
				application: fields,
				pagesAdded: (after.pages ?? []).filter(page => page.id === undefined || !beforePages.has(page.id)),
				pagesChanged: (after.pages ?? []).filter(page => beforePages.has(page.id) && !same(beforePages.get(page.id), page)),
				pagesRemoved: [...beforePages.keys()].filter(id => !afterIds.has(id)),
			}
		},
	})
	return editor
}
