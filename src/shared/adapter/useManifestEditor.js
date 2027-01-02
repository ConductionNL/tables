/*!
 * SPDX-FileCopyrightText: 2026 Nextcloud GmbH and Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

import axios from '@nextcloud/axios'
import { generateOcsUrl } from '@nextcloud/router'
import { reactive } from 'vue'

const copy = value => JSON.parse(JSON.stringify(value ?? null))
const same = (a, b) => JSON.stringify(a) === JSON.stringify(b)

// The application fields the update route takes
const APPLICATION_FIELDS = ['name', 'iconName', 'description', 'nodes']
// The page fields the page update route takes, by the key the route expects
const PAGE_FIELDS = { slug: 'slug', title: 'title', icon: 'icon', description: 'description', widgets: 'widgets', settings: 'settings', nodeRelId: 'nodeRelId', node_rel_id: 'nodeRelId', form: 'form' }
// The page fields the server guards with the version of the page
const VERSIONED_FIELDS = ['widgets', 'settings']

/**
 * The pages of an application as a list. `GET /api/2/applications/{id}` keys them by id,
 * a caller may hold them as a list.
 *
 * @param {Array<object>|object|null|undefined} pages The pages
 * @return {Array<object>} The pages
 */
export function pageList(pages) {
	if (Array.isArray(pages)) {
		return pages
	}
	return pages && typeof pages === 'object' ? Object.values(pages) : []
}

/**
 * The nodes of an application as the update route takes them. The read keys them by
 * relation id with `node_id` and `node_type`; `nodeId` and `nodeType` are read too.
 *
 * @param {Array<object>|object} nodes The nodes as read
 * @return {Array<{id: number, type: number, permissions?: number, slug?: string}>} The nodes
 */
export function nodeInputs(nodes) {
	return pageList(nodes).map(node => {
		const input = { id: node.node_id ?? node.nodeId ?? node.id, type: node.node_type ?? node.nodeType ?? node.type }
		if (node.permissions !== undefined) {
			input.permissions = node.permissions
		}
		if (node.slug) {
			input.slug = node.slug
		}
		return input
	})
}

function applicationUrl(id, path = '') {
	return generateOcsUrl(`/apps/tables/api/2/applications/${id}${path}`)
}

/**
 * A save of the manifest editor stopped at a request; the earlier requests were written.
 */
export class ManifestSaveError extends Error {
	/**
	 * @param {Array<string>} saved What was written, as `application`, `page:<id>`, `page:new:<title>` or `page:removed:<id>`
	 * @param {Array<string>} unsaved What was not written, in the same form; the first one failed
	 * @param {Error} cause The error of the failed request
	 */
	constructor(saved, unsaved, cause) {
		super('Not every change of the application was saved.')
		this.name = 'ManifestSaveError'
		this.saved = saved
		this.unsaved = unsaved
		this.cause = cause
	}
}

/**
 * Edit-in-place state for an application as `api/2` loads it: a working copy, the snapshot it
 * started from, and the parts that changed, so Save sends each part to its own route.
 *
 * @param {object} application The application with its pages, as a list or keyed by id as api/2 returns them
 * @return {object} The reactive editor with begin, cancel, changes and save
 */
export function useManifestEditor(application) {
	const editor = reactive({
		editing: false,
		saving: false,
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
			const beforePages = new Map(pageList(before.pages).map(page => [page.id, page]))
			const afterPages = pageList(after.pages)
			const afterIds = new Set(afterPages.map(page => page.id))
			return {
				application: fields,
				pagesAdded: afterPages.filter(page => page.id === undefined || page.id === null || !beforePages.has(page.id)),
				pagesChanged: afterPages.filter(page => beforePages.has(page.id) && !same(beforePages.get(page.id), page)),
				pagesRemoved: [...beforePages.keys()].filter(id => !afterIds.has(id)),
			}
		},

		/**
		 * Saves what changed: the changed application fields in one request, then each changed,
		 * added and removed page through its page route. Nothing is sent when nothing changed.
		 * Each request that succeeds moves into the snapshot at once, with the id and version
		 * the server gave, so a later save, or a retry after a failed one, sends only what is
		 * still unsaved. After a full save editing ends.
		 *
		 * @return {Promise<{application: object|null, pages: Array<object>}>} The answers of the application and page routes
		 * @throws {ManifestSaveError} When a request failed; it lists what was saved and what not
		 */
		async save() {
			const id = editor.snapshot?.id ?? editor.draft?.id
			editor.snapshot.pages = pageList(editor.snapshot?.pages)
			editor.draft.pages = pageList(editor.draft?.pages)
			const changes = editor.changes()
			const before = new Map(pageList(editor.snapshot?.pages).map(page => [page.id, page]))
			const steps = []

			const fields = {}
			for (const key of APPLICATION_FIELDS) {
				if (key in changes.application) {
					fields[key] = key === 'nodes' ? nodeInputs(changes.application.nodes) : changes.application[key]
				}
			}
			if (Object.keys(fields).length > 0) {
				steps.push({
					name: 'application',
					run: () => axios.put(applicationUrl(id), fields),
					done: () => Object.keys(fields).forEach(key => { editor.snapshot[key] = copy(editor.draft[key]) }),
				})
			}
			const snapshotPage = (pageId, page) => {
				const pages = editor.snapshot.pages.filter(candidate => candidate.id !== pageId)
				editor.snapshot.pages = page ? [...pages, copy(page)] : pages
			}
			for (const page of changes.pagesChanged) {
				const body = {}
				const loaded = before.get(page.id)
				for (const [key, param] of Object.entries(PAGE_FIELDS)) {
					if (key in page && !same(page[key], loaded[key])) {
						body[param] = page[key]
					}
				}
				if (VERSIONED_FIELDS.some(key => key in body)) {
					body.version = loaded.version ?? 0
				}
				if (Object.keys(body).length > 0) {
					steps.push({
						name: `page:${page.id}`,
						run: () => axios.patch(applicationUrl(id, `/pages/${page.id}`), body),
						done: answer => {
							if (answer?.version !== undefined) {
								page.version = answer.version
							}
							snapshotPage(page.id, page)
						},
					})
				}
			}
			for (const page of changes.pagesAdded) {
				const body = { title: page.title, pageType: page.pageType ?? page.page_type ?? 'grid' }
				for (const key of ['slug', 'icon', 'description']) {
					if (page[key]) {
						body[key] = page[key]
					}
				}
				steps.push({
					name: `page:new:${page.title}`,
					run: () => axios.post(applicationUrl(id, '/pages'), body),
					done: answer => {
						page.id = answer?.id
						if (answer?.version !== undefined) {
							page.version = answer.version
						}
						snapshotPage(page.id, page)
					},
				})
			}
			for (const pageId of changes.pagesRemoved) {
				steps.push({
					name: `page:removed:${pageId}`,
					run: () => axios.delete(applicationUrl(id, `/pages/${pageId}`)),
					done: () => snapshotPage(pageId, null),
				})
			}

			editor.saving = true
			const saved = []
			const result = { application: null, pages: [] }
			try {
				for (const [index, step] of steps.entries()) {
					let answer
					try {
						answer = (await step.run()).data.ocs.data
					} catch (e) {
						throw new ManifestSaveError(saved, steps.slice(index).map(({ name }) => name), e)
					}
					saved.push(step.name)
					step.done(answer)
					if (step.name === 'application') {
						result.application = answer
					} else {
						result.pages.push(answer)
					}
				}
			} finally {
				editor.saving = false
			}
			editor.snapshot = copy(editor.draft)
			editor.editing = false
			return result
		},
	})
	return editor
}
