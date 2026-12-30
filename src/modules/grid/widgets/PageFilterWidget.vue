<!--
  - SPDX-FileCopyrightText: 2026 Nextcloud GmbH and Nextcloud contributors
  - SPDX-License-Identifier: AGPL-3.0-or-later
-->
<template>
	<div ref="root" class="page-filter-widget" data-cy="pageFilterWidget">
		<PageFilterFields v-if="!narrow"
			v-model:values="values"
			v-model:periods="periods"
			:fields="fields"
			:disabled="!pageFilter || saving"
			@apply="apply"
			@clear="clear" />
		<NcButton v-else
			class="page-filter-widget__open"
			wide
			data-cy="pageFilterOpen"
			@click="dialogOpen = true">
			<template #icon>
				<FilterOutline :size="20" />
			</template>
			{{ activeCount > 0 ? n('tables', 'Filter, {count} set', 'Filter, {count} set', activeCount, { count: activeCount }) : t('tables', 'Filter') }}
		</NcButton>
		<PageFilterDialog v-if="dialogOpen" @close="dialogOpen = false">
			<PageFilterFields v-model:values="values"
				v-model:periods="periods"
				:fields="fields"
				:disabled="!pageFilter || saving"
				@apply="applyAndClose"
				@clear="clearAndClose" />
		</PageFilterDialog>
	</div>
</template>

<script>
import { NcButton } from '@nextcloud/vue'
import { translate as t, translatePlural as n } from '@nextcloud/l10n'
import FilterOutline from 'vue-material-design-icons/FilterOutline.vue'
import PageFilterDialog from '../../modals/PageFilterDialog.vue'
import PageFilterFields from './PageFilterFields.vue'
import { showError } from '@nextcloud/dialogs'
import { fetchColumns, fetchPageFilter, periodFilters, periodOf, savePageFilter, sharedFilterFields } from './aggregate.js'
import { widgetTarget } from '../gridLayout.js'

// The width, in pixels, below which the fields do not fit next to each other
const NARROW_WIDTH = 560

/**
 * Sets a filter that the widgets of the same page follow when their settings say so. The
 * filter is kept for the viewer only, never in the page. It offers the columns that the
 * following widgets share, or those of them named in its settings.
 */
export default {
	name: 'PageFilterWidget',
	components: { FilterOutline, NcButton, PageFilterDialog, PageFilterFields },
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
			// Below this width the fields open in a dialog from one button
			narrow: false,
			dialogOpen: false,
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
		// The columns the kept filter narrows
		activeCount() {
			return new Set((this.pageFilter?.filters ?? []).map(filter => filter.field)).size
		},
	},
	watch: {
		followedTargets: 'loadColumns',
	},
	async mounted() {
		this.resizeObserver = new ResizeObserver(entries => {
			this.narrow = (entries[0]?.contentRect.width ?? 0) < NARROW_WIDTH
		})
		this.resizeObserver.observe(this.$refs.root)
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
	beforeUnmount() {
		this.resizeObserver?.disconnect()
	},
	methods: {
		t,
		n,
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
		async applyAndClose() {
			await this.apply()
			this.dialogOpen = false
		},
		async clearAndClose() {
			await this.clear()
			this.dialogOpen = false
		},
	},
}
</script>

<style lang="scss" scoped>
.page-filter-widget {
	height: 100%;
	padding: calc(3 * var(--default-grid-baseline)) calc(4 * var(--default-grid-baseline));
	min-width: 0;
	box-sizing: border-box;
}
</style>
