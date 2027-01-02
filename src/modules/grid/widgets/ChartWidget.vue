<!--
  - SPDX-FileCopyrightText: 2026 Nextcloud GmbH and Nextcloud contributors
  - SPDX-License-Identifier: AGPL-3.0-or-later
-->
<template>
	<div class="chart-widget" data-cy="chartWidget">
		<NcLoadingIcon v-if="loading" :size="32" />
		<NcEmptyContent v-else-if="unavailable"
			:name="t('tables', 'This chart is not available')"
			:description="tooLarge ? t('tables', 'It has more rows or groups than a chart can show. Narrow its filter or group by another field.') : ''" />
		<NcEmptyContent v-else-if="rows.length === 0" :name="t('tables', 'No rows to show')" />
		<template v-else>
			<NcRadioGroup v-model="display" :label="t('tables', 'Show as')" hide-label>
				<NcRadioGroupButton :label="t('tables', 'Chart')" value="chart" />
				<NcRadioGroupButton :label="t('tables', 'Table')" value="table" />
			</NcRadioGroup>
			<svg v-if="display === 'chart' && shape === 'line'"
				class="chart-widget__svg"
				data-cy="chartWidgetLine"
				:viewBox="`0 0 ${SVG_WIDTH} ${SVG_HEIGHT}`"
				preserveAspectRatio="none"
				aria-hidden="true">
				<line x1="0"
					:y1="SVG_HEIGHT"
					:x2="SVG_WIDTH"
					:y2="SVG_HEIGHT"
					class="chart-widget__axis" />
				<polyline :points="linePoints.map(point => point.x + ',' + point.y).join(' ')"
					fill="none"
					:stroke="color(0)"
					stroke-width="2"
					vector-effect="non-scaling-stroke" />
			</svg>
			<svg v-else-if="display === 'chart' && shape === 'pie'"
				class="chart-widget__svg chart-widget__svg--pie"
				data-cy="chartWidgetPie"
				viewBox="-1 -1 2 2"
				aria-hidden="true">
				<path v-for="slice in pieSlices"
					:key="slice.label"
					:d="slice.path"
					:fill="color(slice.index)">
					<title>{{ slice.label + ': ' + format(slice.value) }}</title>
				</path>
			</svg>
			<ul v-else-if="display === 'chart'" class="chart-widget__bars" aria-hidden="true">
				<li v-for="row in rows" :key="row.label" class="chart-widget__bar-row">
					<span class="chart-widget__bar-label">{{ row.label }}</span>
					<span class="chart-widget__bar">
						<span v-for="(part, index) in row.parts"
							:key="index"
							class="chart-widget__segment"
							:style="{ width: percent(part.value) + '%', backgroundColor: color(index) }"
							:title="part.label + ': ' + format(part.value)" />
					</span>
					<span class="chart-widget__bar-value">{{ format(row.total) }}</span>
				</li>
			</ul>
			<ul v-if="display === 'chart' && shape === 'line'" class="chart-widget__line-labels" aria-hidden="true">
				<li v-for="row in rows" :key="row.label">
					{{ row.label }}
				</li>
			</ul>
			<ul v-if="display === 'chart' && legend.length > 1" class="chart-widget__legend" aria-hidden="true">
				<li v-for="entry in legend" :key="entry.label">
					<span class="chart-widget__swatch" :style="{ backgroundColor: color(entry.index) }" />{{ entry.label }}
				</li>
			</ul>
			<!-- inert keeps the hidden table out of the tab order while the chart shows -->
			<div :class="{ 'hidden-visually': display === 'chart' }"
				:inert="display === 'chart' || undefined"
				class="chart-widget__table"
				data-cy="chartWidgetTable">
				<NcTable :caption="t('tables', 'Values of the chart')"
					:columns="tableColumns"
					:rows="tableRows"
					row-key="label" />
			</div>
		</template>
	</div>
</template>

<script>
import { NcEmptyContent, NcLoadingIcon, NcRadioGroup, NcRadioGroupButton } from '@nextcloud/vue'
import { rowChangesOf } from './rowChanges.js'
import NcTable from '../../../shared/components/ncVue/NcTable.vue'
import { translate as t } from '@nextcloud/l10n'
import { fetchColumns, fetchGrouped, withPageFilter, awaitsPageFilter } from './aggregate.js'
import { chartRows, isTooLargeAnswer, linePoints, percentOf, pieSlices } from './chart.js'
import { loadLatest } from './latestLoad.js'

const SVG_WIDTH = 100
const SVG_HEIGHT = 50

// The theme's colours for graphical elements, each at least 3:1 against the background
const COLORS = [
	'var(--color-primary-element)',
	'var(--color-element-success, var(--color-success-text))',
	'var(--color-element-warning, var(--color-warning-text))',
	'var(--color-element-error, var(--color-error-text))',
	'var(--color-element-info, var(--color-info-text))',
	'var(--color-text-maxcontrast)',
]

/**
 * Plots a value per group of rows as bars, a line or a pie, with a table of the values as its
 * text alternative. A stacked bar groups by a second field within each bar.
 */
export default {
	name: 'ChartWidget',
	components: { NcEmptyContent, NcLoadingIcon, NcRadioGroup, NcRadioGroupButton, NcTable },
	inject: {
		pageFilter: { default: null },
	},
	props: {
		type: {
			type: String,
			required: true,
		},
		target: {
			type: Object,
			default: null,
		},
		settings: {
			type: Object,
			required: true,
		},
	},
	data() {
		return {
			request: 0,
			SVG_WIDTH,
			SVG_HEIGHT,
			loading: false,
			unavailable: false,
			// the server refused the chart as too large, rather than the viewer's access
			tooLarge: false,
			groups: [],
			// the columns of the source, for the title of the measured column
			columns: [],
			display: 'chart',
		}
	},
	computed: {
		effectiveSettings() {
			return withPageFilter(this.settings, this.pageFilter)
		},
		requestKey() {
			return JSON.stringify([this.type ?? null, this.target, this.effectiveSettings, awaitsPageFilter(this.settings, this.pageFilter), rowChangesOf(this.target)])
		},
		/**
		 * How the values are drawn: bars (also stacked), a line through the groups in their
		 * order, or a pie of the parts of the total. A stacked bar is always bars.
		 */
		shape() {
			const chartType = this.settings.chartType
			return !this.isStacked && (chartType === 'line' || chartType === 'pie') ? chartType : 'bar'
		},
		// A pie lists the slices it draws, in their colours; bars list their stacks
		legend() {
			return this.shape === 'pie'
				? this.pieSlices.map(slice => ({ label: slice.label, index: slice.index }))
				: this.stacks.map((label, index) => ({ label, index }))
		},
		linePoints() {
			return linePoints(this.rows, SVG_WIDTH, SVG_HEIGHT)
		},
		pieSlices() {
			return pieSlices(this.rows)
		},
		isStacked() {
			return this.type === 'stackedbar'
		},
		tableColumns() {
			return [
				{ key: 'label', label: t('tables', 'Group') },
				...this.stacks.map((stack, index) => ({ key: 'v' + index, label: stack, align: 'end' })),
			]
		},
		tableRows() {
			return this.rows.map(row => Object.fromEntries([
				['label', row.label],
				...row.parts.map((part, index) => ['v' + index, this.format(part.value)]),
			]))
		},
		chart() {
			return chartRows(this.groups, this.isStacked, this.valueLabel, t('tables', 'Empty'))
		},
		stacks() {
			return this.chart.stacks
		},
		// The title of the measured column, as the setting names it by technical name or id
		valueLabel() {
			if (this.settings.aggregate === 'count' || !this.settings.aggregate) {
				return t('tables', 'Rows')
			}
			const field = String(this.settings.field ?? '')
			return this.columns.find(column => column.technicalName === field || String(column.id) === field)?.title ?? field
		},
		rows() {
			return this.chart.rows
		},
		maximum() {
			return Math.max(0, ...this.rows.map(row => row.total))
		},
	},
	watch: {
		// Compared as text, so a new but equal target or settings object asks the server nothing
		requestKey: 'load',
	},
	mounted() {
		this.load()
	},
	methods: {
		t,
		format(value) {
			return value === null || value === undefined ? '–' : Number(value).toLocaleString(undefined, { maximumFractionDigits: 2 })
		},
		percent(value) {
			return percentOf(value, this.maximum)
		},
		color(index) {
			return COLORS[index % COLORS.length]
		},
		async load() {
			if (!this.target) {
				this.unavailable = true
				return
			}
			const groupBy = this.isStacked ? [this.settings.groupBy, this.settings.stackBy] : [this.settings.groupBy]
			const bucket = this.settings.bucket && this.settings.bucket !== 'none' ? this.settings.bucket : null
			this.loading = true
			this.unavailable = false
			this.tooLarge = false
			const request = ++this.request
			if (awaitsPageFilter(this.settings, this.pageFilter)) {
				return
			}
			await loadLatest(
				() => request === this.request,
				() => [
					fetchGrouped(this.target, this.effectiveSettings, groupBy, bucket),
					// only names the measured column, so the chart shows without it
					fetchColumns(this.target).catch(() => []),
				],
				({ results, failed, error }) => {
					if (failed) {
						this.unavailable = true
						this.tooLarge = isTooLargeAnswer(error)
					} else {
						this.groups = results[0]
						this.columns = results[1]
					}
					this.loading = false
				},
			)
		},
	},
}
</script>

<style lang="scss" scoped>
.chart-widget {
	display: flex;
	flex-direction: column;
	gap: calc(2 * var(--default-grid-baseline));
	height: 100%;
	padding: calc(3 * var(--default-grid-baseline)) calc(4 * var(--default-grid-baseline));
	overflow: auto;
	min-width: 0;

	&__bars, &__legend {
		list-style: none;
		margin: 0;
		padding: 0;
	}

	&__bar-row {
		display: grid;
		grid-template-columns: minmax(4em, 30%) 1fr auto;
		align-items: center;
		gap: calc(2 * var(--default-grid-baseline));
		margin-bottom: var(--default-grid-baseline);
	}

	&__bar-label {
		overflow: hidden;
		text-overflow: ellipsis;
		white-space: nowrap;
	}

	&__bar {
		display: flex;
		height: calc(4 * var(--default-grid-baseline));
		min-width: 0;
	}

	&__segment {
		display: block;
		height: 100%;
	}

	&__legend {
		display: flex;
		flex-wrap: wrap;
		gap: calc(3 * var(--default-grid-baseline));
		color: var(--color-text-maxcontrast);
	}

	&__swatch {
		display: inline-block;
		width: 0.8em;
		height: 0.8em;
		margin-inline-end: var(--default-grid-baseline);
	}

	&__svg {
		width: 100%;
		height: calc(40 * var(--default-grid-baseline));
		overflow: visible;
	}

	&__line-labels {
		display: flex;
		justify-content: space-between;
		gap: var(--default-grid-baseline);
		list-style: none;
		margin: 0;
		padding: 0;
		color: var(--color-text-maxcontrast);
		overflow: hidden;
	}

	&__svg--pie {
		max-width: calc(40 * var(--default-grid-baseline));
		align-self: center;
	}

	&__axis {
		stroke: var(--color-border);
		vector-effect: non-scaling-stroke;
	}

	&__table {
		width: 100%;
	}
}
</style>
