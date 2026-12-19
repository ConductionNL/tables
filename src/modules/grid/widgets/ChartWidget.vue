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
			<ul v-if="display === 'chart'" class="chart-widget__bars" aria-hidden="true">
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
			<ul v-if="display === 'chart' && stacks.length > 1" class="chart-widget__legend" aria-hidden="true">
				<li v-for="(stack, index) in stacks" :key="stack">
					<span class="chart-widget__swatch" :style="{ backgroundColor: color(index) }" />{{ stack }}
				</li>
			</ul>
			<table :class="{ 'hidden-visually': display === 'chart' }" class="chart-widget__table" data-cy="chartWidgetTable">
				<thead>
					<tr>
						<th scope="col">
							{{ t('tables', 'Group') }}
						</th>
						<th v-for="stack in stacks" :key="stack" scope="col">
							{{ stack }}
						</th>
					</tr>
				</thead>
				<tbody>
					<tr v-for="row in rows" :key="row.label">
						<th scope="row">
							{{ row.label }}
						</th>
						<td v-for="(part, index) in row.parts" :key="index">
							{{ format(part.value) }}
						</td>
					</tr>
				</tbody>
			</table>
		</template>
	</div>
</template>

<script>
import { NcEmptyContent, NcLoadingIcon, NcRadioGroup, NcRadioGroupButton } from '@nextcloud/vue'
import { translate as t } from '@nextcloud/l10n'
import { fetchGrouped, withPageFilter } from './aggregate.js'

// Theme colours, so the bars follow light, dark and high contrast
const COLORS = ['var(--color-primary-element)', 'var(--color-success)', 'var(--color-warning)', 'var(--color-error)', 'var(--color-info)', 'var(--color-text-maxcontrast)']

/**
 * Plots a value per group of rows as bars, with a table of the values as its text
 * alternative. A stacked bar groups by a second field within each bar.
 */
export default {
	name: 'ChartWidget',
	components: { NcEmptyContent, NcLoadingIcon, NcRadioGroup, NcRadioGroupButton },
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
		isStacked() {
			return this.type === 'stackedbar'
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
		target: 'load',
		effectiveSettings: { handler: 'load', deep: true },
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
			try {
				const groups = await fetchGrouped(this.target, this.effectiveSettings, groupBy, bucket)
				// an answer to an earlier request, overtaken by a newer one, is dropped
				if (request !== this.request) {
					return
				}
				this.groups = groups
			} catch (e) {
				this.unavailable = true
			} finally {
				this.loading = false
			}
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

	&__table {
		width: 100%;

		th, td {
			padding: var(--default-grid-baseline) calc(2 * var(--default-grid-baseline));
			text-align: start;
		}

		td {
			text-align: end;
		}
	}
}
</style>
