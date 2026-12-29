<!--
  - SPDX-FileCopyrightText: 2026 Nextcloud GmbH and Nextcloud contributors
  - SPDX-License-Identifier: AGPL-3.0-or-later
-->
<template>
	<div class="stat-widget" data-cy="statWidget">
		<NcLoadingIcon v-if="loading" :size="32" />
		<NcEmptyContent v-else-if="unavailable" :name="t('tables', 'This number is not available')" />
		<template v-else>
			<ul v-if="type === 'statsblock'" class="stat-widget__block">
				<li v-for="(stat, index) in settings.stats" :key="index" class="stat-widget__item">
					<span class="stat-widget__value" data-cy="statWidgetValue">{{ format(values[index]) }}</span>
					<span class="stat-widget__label">{{ stat.label }}</span>
				</li>
			</ul>
			<template v-else>
				<span class="stat-widget__value" data-cy="statWidgetValue">{{ format(values[0]) }}</span>
				<span v-if="type === 'delta'" class="stat-widget__label">
					{{ deltaLabel }}
				</span>
				<NcProgressBar v-if="type === 'gauge'"
					:value="gaugePercent"
					size="medium"
					:aria-label="t('tables', '{value} of {target}', { value: format(values[0]), target: format(settings.target) })" />
				<span v-if="type === 'gauge'" class="stat-widget__label">
					{{ t('tables', 'of {target}', { target: format(settings.target) }) }}
				</span>
			</template>
		</template>
	</div>
</template>

<script>
import { NcEmptyContent, NcLoadingIcon, NcProgressBar } from '@nextcloud/vue'
import { translate as t } from '@nextcloud/l10n'
import { fetchAggregate, periodBounds, withPageFilter } from './aggregate.js'

export default {
	name: 'StatWidget',
	components: { NcEmptyContent, NcLoadingIcon, NcProgressBar },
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
			values: [],
		}
	},
	computed: {
		effectiveSettings() {
			return withPageFilter(this.settings, this.pageFilter)
		},
		gaugePercent() {
			const target = Number(this.settings.target)
			return target > 0 ? Math.max(0, Math.min(100, Math.round(100 * (this.values[0] ?? 0) / target))) : 0
		},
		deltaLabel() {
			const [current, previous] = this.values
			if (current === null || previous === null || previous === undefined) {
				return t('tables', 'No earlier value')
			}
			const change = current - previous
			return change >= 0
				? t('tables', '{change} more than the period before', { change: this.format(change) })
				: t('tables', '{change} less than the period before', { change: this.format(-change) })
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
		format(value) {
			return value === null || value === undefined ? '–' : Number(value).toLocaleString(undefined, { maximumFractionDigits: 2 })
		},
		requests() {
			if (this.type === 'statsblock') {
				return (this.settings.stats ?? []).map(stat => fetchAggregate(this.target, { ...stat, filter: this.effectiveSettings.filter }))
			}
			if (this.type === 'delta') {
				const bounds = periodBounds(this.settings.period)
				const field = this.settings.dateField || 'createdAt'
				return [
					fetchAggregate(this.target, this.effectiveSettings, [
						{ field, operator: 'is-greater-than-or-equal', value: bounds.currentStart },
						{ field, operator: 'is-lower-than', value: bounds.nextStart },
					]),
					fetchAggregate(this.target, this.effectiveSettings, [
						{ field, operator: 'is-greater-than-or-equal', value: bounds.previousStart },
						{ field, operator: 'is-lower-than', value: bounds.currentStart },
					]),
				]
			}
			return [fetchAggregate(this.target, this.effectiveSettings)]
		},
		async load() {
			if (!this.target) {
				this.unavailable = true
				return
			}
			this.loading = true
			this.unavailable = false
const request = ++this.request
			try {
				const values = await Promise.all(this.requests())
				// an answer to an earlier request, overtaken by a newer one, is dropped
				if (request !== this.request) {
					return
				}
				this.values = values
			} catch (e) {
				// a source the viewer cannot read, or that is gone, shows no number
				this.unavailable = true
			} finally {
				this.loading = false
			}
		},
	},
}
</script>

<style lang="scss" scoped>
.stat-widget {
	display: flex;
	flex-direction: column;
	justify-content: center;
	gap: var(--default-grid-baseline);
	height: 100%;
	padding: calc(3 * var(--default-grid-baseline)) calc(4 * var(--default-grid-baseline));
	min-width: 0;

	&__value {
		font-size: 2em;
		font-weight: bold;
		line-height: 1.2;
		overflow-wrap: anywhere;
	}

	&__label {
		color: var(--color-text-maxcontrast);
	}

	&__block {
		display: flex;
		flex-wrap: wrap;
		gap: calc(4 * var(--default-grid-baseline));
	}

	&__item {
		display: flex;
		flex-direction: column;
		min-width: 0;
	}
}
</style>
