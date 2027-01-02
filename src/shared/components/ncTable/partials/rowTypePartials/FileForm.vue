<!--
  - SPDX-FileCopyrightText: 2026 Nextcloud GmbH and Nextcloud contributors
  - SPDX-License-Identifier: AGPL-3.0-or-later
-->
<template>
	<RowFormWrapper :title="column.title" :mandatory="isMandatory(column)" :description="column.description">
		<div class="file-row-form">
			<span v-if="noAccess" class="file-row-form__name file-row-form__name--no-access" data-cy="cellNoAccess">
				<LockIcon :size="16" />
				{{ t('tables', 'No access') }}
			</span>
			<span v-else class="file-row-form__name">{{ value?.name ?? t('tables', 'No file chosen') }}</span>
			<NcButton :disabled="column.viewColumnInformation?.readonly" @click="pickFile">
				{{ value ? t('tables', 'Replace file') : t('tables', 'Choose file') }}
			</NcButton>
			<NcButton v-if="value && !column.mandatory"
				variant="tertiary"
				:disabled="column.viewColumnInformation?.readonly"
				@click="$emit('update:value', null)">
				{{ t('tables', 'Remove file') }}
			</NcButton>
		</div>
	</RowFormWrapper>
</template>

<script>
import { getFilePickerBuilder, FilePickerType } from '@nextcloud/dialogs'
import { translate as t } from '@nextcloud/l10n'
import { NcButton } from '@nextcloud/vue'
import LockIcon from 'vue-material-design-icons/LockOutline.vue'
import RowFormWrapper from './RowFormWrapper.vue'
import rowHelper from '../../../../components/ncTable/mixins/rowHelper.js'

export default {
	name: 'FileForm',

	components: {
		LockIcon,
		NcButton,
		RowFormWrapper,
	},

	mixins: [rowHelper],

	props: {
		column: {
			type: Object,
			default: null,
		},
		/**
		 * the file as cells read it, { id, name, mimetype }, or { accessible: false } for a file
		 * the user may not open; saved rows accept it as it is and keep the stored file
		 */
		value: {
			type: Object,
			default: null,
		},
	},

	emits: ['update:value'],

	computed: {
		/** the cell holds a file the user may not open; it can still be replaced or removed */
		noAccess() {
			return this.value?.accessible === false
		},
	},

	methods: {
		t,

		async pickFile() {
			const accepted = this.column?.customSettings?.acceptedMimeTypes
			const picker = getFilePickerBuilder(t('tables', 'Choose a file for this cell'))
				.setType(FilePickerType.Custom)
				.setMultiSelect(false)
				.setMimeTypeFilter(Array.isArray(accepted) ? accepted : [])
				.addButton({
					label: t('tables', 'Choose'),
					type: 'primary',
					callback: (nodes) => {
						const node = nodes[0]
						if (node?.fileid) {
							this.$emit('update:value', { id: node.fileid, name: node.basename, mimetype: node.mime })
						}
					},
				})
				.build()
			try {
				await picker.pick()
			} catch (e) {
				// the dialog was closed without a choice
			}
		},
	},
}
</script>

<style lang="scss" scoped>
.file-row-form {
	display: flex;
	flex-wrap: wrap;
	align-items: center;
	gap: 8px;
}

.file-row-form__name {
	overflow-wrap: anywhere;
}

.file-row-form__name--no-access {
	display: inline-flex;
	align-items: center;
	gap: 4px;
	color: var(--color-text-maxcontrast);
}
</style>
