<!--
  - SPDX-FileCopyrightText: 2026 Nextcloud GmbH and Nextcloud contributors
  - SPDX-License-Identifier: AGPL-3.0-or-later
-->
<template>
	<div class="week-strip-widget">
		<p v-if="!target" class="week-strip-widget__empty" data-cy="weekStripWidgetNoSource">
			{{ editable ? t('tables', 'Pick a table or view in the widget settings') : t('tables', 'No table or view to show') }}
		</p>
		<NcLoadingIcon v-else-if="loading" :size="32" class="week-strip-widget__loading" />
		<p v-else-if="loadFailed" class="week-strip-widget__empty" data-cy="weekStripWidgetLoadFailed">
			{{ t('tables', 'This table or view could not be loaded') }}
		</p>
		<p v-else-if="!dateColumn" class="week-strip-widget__empty" data-cy="weekStripWidgetNoColumn">
			{{ t('tables', 'Pick a date column for the week strip in the widget settings') }}
		</p>
		<template v-else>
			<div class="week-strip-widget__navigation">
				<NcButton variant="tertiary" data-cy="weekStripWidgetPrevious" @click="weekOffset--">
					{{ t('tables', 'Previous week') }}
				</NcButton>
				<NcButton v-if="weekOffset !== 0" variant="tertiary" @click="weekOffset = 0">
					{{ t('tables', 'This week') }}
				</NcButton>
				<NcButton variant="tertiary" data-cy="weekStripWidgetNext" @click="weekOffset++">
					{{ t('tables', 'Next week') }}
				</NcButton>
			</div>
			<ol class="week-strip-widget__days" data-cy="weekStripWidgetDays">
				<li v-for="day in days"
					:key="day.key"
					class="week-strip-widget__day"
					:class="{ 'week-strip-widget__day--today': day.key === todayKey }"
					:aria-current="day.key === todayKey ? 'date' : null"
					data-cy="weekStripWidgetDay">
					<h4 class="week-strip-widget__day-title">
						{{ day.label }}
					</h4>
					<ul v-if="day.rows.length > 0" class="week-strip-widget__rows">
						<li v-for="row in day.rows"
							:key="row.id"
							class="week-strip-widget__row"
							:class="{ 'week-strip-widget__row--late': isLate(row) }">
							{{ rowTitle(row) }}
							<span v-if="isLate(row)" class="week-strip-widget__late">{{ t('tables', 'past') }}</span>
						</li>
					</ul>
					<p v-else class="week-strip-widget__none">
						{{ t('tables', 'Nothing planned') }}
					</p>
				</li>
			</ol>
		</template>
	</div>
</template>

<script>
import { NcButton, NcLoadingIcon } from '@nextcloud/vue'
import { mapActions, mapState, storeToRefs } from 'pinia'
import { getFirstDay, translate as t } from '@nextcloud/l10n'
import { useTablesStore } from '../../../store/store.js'
import { useDataStore } from '../../../store/data.js'
import { ColumnTypes } from '../../../shared/components/ncTable/mixins/columnHandler.js'

const DAY_MS = 24 * 60 * 60 * 1000

/**
 * @param {Date} date a moment
 * @return {string} its local calendar day as YYYY-MM-DD
 */
function dayKey(date) {
	const month = String(date.getMonth() + 1).padStart(2, '0')
	const day = String(date.getDate()).padStart(2, '0')
	return date.getFullYear() + '-' + month + '-' + day
}

/**
 * Shows the rows of a table or view on the days of one week, by the value of
 * a date column. Five days run Monday to Friday; seven days start on the
 * first day of the week of the user's locale.
 */
export default {
	name: 'WeekStripWidget',
	components: {
		NcButton,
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
			weekOffset: 0,
			now: new Date(),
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
		// A removed column, a time-only column or one that is no longer a date leaves the widget empty
		dateColumn() {
			const column = this.columns.find(column => column.id === this.settings.dateColumn)
			const subtype = column?.subtype ?? ''
			return column?.type === ColumnTypes.Datetime && (subtype === '' || subtype === 'date') ? column : null
		},
		titleColumn() {
			const picked = this.columns.find(column => column.id === this.settings.titleColumn)
			return picked ?? this.columns.find(column => column.id !== this.dateColumn?.id) ?? null
		},
		dayCount() {
			return String(this.settings.days) === '7' ? 7 : 5
		},
		todayKey() {
			return dayKey(this.now)
		},
		// The first day shown: Monday for five days, the locale's first weekday for seven
		weekStart() {
			const firstDay = this.dayCount === 7 ? getFirstDay() : 1
			const start = new Date(this.now.getFullYear(), this.now.getMonth(), this.now.getDate())
			const back = (start.getDay() - firstDay + 7) % 7
			start.setDate(start.getDate() - back + 7 * this.weekOffset)
			return start
		},
		days() {
			const formatter = new Intl.DateTimeFormat(undefined, { weekday: 'short', day: 'numeric', month: 'short' })
			const days = []
			for (let index = 0; index < this.dayCount; index++) {
				const date = new Date(this.weekStart.getFullYear(), this.weekStart.getMonth(), this.weekStart.getDate() + index)
				days.push({ key: dayKey(date), label: formatter.format(date), rows: [] })
			}
			const byKey = new Map(days.map(day => [day.key, day]))
			for (const row of this.rows) {
				byKey.get(this.rowDay(row))?.rows.push(row)
			}
			for (const day of days) {
				day.rows.sort((a, b) => this.rowValue(a).localeCompare(this.rowValue(b)))
			}
			return days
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
		this.clock = setInterval(() => { this.now = new Date() }, DAY_MS / 24)
	},
	beforeUnmount() {
		clearInterval(this.clock)
	},
	methods: {
		t,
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
		 * @return {string} the stored date value, '' when the row has none
		 */
		rowValue(row) {
			const value = row.data?.find(cell => cell.columnId === this.dateColumn.id)?.value
			return typeof value === 'string' ? value : ''
		},
		/**
		 * @param {object} row a row of the source
		 * @return {string} the day of the row as YYYY-MM-DD, '' when it has no date
		 */
		rowDay(row) {
			return this.rowValue(row).slice(0, 10)
		},
		/**
		 * A row is past once its day is over; with a time, once that time has passed.
		 *
		 * @param {object} row a row of the source
		 * @return {boolean} whether the row's date lies before now
		 */
		isLate(row) {
			const value = this.rowValue(row)
			if (value.length <= 10) {
				return value !== '' && value < this.todayKey
			}
			const moment = new Date(value.replace(' ', 'T'))
			return !Number.isNaN(moment.getTime()) && moment < this.now
		},
		/**
		 * @param {object} row a row of the source
		 * @return {string} the value of the title column, else the row id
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
.week-strip-widget {
	height: 100%;
	overflow: auto;
	padding: var(--default-grid-baseline);

	&__navigation {
		display: flex;
		flex-wrap: wrap;
		justify-content: flex-end;
		gap: var(--default-grid-baseline);
		margin-bottom: var(--default-grid-baseline);
	}

	&__days {
		display: flex;
		flex-wrap: wrap;
		gap: calc(2 * var(--default-grid-baseline));
		list-style: none;
		margin: 0;
		padding: 0;
	}

	&__day {
		flex: 1 1 120px;
		min-width: 0;
		border: 1px solid var(--color-border);
		border-radius: var(--border-radius-large);
		padding: calc(2 * var(--default-grid-baseline));

		&--today {
			border: 2px solid var(--color-primary-element);
		}
	}

	&__day-title {
		margin: 0;
		font-weight: bold;
	}

	&__rows {
		margin: var(--default-grid-baseline) 0 0;
		padding-inline-start: calc(4 * var(--default-grid-baseline));
		overflow-wrap: anywhere;
	}

	&__row--late {
		color: var(--color-text-maxcontrast);
	}

	&__late {
		margin-inline-start: var(--default-grid-baseline);
		font-size: var(--font-size-small, 13px);
	}

	&__none,
	&__empty {
		color: var(--color-text-maxcontrast);
	}
}
</style>
