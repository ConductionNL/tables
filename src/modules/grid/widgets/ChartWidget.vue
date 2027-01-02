<!--
  - SPDX-FileCopyrightText: 2026 Nextcloud GmbH and Nextcloud contributors
  - SPDX-License-Identifier: AGPL-3.0-or-later
-->
<template>
	<div class="chart-widget" data-cy="chartWidget">
		<NcLoadingIcon v-if="loading" :size="32" />
		<NcEmptyContent v-else-if="unavailable" :name="t('tables', 'This chart is not available')" />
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
				<path v-for="(slice, index) in pieSlices"
					:key="slice.label"
					:d="slice.path"
					:fill="color(index)">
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
				<li v-for="(entry, index) in legend" :key="entry">
					<span class="chart-widget__swatch" :style="{ backgroundColor: color(index) }" />{{ entry }}
				</li>
			</ul>
			<div :class="{ 'hidden-visually': display === 'chart' }" class="chart-widget__table" data-cy="chartWidgetTable">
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
import { fetchGrouped, withPageFilter, awaitsPageFilter } from './aggregate.js'
import { loadLatest } from './latestLoad.js'

// Theme colours, so the bars follow light, dark and high contrast
const SVG_WIDTH = 100
const SVG_HEIGHT = 50

/**
 * The outline of one pie slice on a circle of radius 1 around the origin.
 *
 * @param {number} start the start angle in radians
 * @param {number} end the end angle in radians
 * @param {number} share the slice's share of the whole, from 0 to 1
 * @return {string} the SVG path
 */
function slicePath(start, end, share) {
	if (share >= 1) {
		return 'M 1 0 A 1 1 0 1 1 -1 0 A 1 1 0 1 1 1 0 Z'
	}
	const large = share > 0.5 ? 1 : 0
	return `M 0 0 L ${Math.cos(start)} ${Math.sin(start)} A 1 1 0 ${large} 1 ${Math.cos(end)} ${Math.sin(end)} Z`
}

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
 * Plots a value per group of rows as bars, with a table of the values as its text
 * alternative. A stacked bar groups by a second field within each bar.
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
			groups: [],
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
		legend() {
			return this.shape === 'pie' ? this.rows.map(row => row.label) : this.stacks
		},
		linePoints() {
			const step = this.rows.length > 1 ? SVG_WIDTH / (this.rows.length - 1) : 0
			return this.rows.map((row, index) => ({
				x: this.rows.length > 1 ? index * step : SVG_WIDTH / 2,
				y: SVG_HEIGHT - SVG_HEIGHT * this.percent(row.total) / 100,
			}))
		},
		pieSlices() {
			const total = this.rows.reduce((sum, row) => sum + Math.max(0, row.total), 0)
			if (total <= 0) {
				return []
			}
			let angle = -Math.PI / 2
			return this.rows.filter(row => row.total > 0).map(row => {
				const share = row.total / total
				const start = angle
				angle += share * 2 * Math.PI
				return { label: row.label, value: row.total, path: slicePath(start, angle, share) }
			})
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
		stacks() {
			if (!this.isStacked) {
				return [this.valueLabel]
			}
			return [...new Set(this.groups.map(group => this.keyLabel(group, 1)))]
		},
		valueLabel() {
			return this.settings.aggregate === 'count' || !this.settings.aggregate ? t('tables', 'Rows') : this.settings.field
		},
		rows() {
			const rows = new Map()
			for (const group of this.groups) {
				const label = this.keyLabel(group, 0)
				if (!rows.has(label)) {
					rows.set(label, { label, parts: this.stacks.map(stack => ({ label: stack, value: 0 })), total: 0 })
				}
				const row = rows.get(label)
				const index = this.isStacked ? this.stacks.indexOf(this.keyLabel(group, 1)) : 0
				row.parts[index].value = group.value ?? 0
				row.total += group.value ?? 0
			}
			return [...rows.values()]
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
		keyLabel(group, position) {
			const key = group.keys[position]
			if (key === null || key === undefined) {
				return t('tables', 'Empty')
			}
			return String(group.labels?.[position] ?? key)
		},
		format(value) {
			return value === null || value === undefined ? '–' : Number(value).toLocaleString(undefined, { maximumFractionDigits: 2 })
		},
		percent(value) {
			return this.maximum > 0 ? Math.max(0, 100 * value / this.maximum) : 0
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
			const request = ++this.request
			if (awaitsPageFilter(this.settings, this.pageFilter)) {
				return
			}
			await loadLatest(
				() => request === this.request,
				() => [fetchGrouped(this.target, this.effectiveSettings, groupBy, bucket)],
				({ results, failed }) => {
					if (failed) {
						this.unavailable = true
					} else {
						this.groups = results[0]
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
