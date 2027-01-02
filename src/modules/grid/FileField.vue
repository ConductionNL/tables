<!--
  - SPDX-FileCopyrightText: 2026 Nextcloud GmbH and Nextcloud contributors
  - SPDX-License-Identifier: AGPL-3.0-or-later
-->
<template>
	<fieldset class="file-field">
		<legend class="file-field__label" :class="{ 'file-field__label--required': required }">
			{{ label }}
		</legend>
		<div class="file-field__row">
			<img v-if="previewUrl && !previewFailed"
				class="file-field__preview"
				:src="previewUrl"
				alt=""
				@error="previewFailed = true">
			<span class="file-field__name" data-cy="fileFieldName">
				{{ fileText }}
			</span>
			<NcButton data-cy="fileFieldPick" @click="pick">
				{{ modelValue ? t('tables', 'Change file') : t('tables', 'Choose a file') }}
			</NcButton>
		</div>
	</fieldset>
</template>

<script>
import { NcButton } from '@nextcloud/vue'
import { getFilePickerBuilder, FilePickerType } from '@nextcloud/dialogs'
import { translate as t } from '@nextcloud/l10n'
import { generateUrl } from '@nextcloud/router'
import { loadLatest } from './widgets/latestLoad.js'
import { findOwnFile } from './widgets/ownFile.js'

/** Side of the thumbnail next to the chosen file, in pixels. */
const THUMBNAIL_SIZE = 64

/**
 * Picks one file from Files and holds its node id as a string of digits. A file
 * chosen before shows its name as the viewer sees it, else its id.
 */
export default {
	name: 'FileField',
	components: {
		NcButton,
	},
	props: {
		modelValue: {
			type: String,
			default: '',
		},
		label: {
			type: String,
			required: true,
		},
		required: {
			type: Boolean,
			default: false,
		},
		mimeTypes: {
			type: Array,
			default: () => [],
		},
	},
	emits: ['update:modelValue'],
	data() {
		return {
			fileName: '',
			// the node id the file name belongs to
			fileNameOf: '',
			previewFailed: false,
			request: 0,
		}
	},
	computed: {
		previewUrl() {
			if (!this.modelValue) {
				return null
			}
			return generateUrl('/core/preview?fileId={fileId}&x={size}&y={size}&a=1', { fileId: this.modelValue, size: THUMBNAIL_SIZE })
		},
		fileText() {
			if (!this.modelValue) {
				return t('tables', 'No file chosen')
			}
			return (this.fileNameOf === this.modelValue && this.fileName) || t('tables', 'File {fileId}', { fileId: this.modelValue })
		},
	},
	watch: {
		modelValue: {
			immediate: true,
			handler() {
				this.previewFailed = false
				this.lookUpFileName()
			},
		},
	},
	methods: {
		t,
		/**
		 * Reads the name of the chosen file, unless the picker already gave it
		 */
		async lookUpFileName() {
			const fileId = this.modelValue
			if (!fileId || this.fileNameOf === fileId) {
				return
			}
			const request = ++this.request
			await loadLatest(
				() => request === this.request,
				() => [findOwnFile(fileId)],
				({ results }) => {
					this.fileName = results?.[0]?.name ?? ''
					this.fileNameOf = fileId
				},
			)
		},
		async pick() {
			const picker = getFilePickerBuilder(this.label)
				.setType(FilePickerType.Custom)
				.setMultiSelect(false)
				.setMimeTypeFilter(this.mimeTypes)
				.allowDirectories(false)
				.addButton({
					label: t('tables', 'Choose'),
					type: 'primary',
					callback: (nodes) => {
						const node = nodes[0]
						if (node?.fileid) {
							this.request++
							this.fileName = node.basename
							this.fileNameOf = String(node.fileid)
							this.$emit('update:modelValue', String(node.fileid))
						}
					},
				})
				.build()
			try {
				await picker.pick()
			} catch (error) {
				// Closing the picker without a choice keeps the current file
			}
		},
	},
}
</script>

<style lang="scss" scoped>
.file-field {
	border: none;
	padding: 0;
	margin: 0;
	min-width: 0;

	&__label {
		padding: 0;
		margin-bottom: var(--default-grid-baseline);

		// The mark has an empty alternative text, so it stays out of the accessible name
		&--required::after {
			content: ' *' / '';
		}
	}

	&__row {
		display: flex;
		flex-wrap: wrap;
		align-items: center;
		gap: calc(2 * var(--default-grid-baseline));
	}

	&__preview {
		width: 44px;
		height: 44px;
		object-fit: cover;
		border-radius: var(--border-radius);
	}

	&__name {
		flex: 1 1 8em;
		min-width: 0;
		overflow-wrap: anywhere;
	}
}
</style>
