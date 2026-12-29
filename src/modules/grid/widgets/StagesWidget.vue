<!--
  - SPDX-FileCopyrightText: 2026 Nextcloud GmbH and Nextcloud contributors
  - SPDX-License-Identifier: AGPL-3.0-or-later
-->
<template>
	<div class="stages-widget">
		<p v-if="!target" class="stages-widget__empty" data-cy="stagesWidgetNoSource">
			{{ editable ? t('tables', 'Pick a table or view in the widget settings') : t('tables', 'No table or view to show') }}
		</p>
		<NcLoadingIcon v-else-if="loading" :size="32" class="stages-widget__loading" />
		<p v-else-if="loadFailed" class="stages-widget__empty" data-cy="stagesWidgetLoadFailed">
			{{ t('tables', 'This table or view could not be loaded') }}
		</p>
		<p v-else-if="!stageColumn" class="stages-widget__empty" data-cy="stagesWidgetNoColumn">
			{{ t('tables', 'Pick a selection column for the stages in the widget settings') }}
		</p>
		<ol v-else class="stages-widget__stages" data-cy="stagesWidgetStages">
			<li v-for="stage in stages"
				:key="stage.id ?? 'none'"
				class="stages-widget__stage"
				data-cy="stagesWidgetStage">
				<h4 class="stages-widget__stage-title">
					{{ stage.label }}
					<span class="stages-widget__count">{{ n('tables', '{count} row', '{count} rows', stage.rows.length, { count: stage.rows.length }) }}</span>
				</h4>
				<ul v-if="stage.rows.length > 0" class="stages-widget__rows">
					<li v-for="row in stage.rows" :key="row.id" class="stages-widget__row">
						{{ rowTitle(row) }}
					</li>
				</ul>
			</li>
		</ol>
	</div>
</template>

<script>
import { NcLoadingIcon } from '@nextcloud/vue'
import { mapActions, mapState, storeToRefs } from 'pinia'
import { translate as t, translatePlural as n } from '@nextcloud/l10n'
import { useTablesStore } from '../../../store/store.js'
import { useDataStore } from '../../../store/data.js'
import { ColumnTypes } from '../../../shared/components/ncTable/mixins/columnHandler.js'

/**
 * Shows the rows of a table or view grouped by the options of one selection
 * column, in the order of those options; rows without a value come last.
 */
export default {
	name: 'StagesWidget',
	components: {
		NcLoadingIcon,
	},
	props: {
		// The table or view to show, as {type: 'table'|'view', id}; null when the widget has none
		target: {
			type: Object,
			default: null,
		},
		settings: {
			type: Object,
			default: () => ({}),
		},
		editable: {
			type: Boolean,
			default: false,
		},
	},
	setup() {
		const store = useDataStore()
		const { getColumns, getRows } = storeToRefs(store)
		return { getColumns, getRows }
	},
	data() {
		return {
			loading: false,
			loadFailed: false,
		}
	},
	computed: {
		...mapState(useTablesStore, ['views']),
		isView() {
			return this.target?.type === 'view'
		},
		targetId() {
			return this.target?.id ?? null
		},
		targetKey() {
			return this.target ? this.target.type + ':' + this.target.id : null
		},
		columns() {
			return this.getColumns(this.isView, this.targetId) ?? []
		},
		rows() {
			return this.getRows(this.isView, this.targetId) ?? []
		},
		// A removed column, or one that is no longer a single selection, leaves the widget empty
		stageColumn() {
			const column = this.columns.find(column => column.id === this.settings.column)
			return column?.type === ColumnTypes.Selection ? column : null
		},
		titleColumn() {
			return this.columns.find(column => column.id !== this.stageColumn?.id) ?? null
		},
		stages() {
			const options = (this.stageColumn.selectionOptions ?? []).filter(option => !option.deleted)
			if (this.settings.order === 'reversed') {
				options.reverse()
			}
			const stages = options.map(option => ({ id: option.id, label: option.label, rows: [] }))
			const byOption = new Map(stages.map(stage => [stage.id, stage]))
			const unset = { id: null, label: t('tables', 'No stage'), rows: [] }
			for (const row of this.rows) {
				const value = row.data?.find(cell => cell.columnId === this.stageColumn.id)?.value
				;(byOption.get(value) ?? unset).rows.push(row)
			}
			return unset.rows.length > 0 ? [...stages, unset] : stages
		},
	},
	watch: {
		targetKey() {
			this.load()
		},
	},
	created() {
		this.loadRequest = 0
	},
	mounted() {
		this.load()
	},
	methods: {
		t,
		n,
		...mapActions(useTablesStore, ['loadContextTable', 'loadContextView']),
		...mapActions(useDataStore, ['loadColumnsFromBE', 'loadRowsFromBE']),
		/**
		 * Loads the columns and rows of the source.
		 */
		async load() {
			const request = ++this.loadRequest
			this.loadFailed = false
			if (!this.targetId) {
				return
			}
			this.loading = true
			try {
				if (this.isView) {
					await this.loadContextView({ id: this.targetId })
					const view = this.views.find(view => view.id === this.targetId)
					if (!view) {
						throw new Error('view not loaded')
					}
					await Promise.all([
						this.loadColumnsFromBE({ view }),
						this.loadRowsFromBE({ viewId: view.id, tableId: view.tableId }),
					])
				} else {
					await this.loadContextTable({ id: this.targetId })
					await Promise.all([
						this.loadColumnsFromBE({ view: null, tableId: this.targetId }),
						this.loadRowsFromBE({ viewId: null, tableId: this.targetId }),
					])
				}
			} catch {
				if (request === this.loadRequest) {
					this.loadFailed = true
				}
			} finally {
				if (request === this.loadRequest) {
					this.loading = false
				}
			}
		},
		/**
		 * @param {object} row a row of the source
		 * @return {string} the value of the first other column, else the row id
		 */
		rowTitle(row) {
			const cell = this.titleColumn ? row.data?.find(cell => cell.columnId === this.titleColumn.id) : null
			const text = cell ? this.titleColumn.getValueString(cell) : ''
			return text || t('tables', 'Row {id}', { id: row.id })
		},
	},
}
</script>

<style lang="scss" scoped>
.stages-widget {
	height: 100%;
	overflow: auto;
	padding: var(--default-grid-baseline);

	&__stages {
		display: flex;
		flex-wrap: wrap;
		gap: calc(2 * var(--default-grid-baseline));
		list-style: none;
		margin: 0;
		padding: 0;
	}

	&__stage {
		flex: 1 1 180px;
		min-width: 0;
		border: 1px solid var(--color-border);
		border-radius: var(--border-radius-large);
		padding: calc(2 * var(--default-grid-baseline));
	}

	&__stage-title {
		display: flex;
		justify-content: space-between;
		gap: var(--default-grid-baseline);
		margin: 0;
		font-weight: bold;
	}

	&__count {
		color: var(--color-text-maxcontrast);
		font-weight: normal;
	}

	&__rows {
		margin: var(--default-grid-baseline) 0 0;
		padding-inline-start: calc(4 * var(--default-grid-baseline));
		overflow-wrap: anywhere;
	}

	&__empty {
		color: var(--color-text-maxcontrast);
	}
}
</style>
