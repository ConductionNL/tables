<!--
  - SPDX-FileCopyrightText: 2026 Nextcloud GmbH and Nextcloud contributors
  - SPDX-License-Identifier: AGPL-3.0-or-later
-->
<template>
	<div class="widget-filter-editor" data-cy="widgetFilterEditor">
		<p class="widget-filter-editor__label">
			{{ label }}
		</p>
		<p v-if="target === null" class="widget-filter-editor__hint">
			{{ t('tables', 'Choose a source first') }}
		</p>
		<FilterForm v-else-if="columns.length > 0"
			:filters="modelValue ?? []"
			:columns="columns"
			@update:filters="filters => $emit('update:modelValue', filters)" />
	</div>
</template>

<script>
import { t } from '@nextcloud/l10n'
import FilterForm from '../main/partials/editViewPartials/filter/FilterForm.vue'
import { parseCol } from '../../shared/components/ncTable/mixins/columnParser.js'
import { useDataStore } from '../../store/data.js'

/**
 * Edits a widget's filter in the rows listing's syntax with the view filter form,
 * over the columns of the widget's source table or view.
 */
export default {
	name: 'WidgetFilterEditor',
	components: { FilterForm },
	props: {
		// The widget's source: { type: 'table' | 'view', id }
		target: { type: Object, default: null },
		modelValue: { type: Array, default: null },
		label: { type: String, required: true },
	},
	emits: ['update:modelValue'],
	data() {
		return { columns: [] }
	},
	watch: {
		target: {
			immediate: true,
			handler() {
				this.load()
			},
		},
	},
	methods: {
		t,
		async load() {
			this.columns = []
			if (this.target === null) {
				return
			}
			const query = this.target.type === 'view' ? { viewId: this.target.id } : { tableId: this.target.id }
			const columns = await useDataStore().getColumnsFromBE(query)
			this.columns = (columns ?? []).map(parseCol)
		},
	},
}
</script>

<style lang="scss" scoped>
.widget-filter-editor__label {
	font-weight: bold;
}
</style>
