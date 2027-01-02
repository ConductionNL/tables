<!--
  - SPDX-FileCopyrightText: 2026 Nextcloud GmbH and Nextcloud contributors
  - SPDX-License-Identifier: AGPL-3.0-or-later
-->
<template>
	<div class="stat-widget" data-cy="statWidget">
		<NcLoadingIcon v-if="loading" :size="32" />
		<NcEmptyContent v-else-if="unavailable" :name="t('tables', 'This number is not available')" />
		<template v-else>
			<div v-if="type === 'statsblock'" class="stat-widget__block">
				<NcStatsBlock v-for="item in statsBlockItems"
					:key="item.key"
					:label="item.label"
					:value="item.value"
					data-cy="statsBlockItem" />
			</div>
			<template v-else>
				<span class="stat-widget__value" data-cy="statWidgetValue">{{ format(values[0], formats[0]) }}</span>
				<span v-if="type === 'delta'" class="stat-widget__label">
					{{ deltaLabel }}
				</span>
				<NcProgressBar v-if="type === 'gauge'"
					:value="gaugePercent"
					size="medium"
					:aria-label="t('tables', '{value} of {target}', { value: format(values[0], formats[0]), target: format(settings.target, formats[0]) })" />
				<span v-if="type === 'gauge'" class="stat-widget__label">
					{{ t('tables', 'of {target}', { target: format(settings.target, formats[0]) }) }}
				</span>
			</template>
		</template>
	</div>
</template>

<script>
import { NcEmptyContent, NcLoadingIcon, NcProgressBar } from '@nextcloud/vue'
import NcStatsBlock from '../../../shared/components/ncVue/NcStatsBlock.vue'
import { translate as t } from '@nextcloud/l10n'
import { fetchAggregate, withPageFilter, awaitsPageFilter } from './aggregate.js'
import { rowChangesOf } from './rowChanges.js'
import { formatStatValue } from './statFormat.js'
import { loadLatest } from './latestLoad.js'
import { deltaChange, gaugePercent, statRequests } from './statWidget.js'

export default {
	name: 'StatWidget',
	components: { NcEmptyContent, NcLoadingIcon, NcProgressBar, NcStatsBlock },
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
			// the number format of the column each value is computed over
			formats: [],
		}
	},
	computed: {
		effectiveSettings() {
			return withPageFilter(this.settings, this.pageFilter)
		},
		requestKey() {
			return JSON.stringify([this.type ?? null, this.target, this.effectiveSettings, awaitsPageFilter(this.settings, this.pageFilter), rowChangesOf(this.target)])
		},
		statsBlockItems() {
			return (this.settings.stats ?? []).map((stat, index) => ({ key: String(index), label: stat.label, value: this.format(this.values[index], this.formats[index]) }))
		},
		gaugePercent() {
			return gaugePercent(this.values[0], this.settings.target)
		},
		deltaLabel() {
			const change = deltaChange(this.values[0], this.values[1])
			if (change === null) {
				return t('tables', 'No earlier value')
			}
			return change >= 0
				? t('tables', '{change} more than the period before', { change: this.format(change, this.formats[0]) })
				: t('tables', '{change} less than the period before', { change: this.format(-change, this.formats[0]) })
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
		format(value, format = null) {
			return formatStatValue(value, format)
		},
		async load() {
			if (!this.target) {
				this.unavailable = true
				return
			}
			this.loading = true
			this.unavailable = false
			const request = ++this.request
			if (awaitsPageFilter(this.settings, this.pageFilter)) {
				return
			}
			await loadLatest(
				() => request === this.request,
				() => statRequests(this.type, this.settings, this.effectiveSettings)
					.map(({ settings, extraFilters }) => fetchAggregate(this.target, settings, extraFilters)),
				({ results, failed }) => {
					if (failed) {
						// a source the viewer cannot read, or that is gone, shows no number
						this.unavailable = true
					} else {
						this.values = results.map(result => result.value)
						this.formats = results.map(result => result.format)
					}
					this.loading = false
				},
			)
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
		display: grid;
		grid-template-columns: repeat(auto-fill, minmax(10em, 1fr));
		gap: calc(2 * var(--default-grid-baseline));
	}
}
</style>
