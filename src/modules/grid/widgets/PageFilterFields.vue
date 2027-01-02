<!--
  - SPDX-FileCopyrightText: 2026 Nextcloud GmbH and Nextcloud contributors
  - SPDX-License-Identifier: AGPL-3.0-or-later
-->
<template>
	<form class="page-filter-fields" data-cy="pageFilterFields" @submit.prevent="$emit('apply')">
		<template v-for="field in fields" :key="field.field">
			<div v-if="field.isDate" class="page-filter-fields__period" data-cy="pageFilterPeriod">
				<NcSelect class="page-filter-fields__input"
					:model-value="periodChoices.find(choice => choice.value === periodOf(field.field).preset)"
					:input-label="field.title"
					:options="periodChoices"
					:clearable="false"
					label="label"
					@update:model-value="choice => setPreset(field.field, choice?.value ?? 'any')" />
				<NcDateTimePicker v-if="periodOf(field.field).preset === 'custom'"
					:model-value="rangeOf(field.field)"
					type="date-range"
					:aria-label="t('tables', 'Dates of {column}', { column: field.title })"
					:presets="rangePresets"
					clearable
					@update:model-value="range => setRange(field.field, range)" />
			</div>
			<NcSelect v-else-if="field.options"
				class="page-filter-fields__input"
				:model-value="field.options.find(option => String(option.id) === String(values[field.field] ?? '')) ?? null"
				:input-label="field.title"
				:options="field.options"
				label="label"
				@update:model-value="option => setValue(field.field, option ? String(option.id) : '')" />
			<NcTextField v-else
				class="page-filter-fields__input"
				:model-value="values[field.field] ?? ''"
				:label="field.title"
				@update:model-value="text => setValue(field.field, text)" />
		</template>
		<div class="page-filter-fields__actions">
			<NcButton type="submit" variant="primary" :disabled="disabled">
				{{ t('tables', 'Apply') }}
			</NcButton>
			<NcButton :disabled="disabled" @click="$emit('clear')">
				{{ t('tables', 'Clear') }}
			</NcButton>
		</div>
	</form>
</template>

<script>
import { NcButton, NcDateTimePicker, NcSelect, NcTextField } from '@nextcloud/vue'
import { translate as t } from '@nextcloud/l10n'

/**
 * The fields of a page filter with Apply and Clear: a text field or a list of options per
 * column, and for a date column a period to pick, or dates. The page filter widget keeps
 * the values and periods; this form changes copies of them.
 */
export default {
	name: 'PageFilterFields',
	components: { NcButton, NcDateTimePicker, NcSelect, NcTextField },
	props: {
		// {field, title, options, operator, isDate} per column, as sharedFilterFields gives them
		fields: {
			type: Array,
			required: true,
		},
		// the value typed or picked per field
		values: {
			type: Object,
			required: true,
		},
		// the period per date field, {preset, from, to}
		periods: {
			type: Object,
			required: true,
		},
		disabled: {
			type: Boolean,
			default: false,
		},
	},
	emits: ['update:values', 'update:periods', 'apply', 'clear'],
	computed: {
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
	methods: {
		t,
		setValue(field, value) {
			this.$emit('update:values', { ...this.values, [field]: value })
		},
		periodOf(field) {
			return this.periods[field] ?? { preset: 'any', from: '', to: '' }
		},
		setPreset(field, preset) {
			this.$emit('update:periods', { ...this.periods, [field]: { ...this.periodOf(field), preset } })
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
			this.$emit('update:periods', { ...this.periods, [field]: { preset: 'custom', from, to } })
		},
	},
}
</script>

<style lang="scss" scoped>
.page-filter-fields {
	display: flex;
	flex-wrap: wrap;
	align-items: flex-end;
	gap: calc(2 * var(--default-grid-baseline));
	min-width: 0;

	&__input {
		flex: 1 1 12em;
		min-width: 0;
	}

	&__period {
		display: flex;
		flex-wrap: wrap;
		align-items: flex-end;
		gap: var(--default-grid-baseline);
		flex: 1 1 12em;
		min-width: 0;
	}

	&__actions {
		display: flex;
		gap: var(--default-grid-baseline);
	}
}
</style>
