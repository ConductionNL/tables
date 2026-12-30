<!--
  - SPDX-FileCopyrightText: 2026 Nextcloud GmbH and Nextcloud contributors
  - SPDX-License-Identifier: AGPL-3.0-or-later
-->
<template>
	<div class="timeline-widget">
		<p v-if="!target" class="timeline-widget__empty" data-cy="timelineWidgetNoSource">
			{{ editable ? t('tables', 'Pick a table or view in the widget settings') : t('tables', 'No table or view to show') }}
		</p>
		<NcLoadingIcon v-else-if="loading" :size="32" class="timeline-widget__loading" />
		<p v-else-if="loadFailed" class="timeline-widget__empty" data-cy="timelineWidgetLoadFailed">
			{{ t('tables', 'This table or view could not be loaded') }}
		</p>
		<p v-else-if="!startColumn" class="timeline-widget__empty" data-cy="timelineWidgetNoColumn">
			{{ t('tables', 'Pick a start column for the timeline in the widget settings') }}
		</p>
		<template v-else>
			<div class="timeline-widget__navigation">
				<span class="timeline-widget__range">{{ rangeLabel }}</span>
				<NcButton variant="tertiary" data-cy="timelineWidgetPrevious" @click="weekOffset -= WEEKS_SHOWN">
					{{ t('tables', 'Earlier') }}
				</NcButton>
				<NcButton v-if="weekOffset !== 0" variant="tertiary" @click="weekOffset = 0">
					{{ t('tables', 'Today') }}
				</NcButton>
				<NcButton variant="tertiary" data-cy="timelineWidgetNext" @click="weekOffset += WEEKS_SHOWN">
					{{ t('tables', 'Later') }}
				</NcButton>
			</div>
			<div class="timeline-widget__scale" aria-hidden="true">
				<span v-for="week in weeks"
					:key="week.key"
					class="timeline-widget__week"
					:style="{ insetInlineStart: week.offset + '%' }">
					{{ week.label }}
				</span>
			</div>
			<ul v-if="bars.length > 0" class="timeline-widget__rows" data-cy="timelineWidgetRows">
				<li v-for="bar in bars"
					:key="bar.id"
					class="timeline-widget__row"
					data-cy="timelineWidgetRow">
					<span class="timeline-widget__title">
						{{ bar.title }}
						<span class="timeline-widget__dates">{{ bar.dates }}</span>
					</span>
					<span class="timeline-widget__track">
						<span v-if="todayOffset !== null"
							class="timeline-widget__today"
							:style="{ insetInlineStart: todayOffset + '%' }" />
						<span class="timeline-widget__bar"
							:class="{
								'timeline-widget__bar--past': bar.past,
								'timeline-widget__bar--open-start': bar.clippedStart,
								'timeline-widget__bar--open-end': bar.clippedEnd,
							}"
							:style="{ insetInlineStart: bar.offset + '%', width: bar.width + '%' }" />
					</span>
				</li>
			</ul>
			<p v-else class="timeline-widget__none" data-cy="timelineWidgetNone">
				{{ t('tables', 'Nothing in these weeks') }}
			</p>
		</template>
	</div>
</template>

<script>
import { NcButton, NcLoadingIcon } from '@nextcloud/vue'
import { mapActions, mapState, storeToRefs } from 'pinia'
import { translate as t } from '@nextcloud/l10n'
import { useTablesStore } from '../../../store/store.js'
import { useDataStore } from '../../../store/data.js'
import { ColumnTypes } from '../../../shared/components/ncTable/mixins/columnHandler.js'

const DAY_MS = 24 * 60 * 60 * 1000
const WEEKS_SHOWN = 6
const DAYS_SHOWN = WEEKS_SHOWN * 7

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
 * @param {string} value a stored date or datetime value
 * @return {Date|null} its local calendar day, null when it is not a date
 */
function parseDay(value) {
	const match = /^(\d{4})-(\d{2})-(\d{2})/.exec(value ?? '')
	return match ? new Date(Number(match[1]), Number(match[2]) - 1, Number(match[3])) : null
}

/**
 * @param {Date} from a calendar day
 * @param {Date} to a later or equal calendar day
 * @return {number} the whole days between them, safe across daylight saving changes
 */
function daysBetween(from, to) {
	return Math.round((Date.UTC(to.getFullYear(), to.getMonth(), to.getDate()) - Date.UTC(from.getFullYear(), from.getMonth(), from.getDate())) / DAY_MS)
}

/**
 * Shows the rows of a table or view as bars over six weeks, from the value of
 * a start column to the value of an optional end column. A row without an end
 * fills its start day only; a row whose end lies before its start does too.
 */
export default {
	name: 'TimelineWidget',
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
			WEEKS_SHOWN,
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
		startColumn() {
			return this.dateColumn(this.settings.startColumn)
		},
		endColumn() {
			return this.dateColumn(this.settings.endColumn)
		},
		titleColumn() {
			const picked = this.columns.find(column => column.id === this.settings.titleColumn)
			return picked ?? this.columns.find(column => column.id !== this.startColumn?.id && column.id !== this.endColumn?.id) ?? null
		},
		// The range opens on the Monday of the week before this one, so last week's work stays in view
		rangeStart() {
			const start = new Date(this.now.getFullYear(), this.now.getMonth(), this.now.getDate())
			const back = (start.getDay() + 6) % 7
			start.setDate(start.getDate() - back + 7 * (this.weekOffset - 1))
			return start
		},
		rangeEnd() {
			return new Date(this.rangeStart.getFullYear(), this.rangeStart.getMonth(), this.rangeStart.getDate() + DAYS_SHOWN - 1)
		},
		rangeLabel() {
			const formatter = new Intl.DateTimeFormat(undefined, { day: 'numeric', month: 'short', year: 'numeric' })
			return formatter.format(this.rangeStart) + ' – ' + formatter.format(this.rangeEnd)
		},
		weeks() {
			const formatter = new Intl.DateTimeFormat(undefined, { day: 'numeric', month: 'short' })
			const weeks = []
			for (let index = 0; index < WEEKS_SHOWN; index++) {
				const date = new Date(this.rangeStart.getFullYear(), this.rangeStart.getMonth(), this.rangeStart.getDate() + 7 * index)
				weeks.push({ key: dayKey(date), label: formatter.format(date), offset: (100 * index) / WEEKS_SHOWN })
			}
			return weeks
		},
		todayOffset() {
			const today = new Date(this.now.getFullYear(), this.now.getMonth(), this.now.getDate())
			const day = daysBetween(this.rangeStart, today)
			return day >= 0 && day < DAYS_SHOWN ? (100 * (day + 0.5)) / DAYS_SHOWN : null
		},
		bars() {
			const formatter = new Intl.DateTimeFormat(undefined, { day: 'numeric', month: 'short' })
			const today = new Date(this.now.getFullYear(), this.now.getMonth(), this.now.getDate())
			const bars = []
			for (const row of this.rows) {
				const start = parseDay(this.cellValue(row, this.startColumn))
				if (!start) {
					continue
				}
				const parsedEnd = this.endColumn ? parseDay(this.cellValue(row, this.endColumn)) : null
				const end = parsedEnd && parsedEnd >= start ? parsedEnd : start
				const first = daysBetween(this.rangeStart, start)
				const last = daysBetween(this.rangeStart, end)
				if (last < 0 || first >= DAYS_SHOWN) {
					continue
				}
				const shownFirst = Math.max(first, 0)
				const shownLast = Math.min(last, DAYS_SHOWN - 1)
				bars.push({
					id: row.id,
					start,
					title: this.rowTitle(row),
					dates: end > start ? formatter.format(start) + ' – ' + formatter.format(end) : formatter.format(start),
					offset: (100 * shownFirst) / DAYS_SHOWN,
					width: (100 * (shownLast - shownFirst + 1)) / DAYS_SHOWN,
					clippedStart: first < 0,
					clippedEnd: last >= DAYS_SHOWN,
					past: end < today,
				})
			}
			return bars.sort((a, b) => a.start - b.start || a.title.localeCompare(b.title))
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
		 * A removed column, a time-only column or one that is no longer a date counts as not picked.
		 *
		 * @param {number|null} id a column id from the settings
		 * @return {object|null} the date column with that id
		 */
		dateColumn(id) {
			const column = this.columns.find(column => column.id === id)
			return [ColumnTypes.Datetime, ColumnTypes.DatetimeDate].includes(column?.type) ? column : null
		},
		/**
		 * @param {object} row a row of the source
		 * @param {object|null} column a column of the source
		 * @return {string} the stored value, '' when the row has none
		 */
		cellValue(row, column) {
			const value = column ? row.data?.find(cell => cell.columnId === column.id)?.value : null
			return typeof value === 'string' ? value : ''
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
.timeline-widget {
	--timeline-title-width: 30%;
	height: 100%;
	overflow: auto;
	padding: var(--default-grid-baseline);

	&__navigation {
		display: flex;
		flex-wrap: wrap;
		align-items: center;
		justify-content: flex-end;
		gap: var(--default-grid-baseline);
		margin-bottom: var(--default-grid-baseline);
	}

	&__range {
		margin-inline-end: auto;
		font-weight: bold;
	}

	&__scale,
	&__track {
		position: relative;
		display: block;
	}

	&__scale {
		height: 1.5em;
		margin-inline-start: var(--timeline-title-width);
		border-bottom: 1px solid var(--color-border);
		color: var(--color-text-maxcontrast);
		font-size: var(--font-size-small, 13px);
	}

	&__week {
		position: absolute;
		top: 0;
		padding-inline-start: 2px;
		border-inline-start: 1px solid var(--color-border);
		white-space: nowrap;
	}

	&__rows {
		margin: 0;
		padding: 0;
		list-style: none;
	}

	&__row {
		display: flex;
		align-items: center;
		min-height: 2em;
		border-bottom: 1px solid var(--color-border-dark, var(--color-border));
	}

	&__title {
		flex: 0 0 var(--timeline-title-width);
		overflow-wrap: anywhere;
		padding-inline-end: var(--default-grid-baseline);
	}

	&__dates {
		display: block;
		color: var(--color-text-maxcontrast);
		font-size: var(--font-size-small, 13px);
	}

	&__track {
		flex: 1 1 auto;
		align-self: stretch;
	}

	&__today {
		position: absolute;
		top: 0;
		bottom: 0;
		width: 2px;
		background: var(--color-primary-element);
	}

	&__bar {
		position: absolute;
		top: 25%;
		height: 50%;
		min-width: 4px;
		border-radius: var(--border-radius-pill, 999px);
		background: var(--color-primary-element-light);
		border: 1px solid var(--color-primary-element);

		&--past {
			background: var(--color-background-darker);
			border-color: var(--color-border-dark, var(--color-border));
		}

		&--open-start {
			border-start-start-radius: 0;
			border-end-start-radius: 0;
		}

		&--open-end {
			border-start-end-radius: 0;
			border-end-end-radius: 0;
		}
	}

	&__none,
	&__empty {
		color: var(--color-text-maxcontrast);
	}

}

@media (max-width: 512px) {
	.timeline-widget {
		--timeline-title-width: 0px;

		&__row {
			flex-wrap: wrap;
			padding-block: var(--default-grid-baseline);
		}

		&__title {
			flex-basis: 100%;
		}

		&__track {
			flex-basis: 100%;
			min-height: 1.25em;
		}

		&__week:nth-child(even) {
			display: none;
		}
	}
}
</style>
