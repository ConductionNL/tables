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
		<p v-else-if="rowId !== null && !currentRow" class="stages-widget__empty" data-cy="stagesWidgetNoRow">
			{{ t('tables', 'This row is not in the table or view of the widget') }}
		</p>
		<ol v-else-if="currentRow"
			class="stages-widget__steps"
			:aria-label="t('tables', 'Stage of this row')"
			data-cy="stagesWidgetSteps">
			<li v-for="step in steps"
				:key="step.id"
				class="stages-widget__step"
				:class="{ 'stages-widget__step--current': step.current }"
				:aria-current="step.current ? 'step' : null"
				data-cy="stagesWidgetStep">
				<span v-if="step.current || !canMove" class="stages-widget__step-label">{{ step.label }}</span>
				<NcButton v-else
					variant="tertiary"
					:disabled="moving"
					:aria-label="t('tables', 'Move this row to {stage}', { stage: step.label })"
					@click="moveTo(step.id)">
					{{ step.label }}
				</NcButton>
			</li>
		</ol>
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
import { NcButton, NcLoadingIcon } from '@nextcloud/vue'
import { mapActions, mapState, storeToRefs } from 'pinia'
import { translate as t, translatePlural as n } from '@nextcloud/l10n'
import { useTablesStore } from '../../../store/store.js'
import { useDataStore } from '../../../store/data.js'
import { ColumnTypes } from '../../../shared/components/ncTable/mixins/columnHandler.js'
import permissionsMixin from '../../../shared/components/ncTable/mixins/permissionsMixin.js'
import { defaultStage, groupRowsByStage, moveToStageData, rowSteps, stageOptions } from '../stages.js'

/**
 * Shows the rows of a table or view grouped by the options of one selection
 * column, in the order of those options; rows without a value come last.
 * On the page of one row it shows that row's stage instead, and a user who
 * may update the rows moves the row to another stage.
 */
export default {
	name: 'StagesWidget',
	components: {
		NcButton,
		NcLoadingIcon,
	},
	mixins: [permissionsMixin],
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
		// The row whose stage to show, on the page of one row; null shows all rows by stage
		rowId: {
			type: Number,
			default: null,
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
			moving: false,
			// The row of the page, read on its own, when the widget shows one row
			pageRow: null,
		}
	},
	computed: {
		...mapState(useTablesStore, ['views', 'getTable', 'getView']),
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
		// A row that stores no stage holds the default option of the column
		fallbackStage() {
			return defaultStage(this.stageColumn)
		},
		stages() {
			const stages = stageOptions(this.stageColumn.selectionOptions, this.settings.order)
			return groupRowsByStage(stages, this.rows, this.stageColumn.id, t('tables', 'No stage'), this.fallbackStage)
		},
		// On the page of one row, that row; it stays after a move takes it out of a view
		currentRow() {
			return this.rowId === null ? null : this.pageRow
		},
		steps() {
			return rowSteps(stageOptions(this.stageColumn.selectionOptions, this.settings.order), this.currentRow, this.stageColumn.id, this.fallbackStage)
		},
		// The table the rows of the source are stored in
		sourceTableId() {
			return this.isView ? (this.getView(this.targetId)?.tableId ?? null) : this.targetId
		},
		element() {
			return this.isView ? this.getView(this.targetId) : this.getTable(this.targetId)
		},
		// Moving is a row update, so it takes the same right as editing the row
		canMove() {
			return this.canUpdateData(this.element)
		},
	},
	watch: {
		targetKey() {
			this.load()
		},
		rowId() {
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
		...mapActions(useDataStore, ['loadColumnsFromBE', 'loadRowFromBE', 'loadRowsFromBE', 'updateRow']),
		/**
		 * Moves the row of this page to another stage.
		 *
		 * @param {number} stageId the option id of the stage
		 */
		async moveTo(stageId) {
			const data = moveToStageData(this.currentRow, this.stageColumn.id, stageId, this.fallbackStage)
			if (!data || !this.canMove || this.moving) {
				return
			}
			this.moving = true
			try {
				if (await this.updateRow({ id: this.currentRow.id, isView: this.isView, elementId: this.targetId, data })) {
					this.pageRow = await this.loadRowFromBE({ tableId: this.sourceTableId, rowId: this.currentRow.id }) ?? this.pageRow
				}
			} finally {
				this.moving = false
			}
		},
		/**
		 * Loads the columns of the source, and its rows or, on the page of one row, that row.
		 */
		async load() {
			const request = ++this.loadRequest
			this.loadFailed = false
			if (!this.targetId) {
				return
			}
			this.loading = true
			try {
				let view = null
				if (this.isView) {
					await this.loadContextView({ id: this.targetId })
					view = this.views.find(candidate => candidate.id === this.targetId)
					if (!view) {
						throw new Error('view not loaded')
					}
				} else {
					await this.loadContextTable({ id: this.targetId })
				}
				const rowId = this.rowId
				const [columnsLoaded, rows] = await Promise.all([
					this.loadColumnsFromBE({ view, tableId: view ? null : this.targetId }),
					rowId === null
						? this.loadRowsFromBE({ viewId: view?.id ?? null, tableId: view ? view.tableId : this.targetId })
						: this.loadRowFromBE({ tableId: view ? view.tableId : this.targetId, rowId }),
				])
				// The store reports a failed read and answers false
				if (columnsLoaded === false || rows === false) {
					throw new Error('not loaded')
				}
				if (request === this.loadRequest) {
					this.pageRow = rowId === null ? null : rows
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

	&__steps {
		display: flex;
		flex-wrap: wrap;
		gap: var(--default-grid-baseline);
		list-style: none;
		margin: 0;
		padding: 0;
	}

	&__step {
		display: flex;
		align-items: center;
		min-height: var(--default-clickable-area);
		border: 1px solid var(--color-border);
		border-radius: var(--border-radius-element, var(--border-radius-large));
		padding: 0 var(--default-grid-baseline);

		&--current {
			border-color: var(--color-primary-element);
			background-color: var(--color-primary-element-light);
			font-weight: bold;
		}
	}

	&__step-label {
		padding: 0 var(--default-grid-baseline);
	}

	&__empty {
		color: var(--color-text-maxcontrast);
	}
}
</style>
