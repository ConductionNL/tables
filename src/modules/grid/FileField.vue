<!--
  - SPDX-FileCopyrightText: 2026 Nextcloud GmbH and Nextcloud contributors
  - SPDX-License-Identifier: AGPL-3.0-or-later
-->
<template>
	<fieldset class="file-field">
		<legend class="file-field__label">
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
import { generateUrl } from '@nextcloud/router'

/** Side of the thumbnail next to the chosen file, in pixels. */
const THUMBNAIL_SIZE = 64

/**
 * Picks one file from Files and holds its node id as a string of digits.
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
		mimeTypes: {
			type: Array,
			default: () => [],
		},
	},
	emits: ['update:modelValue'],
	data() {
		return {
			fileName: '',
			previewFailed: false,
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
			return this.fileName || t('tables', 'File {fileId}', { fileId: this.modelValue })
		},
	},
	watch: {
		modelValue() {
			this.previewFailed = false
		},
	},
	methods: {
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
							this.fileName = node.basename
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
