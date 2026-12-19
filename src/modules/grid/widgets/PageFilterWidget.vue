<!--
  - SPDX-FileCopyrightText: 2026 Nextcloud GmbH and Nextcloud contributors
  - SPDX-License-Identifier: AGPL-3.0-or-later
-->
<template>
	<form class="page-filter-widget" data-cy="pageFilterWidget" @submit.prevent="apply">
		<template v-for="field in fields" :key="field.field">
			<NcSelect v-if="field.options"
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
import { NcButton, NcSelect, NcTextField } from '@nextcloud/vue'
import { translate as t } from '@nextcloud/l10n'
import { showError } from '@nextcloud/dialogs'
import { fetchColumns, fetchPageFilter, savePageFilter, sharedFilterFields } from './aggregate.js'
import { widgetTarget } from '../gridLayout.js'

/**
 * Sets a filter that the widgets of the same page follow when their settings say so. The
 * filter is kept for the viewer only, never in the page. It offers the columns that the
 * following widgets share, or those of them named in its settings.
 */
export default {
	name: 'PageFilterWidget',
	components: { NcButton, NcSelect, NcTextField },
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
				.filter(field => String(this.values[field.field] ?? '').trim() !== '')
				.map(field => ({ field: field.field, operator: field.operator, value: String(this.values[field.field]).trim() }))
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
