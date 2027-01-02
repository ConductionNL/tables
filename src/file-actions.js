/**
 * SPDX-FileCopyrightText: 2024 Nextcloud GmbH and Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
import { registerFileAction, registerSidebarTab } from '@nextcloud/files'
import { spawnDialog } from '@nextcloud/vue/functions/dialog'
import tablesIcon from '@mdi/svg/svg/table-large.svg?raw'

import '@nextcloud/dialogs/style.css'
import { translate as t } from '@nextcloud/l10n'

const validMimeTypes = [
	'text/csv',
	'text/html',
	'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet',
	'application/vnd.ms-excel',
	'application/vnd.oasis.opendocument.spreadsheet',
]

registerFileAction({
	id: 'import-to-tables',
	displayName: () => t('tables', 'Import into Tables'),
	iconSvgInline: () => tablesIcon,

	enabled: (files) => {
		// Nextcloud v33 introduces `nodes` property
		const file = files[0] ?? files.nodes[0]

		return file.type === 'file' && validMimeTypes.includes(file.mime)
	},

	exec: async (file) => {
		// Nextcloud v33 introduces `nodes` property
		if (file.nodes) {
			file = file.nodes[0]
		}
		const { default: FileActionImport } = await import('./modules/modals/FileActionImport.vue')
		spawnDialog(FileActionImport, { file })
		return null
	},
})

registerSidebarTab({
	id: 'tables-row-links',
	displayName: t('tables', 'Rows'),
	iconSvgInline: tablesIcon,
	order: 90,
	tagName: 'tables-file-row-links',
	enabled: ({ node }) => node.type === 'file',
	onInit: async () => {
		if (customElements.get('tables-file-row-links')) {
			return
		}
		const { defineCustomElement } = await import('vue')
		const { default: FileRowLinks } = await import('./modules/files/FileRowLinks.vue')
		customElements.define('tables-file-row-links', defineCustomElement(FileRowLinks, { shadowRoot: false }))
	},
})
