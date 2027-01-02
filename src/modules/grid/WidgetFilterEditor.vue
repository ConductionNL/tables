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
		<NcNoteCard v-else-if="loadFailed" type="error" data-cy="widgetFilterLoadFailed">
			{{ t('tables', 'The source has no columns to filter on, or they could not be loaded.') }}
		</NcNoteCard>
		<template v-else-if="columns.length > 0">
			<NcNoteCard v-if="unresolved.length > 0" type="warning" data-cy="widgetFilterUnresolved">
				{{ t('tables', 'The filter names fields the source no longer has: {fields}. They are left out once you change the filter.', { fields: unresolved.join(', ') }) }}
			</NcNoteCard>
			<FilterForm v-model:filters="local"
				:columns="columns" />
		</template>
	</div>
</template>

<script>
import { t } from '@nextcloud/l10n'
import { NcNoteCard } from '@nextcloud/vue'
import FilterForm from '../main/partials/editViewPartials/filter/FilterForm.vue'
import { parseCol } from '../../shared/components/ncTable/mixins/columnParser.js'
import { useDataStore } from '../../store/data.js'

/**
 * Edits a widget's filter with the view filter form, as groups of conditions in the shape a
 * view stores, over the columns of the widget's source table or view.
 */
export default {
	name: 'WidgetFilterEditor',
	components: { FilterForm, NcNoteCard },
	props: {
		// The widget's source: { type: 'table' | 'view', id }
		target: { type: Object, default: null },
		modelValue: { type: Array, default: null },
		label: { type: String, required: true },
	},
	emits: ['update:modelValue'],
	data() {
		return {
			columns: [],
			// The groups being edited; the view filter form changes them in place
			local: [],
			loadFailed: false,
			request: 0,
		}
	},
	computed: {
		isFlat() {
			const value = this.modelValue ?? []
			return value.length > 0 && !Array.isArray(value[0])
		},
		// The fields of a flat filter that are no column of the source and no meta field
		unresolved() {
			if (!this.isFlat) {
				return []
			}
			return this.modelValue
				.filter(condition => this.columnIdOf(condition.field) === undefined)
				.map(condition => String(condition.field))
		},
		// A widget saved before filter groups holds a flat list; it is shown as one group
		groups() {
			const value = this.modelValue ?? []
			if (value.length === 0 || Array.isArray(value[0])) {
				return value
			}
			const group = value.flatMap(condition => {
				const columnId = this.columnIdOf(condition.field)
				return columnId === undefined ? [] : [{ columnId, operator: condition.operator || 'is-equal', value: condition.value }]
			})
			return group.length > 0 ? [group] : []
		},
	},
	watch: {
		groups: {
			immediate: true,
			handler(groups) {
				if (JSON.stringify(groups) !== JSON.stringify(this.local)) {
					this.local = JSON.parse(JSON.stringify(groups))
				}
			},
		},
		local: {
			deep: true,
			handler(local) {
				// only complete conditions are kept, as the view settings do
				const groups = local
					.map(group => group.filter(condition => condition.columnId !== null && condition.operator))
					.filter(group => group.length > 0)
				// a flat filter shown as a group is only written back once the builder changes it
				const shown = this.isFlat ? this.groups : (this.modelValue ?? [])
				if (JSON.stringify(groups) !== JSON.stringify(shown)) {
					this.$emit('update:modelValue', groups)
				}
			},
		},
		target: {
			immediate: true,
			handler() {
				this.load()
			},
		},
	},
	methods: {
		t,
		columnIdOf(field) {
			const metaIds = { id: -1, createdBy: -2, updatedBy: -3, createdAt: -4, updatedAt: -5 }
			const column = this.columns.find(candidate => candidate.technicalName === field || String(candidate.id) === String(field))
			return column?.id ?? metaIds[field]
		},
		async load() {
			const request = ++this.request
			this.columns = []
			this.loadFailed = false
			if (this.target === null) {
				return
			}
			const query = this.target.type === 'view' ? { viewId: this.target.id } : { tableId: this.target.id }
			// the store shows why a read failed and answers an empty list
			const columns = await useDataStore().getColumnsFromBE(query)
			// an answer for a source the builder has left is dropped
			if (request === this.request) {
				this.columns = (columns ?? []).map(parseCol)
				this.loadFailed = this.columns.length === 0
			}
		},
	},
}
</script>

<style lang="scss" scoped>
.widget-filter-editor__label {
	font-weight: bold;
}
</style>
