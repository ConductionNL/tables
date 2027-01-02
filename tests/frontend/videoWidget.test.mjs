/*!
 * SPDX-FileCopyrightText: 2027 Nextcloud GmbH and Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

import assert from 'node:assert/strict'
import { describe, it } from 'node:test'
import { loadSfc } from './helpers/mountSfc.mjs'

/**
 * The video widget with the file lookup answered by the test, in the order the test settles it.
 *
 * @return {Promise<{resolve: Function, widget: object, lookups: Array}>} the widget state and its open lookups
 */
async function videoWidget() {
	const lookups = []
	const { component } = await loadSfc('src/modules/grid/widgets/VideoWidget.vue', {
		'@nextcloud/vue': stub => ({ NcEmptyContent: stub('NcEmptyContent') }),
		'vue-material-design-icons/VideoOffOutline.vue': stub => stub('VideoOffOutline'),
		'./ownFile.js': {
			findOwnFile: fileId => new Promise(resolve => lookups.push({ fileId, answer: resolve })),
		},
	})
	const widget = { ...component.data(), settings: {} }
	Object.defineProperty(widget, 'fileId', { get: () => component.computed.fileId.call(widget) })
	return { resolve: () => component.methods.resolve.call(widget), widget, lookups }
}

describe('VideoWidget', () => {
	it('keeps the file picked last when an earlier lookup answers after it', async () => {
		const { resolve, widget, lookups } = await videoWidget()
		widget.settings = { file: '11' }
		const first = resolve()
		widget.settings = { file: '12' }
		const second = resolve()
		lookups[1].answer({ url: 'https://cloud/remote.php/dav/files/u/new.mp4', name: 'new.mp4' })
		await second
		lookups[0].answer({ url: 'https://cloud/remote.php/dav/files/u/old.mp4', name: 'old.mp4' })
		await first
		assert.equal(widget.src, 'https://cloud/remote.php/dav/files/u/new.mp4')
		assert.equal(widget.loading, false)
	})

	it('shows the empty state for a file the viewer cannot find', async () => {
		const { resolve, widget, lookups } = await videoWidget()
		widget.settings = { file: '11' }
		const pending = resolve()
		lookups[0].answer(null)
		await pending
		assert.equal(widget.src, null)
		assert.equal(widget.loading, false)
	})
})
