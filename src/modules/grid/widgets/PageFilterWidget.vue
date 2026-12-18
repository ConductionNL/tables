<!--
  - SPDX-FileCopyrightText: 2026 Nextcloud GmbH and Nextcloud contributors
  - SPDX-License-Identifier: AGPL-3.0-or-later
-->
<template>
	<form class="page-filter-widget" data-cy="pageFilterWidget" @submit.prevent="apply">
		<NcTextField v-for="field in fields"
			:key="field"
			v-model="values[field]"
			class="page-filter-widget__input"
			:label="field" />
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
import { NcButton, NcTextField } from '@nextcloud/vue'
import { translate as t } from '@nextcloud/l10n'
import { showError } from '@nextcloud/dialogs'
import { fetchPageFilter, savePageFilter } from './aggregate.js'

/**
 * Sets a filter that the widgets of the same page follow when their settings say so. The
 * filter is kept for the viewer only, never in the page.
 */
export default {
	name: 'PageFilterWidget',
	components: { NcButton, NcTextField },
	inject: {
		pageFilter: { default: null },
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
			saving: false,
		}
	},
	computed: {
		fields() {
			return (this.settings.fields ?? '').split(',').map(field => field.trim()).filter(Boolean)
		},
	},
	async mounted() {
		if (!this.pageFilter) {
			return
		}
		try {
			this.setFilters(await fetchPageFilter(this.pageFilter.contextId, this.pageFilter.pageId))
		} catch (e) {
			// without a kept filter the page shows everything
		}
	},
	methods: {
		t,
		setFilters(filters) {
			this.pageFilter.filters = filters
			this.values = Object.fromEntries(filters.map(filter => [filter.field, filter.value]))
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
			const filters = this.fields
				.filter(field => (this.values[field] ?? '').trim() !== '')
				.map(field => ({ field, operator: 'is-equal', value: this.values[field].trim() }))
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

	&__input {
		flex: 1 1 12em;
		min-width: 0;
	}

	&__actions {
		display: flex;
		gap: var(--default-grid-baseline);
	}
}
</style>
