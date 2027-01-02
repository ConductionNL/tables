<!--
  - SPDX-FileCopyrightText: 2026 Nextcloud GmbH and Nextcloud contributors
  - SPDX-License-Identifier: AGPL-3.0-or-later
-->
<template>
	<NcDialog :name="title"
		size="normal"
		data-cy="rowFormDialog"
		@closing="$emit('close')">
		<div class="row-form-dialog">
			<NcNoteCard v-if="readOnly" type="info" data-cy="rowFormReadOnly">
				{{ t('tables', 'You may view this row, but not change it.') }}
			</NcNoteCard>
			<div v-for="column in shownColumns"
				:key="column.id"
				class="row-form-dialog__field"
				:data-cy="'rowFormField-' + column.id">
				<ColumnFormComponent v-model:value="values[column.id]"
					:column="column"
					:class="{ 'row-form-dialog__field--read-only': readOnly }"
					:inert="readOnly" />
				<NcNoteCard v-if="!readOnly && missing(column)" type="error">
					{{ t('tables', '"{columnTitle}" should not be empty', { columnTitle: column.title }) }}
				</NcNoteCard>
			</div>
		</div>
		<template #actions>
			<NcButton variant="tertiary" @click="$emit('close')">
				{{ readOnly ? t('tables', 'Close') : t('tables', 'Cancel') }}
			</NcButton>
			<NcButton v-if="!readOnly"
				variant="primary"
				data-cy="rowFormSave"
				:disabled="saving || invalid"
				@click="save">
				{{ t('tables', 'Save') }}
			</NcButton>
		</template>
	</NcDialog>
</template>

<script>
import { NcButton, NcDialog, NcNoteCard } from '@nextcloud/vue'
import { translate as t } from '@nextcloud/l10n'
import ColumnFormComponent from '../main/partials/ColumnFormComponent.vue'
import { useDataStore } from '../../store/data.js'
import { parseCol } from '../../shared/components/ncTable/mixins/columnParser.js'

/**
 * Edits one row of a table or view in a dialog: every column, or only the given ones for a
 * quick edit. It saves through the row route of the table or view the row was read from; a
 * user who may not edit sees the same fields read-only.
 */
export default {
	name: 'RowFormDialog',
	components: { ColumnFormComponent, NcButton, NcDialog, NcNoteCard },
	props: {
		/** The table or view the row was read from: `{ type: 'table'|'view', id }` */
		target: { type: Object, required: true },
		/** The row, with its cells in `data` as `{ columnId, value }` */
		row: { type: Object, required: true },
		/** The columns of the target */
		columns: { type: Array, required: true },
		/** Column ids to show for a quick edit; empty shows every column */
		fields: { type: Array, default: () => [] },
		/** Whether the user may only read the row */
		readOnly: { type: Boolean, default: false },
	},
	emits: ['close', 'saved'],
	data() {
		const values = {}
		for (const cell of this.row.data ?? []) {
			values[cell.columnId] = cell.value
		}
		return { values, saving: false }
	},
	computed: {
		title() {
			return this.fields.length > 0 ? t('tables', 'Quick edit') : t('tables', 'Edit row')
		},
		shownColumns() {
			const editable = this.columns.filter(column => column.id >= 0).map(column => (typeof column.isMeta === 'function' ? column : parseCol(column)))
			if (this.fields.length === 0) {
				return editable
			}
			return this.fields.map(id => editable.find(column => column.id === Number(id))).filter(Boolean)
		},
		invalid() {
			return this.shownColumns.some(column => this.missing(column))
		},
	},
	methods: {
		t,
		missing(column) {
			const value = this.values[column.id]
			return !!column.mandatory && (value === undefined || value === null || value === '' || (Array.isArray(value) && value.length === 0))
		},
		async save() {
			this.saving = true
			const data = this.shownColumns.map(column => ({ columnId: column.id, value: this.values[column.id] ?? '' }))
			try {
				const saved = await useDataStore().updateRow({
					id: this.row.id,
					isView: this.target.type === 'view',
					elementId: this.target.id,
					data,
				})
				if (saved !== false) {
					this.$emit('saved')
					this.$emit('close')
				}
			} finally {
				this.saving = false
			}
		},
	},
}
</script>

<style lang="scss" scoped>
.row-form-dialog {
	display: flex;
	flex-direction: column;
	gap: calc(2 * var(--default-grid-baseline));
	padding-block-end: calc(2 * var(--default-grid-baseline));

	&__field--read-only {
		opacity: .8;
	}
}
</style>
