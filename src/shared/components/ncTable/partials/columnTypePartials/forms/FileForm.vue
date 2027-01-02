<!--
  - SPDX-FileCopyrightText: 2026 Nextcloud GmbH and Nextcloud contributors
  - SPDX-License-Identifier: AGPL-3.0-or-later
-->
<template>
	<div class="file-form">
		<NcNoteCard type="info">
			{{ t('tables', 'Cells point at one file in Files. Who may open the file is decided by Files.') }}
		</NcNoteCard>
		<NcTextField v-model="acceptedTypesText"
			:label="t('tables', 'Accepted file types')"
			:helper-text="t('tables', 'Separate with commas, for example application/pdf, image/*. Leave empty to accept every type.')" />
	</div>
</template>

<script>
import { NcNoteCard, NcTextField } from '@nextcloud/vue'
import { translate as t } from '@nextcloud/l10n'

export default {
	name: 'FileForm',

	components: {
		NcNoteCard,
		NcTextField,
	},

	props: {
		column: {
			type: Object,
			default: null,
		},
		canSave: {
			type: Boolean,
			default: true,
		},
	},

	emits: ['update:custom-settings'],

	computed: {
		acceptedTypesText: {
			get() {
				const accepted = this.column?.customSettings?.acceptedMimeTypes
				return Array.isArray(accepted) ? accepted.join(', ') : ''
			},
			set(text) {
				const acceptedMimeTypes = text.split(',').map(entry => entry.trim()).filter(entry => entry !== '')
				this.$emit('update:custom-settings', { acceptedMimeTypes })
			},
		},
	},

	methods: {
		t,
	},
}
</script>

<style lang="scss" scoped>
.file-form {
	display: flex;
	flex-direction: column;
	gap: 8px;
	width: 100%;
}
</style>
