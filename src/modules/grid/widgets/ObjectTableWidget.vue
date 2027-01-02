<!--
  - SPDX-FileCopyrightText: 2026 Nextcloud GmbH and Nextcloud contributors
  - SPDX-License-Identifier: AGPL-3.0-or-later
-->
<template>
	<div class="object-table-widget" data-cy="objectTableWidget">
		<NcEmptyContent v-if="unavailable" :name="t('tables', 'This list is not available to you')" />
		<template v-else>
			<div class="object-table-widget__scroll">
				<NcTable v-model:sort="tableSort"
					:caption="t('tables', 'Rows')"
					:columns="tableColumns"
					:rows="tableRows"
					:loading="loading"
					@row-click="item => open(item.row)">
					<template v-for="(column, index) in tableColumns" :key="column.key" #[`cell-${column.key}`]="{ row: item, value }">
						<NcButton v-if="index === 0"
							variant="tertiary-no-background"
							class="object-table-widget__open"
							data-cy="objectTableRow"
							@click.stop="open(item.row)">
							{{ value || '#' + item.id }}
						</NcButton>
						<template v-else>
							{{ value }}
						</template>
					</template>
					<template v-if="canEdit || quickEditFields.length > 0" #rowActions="{ row: item }">
						<NcButton v-if="canEdit"
							variant="tertiary"
							data-cy="objectTableEdit"
							@click.stop="edit(item.row, [])">
							{{ t('tables', 'Edit') }}
						</NcButton>
						<NcButton v-if="quickEditFields.length > 0"
							variant="tertiary"
							data-cy="objectTableQuickEdit"
							@click.stop="edit(item.row, quickEditFields)">
							{{ t('tables', 'Quick edit') }}
						</NcButton>
					</template>
					<template #empty>
						<p class="object-table-widget__empty">
							{{ t('tables', 'No rows') }}
						</p>
					</template>
				</NcTable>
			</div>
			<NcPagination v-if="pages > 1"
				class="object-table-widget__pager"
				data-cy="objectTablePager"
				:page="page"
				:page-size="pageSize"
				:total-items="total"
				@update:page="go" />
			<RowFormDialog v-if="editing"
				:target="target"
				:row="editing.row"
				:columns="columns"
				:fields="editing.fields"
				:read-only="!canEdit"
				@close="editing = null" />
		</template>
	</div>
</template>

<script>
import { NcButton, NcEmptyContent } from '@nextcloud/vue'
import NcPagination from '../../../shared/components/ncVue/NcPagination.vue'
import NcTable from '../../../shared/components/ncVue/NcTable.vue'
import { translate as t } from '@nextcloud/l10n'
import { fetchRowsPage } from '../../../shared/api/rowsListing.js'
import { cellText, chosenColumns, fetchColumns, openRow } from './listWidget.js'
import { rowChangesOf } from './rowChanges.js'
import RowFormDialog from '../../modals/RowFormDialog.vue'
import permissionsMixin from '../../../shared/components/ncTable/mixins/permissionsMixin.js'
import { useTablesStore } from '../../../store/store.js'

/**
 * A light, read-only list of the rows of a table or view with the columns chosen in its
 * settings, one page at a time from the rows listing. A row opens in the row's page. A user who
 * may edit the rows gets an Edit action per row; the quick edit columns of the settings add a
 * Quick edit action, read-only for a user who may not edit.
 */
export default {
	name: 'ObjectTableWidget',
	components: { NcButton, NcEmptyContent, NcPagination, NcTable, RowFormDialog },
	mixins: [permissionsMixin],
	inject: {
		// The detail page route of a row, when the application has one for its table
		tablesRowLink: { default: null },
	},
	props: {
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
			columns: [],
			rows: [],
			page: 1,
			pages: 0,
			total: 0,
			sort: this.settings.sort ?? '',
			loading: false,
			unavailable: false,
			request: 0,
			editing: null,
			// the target and settings the list was last read for
			loadedConfig: null,
		}
	},
	computed: {
		configKey() {
			return JSON.stringify([this.target, this.settings])
		},
		// The table or view of the list as the store knows it, for its permissions
		element() {
			if (!this.target) {
				return null
			}
			const store = useTablesStore()
			return this.target.type === 'view' ? store.getView(this.target.id) : store.tables.find(table => table.id === this.target.id)
		},
		canEdit() {
			return !!this.element && this.canUpdateData(this.element)
		},
		// Technical names or ids, separated by commas, as the columns setting
		quickEditFields() {
			return String(this.settings.quickEditColumns ?? '').trim() === '' ? [] : chosenColumns(this.columns, this.settings.quickEditColumns, 0).map(column => column.id)
		},
		sourceKey() {
			return JSON.stringify([this.configKey, rowChangesOf(this.target)])
		},
		shownColumns() {
			return chosenColumns(this.columns, this.settings.columns, 3)
		},
		sortDescending() {
			return this.sort.startsWith('-')
		},
		pageSize() {
			return Number(this.settings.pageSize) || 10
		},
		tableColumns() {
			return this.shownColumns.map(column => ({ key: 'c' + column.id, label: column.title, sortable: true }))
		},
		tableRows() {
			return this.rows.map(row => {
				const item = { id: row.id, row }
				for (const column of this.shownColumns) {
					item['c' + column.id] = cellText(row, column)
				}
				return item
			})
		},
		tableSort: {
			get() {
				const column = this.shownColumns.find(candidate => this.sortField(candidate))
				return column ? { key: 'c' + column.id, order: this.sortDescending ? 'desc' : 'asc' } : null
			},
			set(sort) {
				const column = sort ? this.shownColumns.find(candidate => 'c' + candidate.id === sort.key) : null
				const field = column ? (column.technicalName || String(column.id)) : ''
				this.sort = field && sort.order === 'desc' ? '-' + field : field
				this.go(1)
			},
		},
	},
	watch: {
		// Compared as text, so a new but equal target or settings object asks the server nothing
		sourceKey: 'refresh',
	},
	mounted() {
		this.reload()
	},
	methods: {
		t,
		cellText,
		sortField(column) {
			const field = this.sort.replace(/^-/, '')
			return field !== '' && (field === column.technicalName || field === String(column.id))
		},
		// A changed row keeps the reader on their page and sort; a changed source or setting starts over
		refresh() {
			return this.configKey === this.loadedConfig ? this.go(this.page) : this.reload()
		},
		async reload() {
			this.loadedConfig = this.configKey
			this.sort = this.settings.sort ?? ''
			if (!this.target) {
				this.unavailable = true
				return
			}
			try {
				this.columns = await fetchColumns(this.target)
				this.unavailable = false
			} catch (e) {
				this.unavailable = true
				return
			}
			await this.go(1)
		},
		async go(page) {
			const request = ++this.request
			this.loading = true
			try {
				const result = await fetchRowsPage(this.target, { page, limit: Number(this.settings.pageSize) || 10, sortField: this.sort })
				// the page is past the end after rows were deleted, so the last page is read
				if (request === this.request && result.rows.length === 0 && page > 1 && result.pages < page) {
					return this.go(Math.max(1, result.pages))
				}
				if (request === this.request) {
					this.rows = result.rows
					this.page = result.page
					this.pages = result.pages
					this.total = result.total
				}
			} catch (e) {
				if (request === this.request) {
					this.unavailable = true
				}
			} finally {
				if (request === this.request) {
					this.loading = false
				}
			}
		},
		edit(row, fields) {
			this.editing = { row, fields }
		},
		open(row) {
			openRow(this.$router, this.$route, this.target, row, this.columns, this.tablesRowLink)
		},
	},
}
</script>

<style lang="scss" scoped>
.object-table-widget {
	display: flex;
	flex-direction: column;
	height: 100%;
	min-width: 0;

	&__scroll {
		flex: 1 1 auto;
		overflow: auto;
	}

	&__empty {
		padding: calc(2 * var(--default-grid-baseline));
		color: var(--color-text-maxcontrast);
	}

	&__pager {
		display: flex;
		align-items: center;
		justify-content: center;
		gap: calc(2 * var(--default-grid-baseline));
		padding: var(--default-grid-baseline);
	}
}
</style>
