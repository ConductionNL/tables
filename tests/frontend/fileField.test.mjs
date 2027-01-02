/*!
 * SPDX-FileCopyrightText: 2027 Nextcloud GmbH and Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

import assert from 'node:assert/strict'
import { describe, it } from 'node:test'
import { loadSfc } from './helpers/mountSfc.mjs'

/**
 * The file field outside the app, without the core globals, with the file lookup answered
 * from the given names by node id.
 *
 * @param {object} names file names by node id; a missing id is a file the viewer cannot find
 * @return {Promise<object>} the field's state with its methods and file text
 */
async function fileField(names) {
	const { component } = await loadSfc('src/modules/grid/FileField.vue', {
		'@nextcloud/vue': stub => ({ NcButton: stub('NcButton') }),
		'@nextcloud/l10n': { translate: (app, text, vars = {}) => text.replace(/\{(\w+)\}/g, (_, key) => vars[key]) },
		'@nextcloud/dialogs': { getFilePickerBuilder: () => null, FilePickerType: {} },
		'@nextcloud/router': { generateUrl: url => url },
		'./widgets/ownFile.js': { findOwnFile: async fileId => (names[fileId] ? { url: '', name: names[fileId] } : null) },
	})
	const field = { ...component.data(), label: 'Video', mimeTypes: [], modelValue: '' }
	Object.defineProperty(field, 'fileText', { get: () => component.computed.fileText.call(field) })
	field.lookUpFileName = () => component.methods.lookUpFileName.call(field)
	return field
}

describe('FileField', () => {
	it('shows the name of the file a widget already uses', async () => {
		const field = await fileField({ 41: 'intro.mp4' })
		field.modelValue = '41'
		await field.lookUpFileName()
		assert.equal(field.fileText, 'intro.mp4')
	})

	it('shows the file id when the viewer cannot read the file', async () => {
		const field = await fileField({})
		field.modelValue = '42'
		await field.lookUpFileName()
		assert.equal(field.fileText, 'File 42')
	})

	it('does not show the name of the previous file for a new id', async () => {
		const field = await fileField({ 41: 'intro.mp4' })
		field.modelValue = '41'
		await field.lookUpFileName()
		field.modelValue = '43'
		assert.equal(field.fileText, 'File 43')
	})

	it('says no file is chosen without a file', async () => {
		const field = await fileField({})
		assert.equal(field.fileText, 'No file chosen')
	})
})
