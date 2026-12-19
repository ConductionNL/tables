<!--
  - SPDX-FileCopyrightText: 2026 Nextcloud GmbH and Nextcloud contributors
  - SPDX-License-Identifier: AGPL-3.0-or-later
-->
<template>
	<fieldset class="page-actions-editor" data-cy="pageActionsEditor">
		<legend class="page-actions-editor__legend">
			{{ t('tables', 'Actions') }}
		</legend>
		<div v-for="(action, index) in modelValue"
			:key="action.id"
			class="page-actions-editor__row"
			:data-cy="'pageActionRow-' + index">
			<NcTextField :model-value="action.label"
				class="page-actions-editor__label"
				:label="t('tables', 'Label')"
				:maxlength="100"
				@update:model-value="label => change(index, { label })" />
			<NcSelect v-if="action.kind === 'open_page'"
				:model-value="pageOption(action.settings?.page)"
				class="page-actions-editor__page"
				:input-label="t('tables', 'Opens page')"
				:options="pageOptions"
				:clearable="false"
				label="label"
				@update:model-value="option => changeSettings(index, { page: option?.slug })" />
			<NcSelect v-else-if="action.kind === 'create_row'"
				:model-value="pageOption(action.settings?.page)"
				class="page-actions-editor__page"
				:input-label="t('tables', 'Opens the new row on')"
				:options="pageOptions"
				label="label"
				@update:model-value="option => changeSettings(index, { page: option?.slug ?? null })" />
			<NcButton variant="tertiary"
				:aria-label="t('tables', 'Remove action {label}', { label: action.label || index + 1 })"
				@click="remove(index)">
				<template #icon>
					<TrashCanOutline :size="20" />
				</template>
			</NcButton>
		</div>
		<NcButton variant="secondary" :disabled="modelValue.length >= 20 || pageOptions.length === 0" data-cy="pageActionAdd" @click="add">
			<template #icon>
				<Plus :size="20" />
			</template>
			{{ t('tables', 'Add action') }}
		</NcButton>
	</fieldset>
</template>

<script>
import { translate as t } from '@nextcloud/l10n'
import { NcButton, NcSelect, NcTextField } from '@nextcloud/vue'
import Plus from 'vue-material-design-icons/Plus.vue'
import TrashCanOutline from 'vue-material-design-icons/TrashCanOutline.vue'
import { contextPages, pageTitle } from '../../grid/gridLayout.js'

/**
 * Edits the actions of a page: each a label and, for the kinds that open one, a page of
 * the application. The value is the list the actions route takes.
 */
export default {
	name: 'PageActionsEditor',
	components: {
		NcButton,
		NcSelect,
		NcTextField,
		Plus,
		TrashCanOutline,
	},
	props: {
		modelValue: {
			type: Array,
			default: () => [],
		},
		context: {
			type: Object,
			default: null,
		},
	},
	emits: ['update:modelValue'],
	computed: {
		pageOptions() {
			return contextPages(this.context).map(page => ({ slug: page.slug, label: pageTitle(page) }))
		},
	},
	methods: {
		t,
		pageOption(slug) {
			return this.pageOptions.find(option => option.slug === slug) ?? null
		},
		change(index, fields) {
			this.$emit('update:modelValue', this.modelValue.map((action, i) => i === index ? { ...action, ...fields } : action))
		},
		// Keeps the settings this editor has no fields for yet, such as the values of a create row action
		changeSettings(index, fields) {
			this.change(index, { settings: { ...this.modelValue[index].settings, ...fields } })
		},
		remove(index) {
			this.$emit('update:modelValue', this.modelValue.filter((_, i) => i !== index))
		},
		add() {
			const taken = new Set(this.modelValue.map(action => action.id))
			let n = this.modelValue.length + 1
			while (taken.has('action-' + n)) {
				n++
			}
			this.$emit('update:modelValue', [...this.modelValue, { id: 'action-' + n, label: '', icon: null, kind: 'open_page', settings: { page: this.pageOptions[0]?.slug } }])
		},
	},
}
</script>

<style lang="scss" scoped>
.page-actions-editor {
	display: flex;
	flex-direction: column;
	gap: calc(2 * var(--default-grid-baseline));

	&__legend {
		font-weight: bold;
		margin-bottom: var(--default-grid-baseline);
	}

	&__row {
		display: flex;
		flex-wrap: wrap;
		align-items: flex-end;
		gap: calc(2 * var(--default-grid-baseline));
	}

	&__label,
	&__page {
		flex: 1 1 200px;
		min-width: 0;
	}
}
</style>
