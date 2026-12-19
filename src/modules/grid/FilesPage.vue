<!--
  - SPDX-FileCopyrightText: 2026 Nextcloud GmbH and Nextcloud contributors
  - SPDX-License-Identifier: AGPL-3.0-or-later
-->
<template>
	<div class="files-page" data-cy="filesPage">
		<div class="files-page__toolbar">
			<NcButton v-if="folder" :href="openInFilesUrl" data-cy="filesPageOpenInFiles">
				{{ t('tables', 'Open in Files') }}
			</NcButton>
			<NcButton v-if="canEdit" :disabled="saving" data-cy="filesPageChooseFolder" @click="chooseFolder">
				{{ t('tables', 'Choose folder') }}
			</NcButton>
		</div>
		<NcLoadingIcon v-if="loading" />
		<NcEmptyContent v-else-if="fileId === null"
			:name="t('tables', 'No folder chosen')"
			:description="t('tables', 'This page shows the contents of a folder once one is chosen.')" />
		<NcEmptyContent v-else-if="!folder"
			:name="t('tables', 'Folder not available')"
			:description="t('tables', 'The folder of this page does not exist or is not shared with you.')" />
		<NcEmptyContent v-else-if="entries.length === 0"
			:name="t('tables', 'Empty folder')"
			:description="t('tables', 'This folder has no files.')" />
		<ul v-else class="files-page__list">
			<li v-for="entry in entries" :key="entry.fileid">
				<a class="files-page__entry" :href="entryUrl(entry)" data-cy="filesPageEntry">
					<span class="files-page__name">{{ entry.basename }}</span>
					<span class="files-page__kind">{{ entry.type === 'folder' ? t('tables', 'Folder') : entry.mime }}</span>
				</a>
			</li>
		</ul>
	</div>
</template>

<script>
import { NcButton, NcEmptyContent, NcLoadingIcon } from '@nextcloud/vue'
import { FilePickerType, getFilePickerBuilder } from '@nextcloud/dialogs'
import { getClient, getDefaultPropfind, getRootPath, resultToNode } from '@nextcloud/files/dav'
import { generateUrl } from '@nextcloud/router'
import { mapActions } from 'pinia'
import { translate as t } from '@nextcloud/l10n'
import { folderSearchBody } from './gridLayout.js'
import { useTablesStore } from '../../store/store.js'

export default {
	name: 'FilesPage',

	components: { NcButton, NcEmptyContent, NcLoadingIcon },

	props: {
		page: { type: Object, required: true },
		context: { type: Object, required: true },
		canEdit: { type: Boolean, default: false },
	},

	emits: ['saved'],

	data() {
		return { loading: false, saving: false, folder: null, entries: [] }
	},

	computed: {
		fileId() {
			return this.page.config?.fileId ?? null
		},
		openInFilesUrl() {
			return generateUrl('/f/{fileId}', { fileId: this.fileId })
		},
	},

	watch: {
		fileId: {
			immediate: true,
			handler() {
				this.load()
			},
		},
	},

	methods: {
		t,
		...mapActions(useTablesStore, ['updateContextPage']),

		async load() {
			this.folder = null
			this.entries = []
			if (this.fileId === null) {
				return
			}
			this.loading = true
			try {
				const client = getClient()
				const found = await client.search('/', { details: true, data: folderSearchBody(getRootPath(), this.fileId) })
				const folder = found.data.results.map(result => resultToNode(result)).find(node => node.type === 'folder')
				if (folder) {
					const listing = await client.getDirectoryContents(getRootPath() + folder.path, { details: true, data: getDefaultPropfind() })
					this.entries = listing.data
						.map(result => resultToNode(result))
						.filter(node => node.fileid !== folder.fileid)
						.sort((a, b) => (a.type === b.type ? a.basename.localeCompare(b.basename) : (a.type === 'folder' ? -1 : 1)))
					this.folder = folder
				}
			} catch (error) {
				console.debug('The folder of a files page could not be read', error)
			} finally {
				this.loading = false
			}
		},

		entryUrl(entry) {
			return generateUrl('/f/{fileId}', { fileId: entry.fileid })
		},

		async chooseFolder() {
			const picker = getFilePickerBuilder(t('tables', 'Choose the folder this page shows'))
				.setType(FilePickerType.Custom)
				.setMultiSelect(false)
				.allowDirectories(true)
				.setMimeTypeFilter(['httpd/unix-directory'])
				.addButton({
					label: t('tables', 'Choose'),
					variant: 'primary',
					callback: nodes => this.saveFolder(nodes[0]?.fileid ?? null),
				})
				.build()
			try {
				await picker.pick()
			} catch {
				// closed without choosing
			}
		},

		async saveFolder(fileId) {
			if (fileId === null) {
				return
			}
			this.saving = true
			const page = await this.updateContextPage({
				contextId: this.context.id,
				pageId: this.page.id,
				data: { config: { fileId }, version: this.page.version },
			})
			this.saving = false
			if (page) {
				this.$emit('saved', page)
			}
		},
	},
}
</script>

<style lang="scss" scoped>
.files-page {
	padding: calc(var(--default-grid-baseline) * 4);

	&__toolbar {
		display: flex;
		flex-wrap: wrap;
		gap: var(--default-grid-baseline);
		margin-block-end: calc(var(--default-grid-baseline) * 4);
	}

	&__list {
		display: flex;
		flex-direction: column;
		gap: var(--default-grid-baseline);
	}

	&__entry {
		display: flex;
		flex-wrap: wrap;
		justify-content: space-between;
		gap: calc(var(--default-grid-baseline) * 2);
		padding: calc(var(--default-grid-baseline) * 2);
		border-radius: var(--border-radius-element);

		&:hover,
		&:focus-visible {
			background-color: var(--color-background-hover);
		}
	}

	&__name {
		overflow-wrap: anywhere;
	}

	&__kind {
		color: var(--color-text-maxcontrast);
	}
}
</style>
