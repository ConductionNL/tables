<!--
  - SPDX-FileCopyrightText: 2026 Nextcloud GmbH and Nextcloud contributors
  - SPDX-License-Identifier: AGPL-3.0-or-later
-->
<template>
	<form class="page-filter-widget" data-cy="pageFilterWidget" @submit.prevent="apply">
		<template v-for="field in fields" :key="field.field">
			<div v-if="field.isDate" class="page-filter-widget__period" data-cy="pageFilterPeriod">
				<NcRadioGroup :model-value="periodOf(field.field).preset"
					:label="field.title"
					@update:model-value="preset => setPreset(field.field, preset)">
					<NcRadioGroupButton v-for="choice in periodChoices"
						:key="choice.value"
						:label="choice.label"
						:value="choice.value" />
				</NcRadioGroup>
				<NcDateTimePicker v-if="periodOf(field.field).preset === 'custom'"
					:model-value="rangeOf(field.field)"
					type="date-range"
					:aria-label="t('tables', 'Dates of {column}', { column: field.title })"
					:presets="rangePresets"
					clearable
					@update:model-value="range => setRange(field.field, range)" />
			</div>
			<NcSelect v-else-if="field.options"
				v-model="values[field.field]"
				class="page-filter-widget__input"
				:input-label="field.title"
				:options="field.options"
				label="label"
				:reduce="option => String(option.id)" />
			<NcTextField v-else
				v-model="values[field.field]"
				class="page-filter-widget__input"
				:label="field.title" />
		</template>
		<div class="page-filter-widget__actions">
			<NcButton type="submit" variant="primary" :disabled="!pageFilter || saving">
				{{ t('tables', 'Apply') }}
			</NcButton>
			<NcButton :disabled="!pageFilter || saving" @click="clear">
				{{ t('tables', 'Clear') }}
			</NcButton>
		</div>
	</form>
</template>

<script>
import { NcButton, NcDateTimePicker, NcRadioGroup, NcRadioGroupButton, NcSelect, NcTextField } from '@nextcloud/vue'
import { translate as t } from '@nextcloud/l10n'
import { showError } from '@nextcloud/dialogs'
import { fetchColumns, fetchPageFilter, periodFilters, periodOf, savePageFilter, sharedFilterFields } from './aggregate.js'
import { widgetTarget } from '../gridLayout.js'

/**
 * Sets a filter that the widgets of the same page follow when their settings say so. The
 * filter is kept for the viewer only, never in the page. It offers the columns that the
 * following widgets share, or those of them named in its settings.
 */
export default {
	name: 'PageFilterWidget',
	components: { NcButton, NcDateTimePicker, NcRadioGroup, NcRadioGroupButton, NcSelect, NcTextField },
	inject: {
		pageFilter: { default: null },
		gridLevel: { default: null },
	},
	props: {
		settings: {
			type: Object,
			required: true,
		},
	},
	data() {
		return {
			values: {},
			periods: {},
			saving: false,
			columnLists: [],
		}
	},
	computed: {
		names() {
			return (this.settings.fields ?? '').split(',').map(field => field.trim()).filter(Boolean)
		},
		followedTargets() {
			const widgets = Object.values(this.gridLevel?.widgetsByKey() ?? {})
			const nodes = this.gridLevel?.nodes() ?? {}
			const targets = new Map()
			for (const widget of widgets) {
				const target = widget.settings?.pageFilter === 'follow' ? widgetTarget(widget, nodes) : null
				if (target) {
					targets.set(target.type + ':' + target.id, target)
				}
			}
			return [...targets.values()]
		},
		fields() {
			return sharedFilterFields(this.columnLists, this.names)
		},
		periodChoices() {
			return [
				{ value: 'any', label: t('tables', 'Any time') },
				{ value: 'week', label: t('tables', 'This week') },
				{ value: 'month', label: t('tables', 'This month') },
				{ value: 'quarter', label: t('tables', 'This quarter') },
				{ value: 'custom', label: t('tables', 'Dates') },
			]
		},
		rangePresets() {
			const today = new Date()
			const daysAgo = days => new Date(today.getFullYear(), today.getMonth(), today.getDate() - days)
			return [
				{ label: t('tables', 'Last 7 days'), value: [daysAgo(6), daysAgo(0)] },
				{ label: t('tables', 'Last 30 days'), value: [daysAgo(29), daysAgo(0)] },
				{ label: t('tables', 'This year'), value: [new Date(today.getFullYear(), 0, 1), daysAgo(0)] },
			]
		},
	},
	watch: {
		followedTargets: 'loadColumns',
	},
	async mounted() {
		this.loadColumns()
		if (!this.pageFilter) {
			return
		}
		try {
			this.setFilters(await fetchPageFilter(this.pageFilter.contextId, this.pageFilter.pageId))
		} catch (e) {
			// without a kept filter the page shows everything
		} finally {
			this.pageFilter.ready = true
		}
	},
	methods: {
		t,
		async loadColumns() {
			const targets = this.followedTargets
			try {
				const columnLists = await Promise.all(targets.map(fetchColumns))
				if (targets === this.followedTargets) {
					this.columnLists = columnLists
				}
			} catch (e) {
				this.columnLists = []
			}
		},
		setFilters(filters) {
			this.pageFilter.filters = filters
			this.values = Object.fromEntries(filters.map(filter => [filter.field, filter.value]))
			const fields = [...new Set(filters.map(filter => filter.field))]
			this.periods = Object.fromEntries(fields.map(field => [field, periodOf(filters, field)]))
		},
		periodOf(field) {
			return this.periods[field] ?? { preset: 'any', from: '', to: '' }
		},
		setPreset(field, preset) {
			this.periods = { ...this.periods, [field]: { ...this.periodOf(field), preset } }
		},
		rangeOf(field) {
			const { from, to } = this.periodOf(field)
			const toDate = value => {
				const [y, m, d] = value.split('-').map(Number)
				return new Date(y, m - 1, d)
			}
			return from && to ? [toDate(from), toDate(to)] : null
		},
		setRange(field, range) {
			const day = date => [date.getFullYear(), String(date.getMonth() + 1).padStart(2, '0'), String(date.getDate()).padStart(2, '0')].join('-')
			const [from, to] = Array.isArray(range) ? range.map(day) : ['', '']
			this.periods = { ...this.periods, [field]: { preset: 'custom', from, to } }
		},
		async save(filters) {
			this.saving = true
			try {
				this.setFilters(await savePageFilter(this.pageFilter.contextId, this.pageFilter.pageId, filters))
			} catch (e) {
				showError(t('tables', 'Could not apply the filter'))
			} finally {
				this.saving = false
			}
		},
		apply() {
			const filters = this.fields.flatMap(field => {
				if (field.isDate) {
					return periodFilters(field.field, this.periodOf(field.field))
				}
				const value = String(this.values[field.field] ?? '').trim()
				return value === '' ? [] : [{ field: field.field, operator: field.operator, value }]
			})
			return this.save(filters)
		},
		clear() {
			return this.save([])
		},
	},
}
</script>

<style lang="scss" scoped>
.page-filter-widget {
	display: flex;
	flex-wrap: wrap;
	align-items: flex-end;
	gap: calc(2 * var(--default-grid-baseline));
	height: 100%;
	padding: calc(3 * var(--default-grid-baseline)) calc(4 * var(--default-grid-baseline));
	min-width: 0;
	// a grid cell keeps its height when the page reflows on a narrow screen
	overflow-y: auto;

	&__input {
		flex: 1 1 12em;
		min-width: 0;
	}

	&__period {
		display: flex;
		flex-direction: column;
		gap: var(--default-grid-baseline);
		flex: 1 1 100%;
		min-width: 0;

		// the bar of periods wraps instead of overflowing the widget on a narrow screen
		:deep([class*="ncFormBox_row"]) {
			flex-wrap: wrap;
		}

		:deep([class*="radioGroupButton_"]) {
			flex: 1 1 auto;
		}
	}

	&__actions {
		display: flex;
		gap: var(--default-grid-baseline);
	}
}
</style>
