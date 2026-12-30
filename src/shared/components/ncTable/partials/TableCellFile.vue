<!--
  - SPDX-FileCopyrightText: 2026 Nextcloud GmbH and Nextcloud contributors
  - SPDX-License-Identifier: AGPL-3.0-or-later
-->
<template>
	<div class="cell-file">
		<span v-if="noAccess"
			class="cell-file__no-access"
			data-cy="cellNoAccess"
			:title="t('tables', 'You have no access to this file in Files')">
			<LockIcon :size="16" />
			{{ t('tables', 'No access') }}
		</span>
		<a v-else-if="fileId"
			:href="fileUrl"
			class="cell-file__link"
			:title="fileName">
			<img v-if="previewUrl"
				:src="previewUrl"
				alt=""
				class="cell-file__preview"
				loading="lazy">
			{{ fileName }}
		</a>
		<div v-if="canEditCell()" class="cell-file__actions">
			<NcButton variant="tertiary"
				:aria-label="fileId ? t('tables', 'Replace file') : t('tables', 'Choose file')"
				:disabled="localLoading"
				@click="pickFile">
				<template #icon>
					<PaperclipIcon :size="20" />
				</template>
			</NcButton>
			<NcButton v-if="fileId && !column.mandatory"
				variant="tertiary"
				:aria-label="t('tables', 'Remove file')"
				:disabled="localLoading"
				@click="removeFile">
				<template #icon>
					<CloseIcon :size="20" />
				</template>
			</NcButton>
		</div>
	</div>
</template>

<script>
import { getFilePickerBuilder, FilePickerType } from '@nextcloud/dialogs'
import { generateUrl } from '@nextcloud/router'
import { translate as t } from '@nextcloud/l10n'
import { NcButton } from '@nextcloud/vue'
import PaperclipIcon from 'vue-material-design-icons/Paperclip.vue'
import CloseIcon from 'vue-material-design-icons/Close.vue'
import LockIcon from 'vue-material-design-icons/LockOutline.vue'
import cellEditMixin from '../mixins/cellEditMixin.js'

export default {
	name: 'TableCellFile',

	components: {
		NcButton,
		PaperclipIcon,
		CloseIcon,
		LockIcon,
	},

	mixins: [cellEditMixin],

	props: {
		column: {
			type: Object,
			default: () => {},
		},

		rowId: {
			type: Number,
			default: null,
		},

		/** the file as cells read it, { id, name, mimetype }, { accessible: false } when the user may not open it, or null; a row write answers the bare id */
		value: {
			type: [Object, Number],
			default: null,
		},
	},

	emits: [
		'input',
		'update:value',
	],

	computed: {
		// The cell holds a file the user may not open; the server gives neither its name nor its id
		noAccess() {
			return this.value?.accessible === false
		},

		fileId() {
			return typeof this.value === 'number' ? this.value : this.value?.id ?? null
		},

		fileName() {
			return this.value?.name ?? t('tables', 'File {id}', { id: this.fileId })
		},

		previewUrl() {
			const mimetype = this.value?.mimetype ?? ''
			if (!mimetype.startsWith('image/')) {
				return null
			}
			return generateUrl('/core/preview?fileId={id}&x=64&y=64&a=1', { id: this.fileId })
		},

		fileUrl() {
			return generateUrl('/f/{id}', { id: this.fileId })
		},

		acceptedMimeTypes() {
			const accepted = this.column?.customSettings?.acceptedMimeTypes
			return Array.isArray(accepted) ? accepted : []
		},
	},

	methods: {
		t,

		async pickFile() {
			const picker = getFilePickerBuilder(t('tables', 'Choose a file for this cell'))
				.setType(FilePickerType.Custom)
				.setMultiSelect(false)
				.setMimeTypeFilter(this.acceptedMimeTypes)
				.addButton({
					label: t('tables', 'Choose'),
					type: 'primary',
					callback: (nodes) => this.save(nodes[0]),
				})
				.build()
			try {
				await picker.pick()
			} catch (e) {
				// the dialog was closed without a choice
			}
		},

		async save(node) {
			if (!node?.fileid) {
				return
			}
			const file = { id: node.fileid, name: node.basename, mimetype: node.mime }
			const success = await this.updateCellValue(file.id)
			if (success) {
				this.$emit('input', file)
				this.$emit('update:value', file)
			}
			this.localLoading = false
		},

		async removeFile() {
			const success = await this.updateCellValue(null)
			if (success) {
				this.$emit('input', null)
				this.$emit('update:value', null)
			}
			this.localLoading = false
		},
	},
}
</script>

<style lang="scss" scoped>
.cell-file__no-access {
	display: inline-flex;
	align-items: center;
	gap: 4px;
	color: var(--color-text-maxcontrast);
	white-space: nowrap;
}

.cell-file {
	display: flex;
	align-items: center;
	gap: 4px;
	min-width: 0;
}

.cell-file__link {
	flex: 1 1 auto;
	min-width: 0;
	overflow: hidden;
	text-overflow: ellipsis;
	white-space: nowrap;
	text-decoration: underline;
}

.cell-file__preview {
	width: 32px;
	height: 32px;
	object-fit: cover;
	vertical-align: middle;
	margin-inline-end: 4px;
	border-radius: var(--border-radius);
}

.cell-file__actions {
	display: flex;
	flex: 0 0 auto;
}
</style>
