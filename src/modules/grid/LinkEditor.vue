<!--
  - SPDX-FileCopyrightText: 2026 Nextcloud GmbH and Nextcloud contributors
  - SPDX-License-Identifier: AGPL-3.0-or-later
-->
<template>
	<fieldset class="link-editor">
		<legend class="link-editor__legend">
			{{ label }}
		</legend>
		<NcSelect class="link-editor__input"
			:model-value="kindOption"
			:input-label="t('tables', 'Opens a')"
			:options="kinds"
			:clearable="false"
			:required="required"
			label="label"
			@update:model-value="option => update({ kind: option?.value ?? 'page' })" />
		<NcTextField class="link-editor__input"
			:model-value="modelValue?.target ?? ''"
			:label="targetLabel"
			:type="kind === 'url' ? 'url' : 'text'"
			:required="required"
			@update:model-value="target => update({ target })" />
	</fieldset>
</template>

<script>
import { NcSelect, NcTextField } from '@nextcloud/vue'
import { translate as t } from '@nextcloud/l10n'

/**
 * Edits a link target: the kind (page, table, view or URL) and the page slug, the
 * table or view id, or the URL.
 */
export default {
	name: 'LinkEditor',
	components: { NcSelect, NcTextField },
	props: {
		modelValue: {
			type: Object,
			default: null,
		},
		label: {
			type: String,
			required: true,
		},
		required: {
			type: Boolean,
			default: false,
		},
	},
	emits: ['update:modelValue'],
	computed: {
		kinds() {
			return [
				{ value: 'page', label: t('tables', 'Page') },
				{ value: 'table', label: t('tables', 'Table') },
				{ value: 'view', label: t('tables', 'View') },
				{ value: 'url', label: t('tables', 'Web address') },
			]
		},
		kind() {
			return this.modelValue?.kind ?? 'page'
		},
		kindOption() {
			return this.kinds.find(option => option.value === this.kind)
		},
		targetLabel() {
			return {
				page: t('tables', 'Page slug'),
				table: t('tables', 'Table ID'),
				view: t('tables', 'View ID'),
				url: t('tables', 'Web address'),
			}[this.kind]
		},
	},
	methods: {
		/**
		 * @param {object} change the changed part of the link
		 */
		update(change) {
			this.$emit('update:modelValue', { kind: this.kind, target: this.modelValue?.target ?? '', ...change })
		},
	},
}
</script>

<style lang="scss" scoped>
.link-editor {
	&__legend {
		font-weight: bold;
	}

	&__input {
		width: 100%;
		margin-top: var(--default-grid-baseline);
	}
}
</style>
