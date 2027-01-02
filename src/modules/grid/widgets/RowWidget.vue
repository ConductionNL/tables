<!--
  - SPDX-FileCopyrightText: 2026 Nextcloud GmbH and Nextcloud contributors
  - SPDX-License-Identifier: AGPL-3.0-or-later
-->
<template>
	<div class="row-widget" data-cy="rowWidget">
		<p v-if="!target" class="row-widget__empty" data-cy="rowWidgetNoRow">
			{{ editable ? t('tables', 'Shows the row a detail page is open on') : t('tables', 'No row to show') }}
		</p>
		<NcLoadingIcon v-else-if="loading" :size="32" class="row-widget__loading" />
		<p v-else-if="!row" class="row-widget__empty">
			{{ t('tables', 'This row could not be found') }}
		</p>
		<dl v-else class="row-widget__list">
			<div v-for="item in items" :key="item.key" class="row-widget__item">
				<dt>{{ item.label }}</dt>
				<dd v-if="item.column && editingId === item.column.id"
					class="row-widget__editor"
					data-cy="rowWidgetEditor"
					@keydown.esc.stop="cancel"
					@keydown.enter="onEnter">
					<ColumnFormComponent v-model:value="draft" :column="item.column" />
					<div class="row-widget__editor-actions">
						<NcButton variant="primary"
							:aria-label="t('tables', 'Save {column}', { column: item.label })"
							:disabled="saving"
							data-cy="rowWidgetSave"
							@click="save">
							<template #icon>
								<Check :size="20" />
							</template>
						</NcButton>
						<NcButton variant="tertiary"
							:aria-label="t('tables', 'Cancel')"
							:disabled="saving"
							@click="cancel">
							<template #icon>
								<Close :size="20" />
							</template>
						</NcButton>
					</div>
				</dd>
				<dd v-else-if="item.column && canEdit && !item.contact">
					<button :ref="'value-' + item.column.id"
						type="button"
						class="row-widget__value"
						:aria-label="t('tables', 'Change {column}: {value}', { column: item.label, value: item.value || '–' })"
						data-cy="rowWidgetValue"
						@click="edit(item.column)">
						{{ item.value || '–' }}
					</button>
				</dd>
				<dd v-else>
					<TableCellContact v-if="item.contact" :column="item.column" :value="item.raw" />
					<template v-else>
						{{ item.value || '–' }}
					</template>
				</dd>
			</div>
		</dl>
	</div>
</template>

<script>
import { NcButton, NcLoadingIcon } from '@nextcloud/vue'
import { translate as t } from '@nextcloud/l10n'
import { mapActions, mapState } from 'pinia'
import Check from 'vue-material-design-icons/Check.vue'
import Close from 'vue-material-design-icons/Close.vue'
import ColumnFormComponent from '../../main/partials/ColumnFormComponent.vue'
import permissionsMixin from '../../../shared/components/ncTable/mixins/permissionsMixin.js'
import { useDataStore } from '../../../store/data.js'
import TableCellContact from '../../../shared/components/ncTable/partials/TableCellContact.vue'
import { ColumnTypes } from '../../../shared/components/ncTable/mixins/columnHandler.js'
import { useTablesStore } from '../../../store/store.js'
import { emit } from '@nextcloud/event-bus'
import { EDIT_IN_PLACE } from '../../detail/DetailRowLock.vue'
import { rowFields, rowMetadata } from '../gridLayout.js'

/**
 * Shows the fields or the metadata of the row a detail page is open on.
 */
export default {
	name: 'RowWidget',
	components: {
		Check,
		Close,
		ColumnFormComponent,
		NcButton,
		NcLoadingIcon,
		TableCellContact,
	},
	mixins: [permissionsMixin],
	inject: {
		gridDetailRow: { default: () => () => null },
	},
	props: {
		settings: {
			type: Object,
			required: true,
		},
		// The prompt that explains the widget only shows while the page is edited
		editable: {
			type: Boolean,
			default: false,
		},
	},
	data() {
		return {
			loading: false,
			row: null,
			// The column whose value is being changed in place, and its new value
			editingId: null,
			draft: null,
			saving: false,
		}
	},
	computed: {
		...mapState(useDataStore, ['getColumns']),
		...mapState(useTablesStore, ['tables']),
		// A user who may change the row changes a field on its value
		canEdit() {
			const table = this.tables.find(candidate => candidate.id === this.target?.tableId)
			return this.settings.part !== 'metadata' && !!table && this.canUpdateData(table)
		},
		target() {
			return this.gridDetailRow()
		},
		targetKey() {
			return this.target ? this.target.tableId + ':' + this.target.rowId : null
		},
		items() {
			if (this.settings.part === 'metadata') {
				return rowMetadata(this.row)
			}
			const columns = this.getColumns(false, this.target.tableId) ?? []
			const cells = new Map((this.row?.data ?? []).map(cell => [cell.columnId, cell.value]))
			// A contact is looked up as the viewer sees it, so one they may not see says so
			return rowFields(this.row, columns).map(item => {
				const column = columns.find(candidate => 'column-' + candidate.id === item.key) ?? null
				const raw = cells.get(column?.id)
				return column?.type === ColumnTypes.TextContact && raw ? { ...item, contact: true, column, raw } : { ...item, column }
			})
		},
	},
	watch: {
		targetKey: {
			immediate: true,
			handler() {
				this.load()
			},
		},
	},
	methods: {
		t,
		...mapActions(useDataStore, ['loadRowFromBE', 'updateRow']),
		edit(column) {
			const cell = (this.row?.data ?? []).find(entry => entry?.columnId === column.id)
			this.draft = cell?.value ?? null
			this.editingId = column.id
			// The row is locked while it is changed, as in the row dialog
			emit(EDIT_IN_PLACE, { row: { id: this.row.id } })
			this.$nextTick(() => this.$el.querySelector('[data-cy="rowWidgetEditor"] input, [data-cy="rowWidgetEditor"] textarea, [data-cy="rowWidgetEditor"] [contenteditable="true"]')?.focus())
		},
		cancel() {
			const columnId = this.editingId
			this.editingId = null
			this.draft = null
			emit('tables:row:edit:closed', { rowId: this.row?.id })
			this.focusValue(columnId)
		},
		// Enter saves from a one-line field; in a longer text it starts a new line
		onEnter(event) {
			if (event.target?.tagName === 'INPUT') {
				event.preventDefault()
				this.save()
			}
		},
		async save() {
			const columnId = this.editingId
			this.saving = true
			try {
				const saved = await this.updateRow({ id: this.row.id, isView: false, elementId: this.target.tableId, data: { [columnId]: this.draft } })
				if (saved) {
					this.editingId = null
					this.draft = null
					emit('tables:row:edit:closed', { rowId: this.row.id })
					await this.load()
					this.focusValue(columnId)
				}
			} finally {
				this.saving = false
			}
		},
		focusValue(columnId) {
			this.$nextTick(() => {
				const button = this.$refs['value-' + columnId]
				;(Array.isArray(button) ? button[0] : button)?.focus()
			})
		},
		/**
		 * Reads the row the detail page is open on.
		 */
		async load() {
			const target = this.target
			if (!target) {
				this.row = null
				this.loading = false
				return
			}
			const key = this.targetKey
			this.loading = true
			const row = await this.loadRowFromBE(target)
			// A load that a newer row overtook leaves the state alone
			if (key === this.targetKey) {
				this.row = row
				this.loading = false
			}
		},
	},
}
</script>

<style lang="scss" scoped>
.row-widget {
	height: 100%;
	overflow: auto;
	padding: calc(3 * var(--default-grid-baseline));

	&__loading {
		margin: calc(4 * var(--default-grid-baseline)) auto;
	}

	&__empty {
		color: var(--color-text-maxcontrast);
	}

	&__list {
		display: grid;
		gap: var(--default-grid-baseline);
		margin: 0;
	}

	// A label and its value share a line where the widget is wide enough, so its default height shows every value
	&__item {
		display: flex;
		flex-wrap: wrap;
		column-gap: calc(2 * var(--default-grid-baseline));
	}

	&__item dt {
		flex: 0 0 10em;
		color: var(--color-text-maxcontrast);
	}

	&__value {
		all: unset;
		cursor: text;
		border-radius: var(--border-radius);
		padding-inline: var(--default-grid-baseline);
		margin-inline: calc(-1 * var(--default-grid-baseline));
		overflow-wrap: anywhere;

		&:hover {
			background-color: var(--color-background-hover);
		}

		&:focus-visible {
			outline: 2px solid var(--color-main-text);
		}
	}

	&__editor {
		display: flex;
		flex-wrap: wrap;
		align-items: flex-end;
		gap: var(--default-grid-baseline);
	}

	&__editor-actions {
		display: flex;
		gap: var(--default-grid-baseline);
	}

	&__item dd {
		flex: 1 1 12em;
		min-width: 0;
		margin: 0;
		overflow-wrap: anywhere;
	}
}
</style>
