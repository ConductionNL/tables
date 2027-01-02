<!--
  - SPDX-FileCopyrightText: 2023 Nextcloud GmbH and Nextcloud contributors
  - SPDX-License-Identifier: AGPL-3.0-or-later
-->
<template>
	<div>
		<div v-if="localLoading || !element" class="icon-loading loading-placeholder" />

		<div v-else>
			<CustomView v-if="isView"
				v-model:view-setting="viewSetting"
				:view="element"
				:columns="columns"
				:rows="rows"
				@create-column="createColumn"
				@import="openImportModal"
				@download-csv="downloadCSV"
				@download-filtered-csv="downloadFilteredCSV"
				@toggle-share="toggleShare"
				@show-integration="showIntegration" />
			<CustomTable v-else
				v-model:view-setting="viewSetting"
				:table="element"
				:columns="columns"
				:rows="rows"
				@create-column="createColumn"
				@import="openImportModal"
				@import-scheme="openImportSchemeModal"
				@download-csv="downloadCSV"
				@download-filtered-csv="downloadFilteredCSV"
				@toggle-share="toggleShare"
				@show-integration="showIntegration" />
			<div v-if="serverPaged && pages > 1"
				data-cy="tableServerPager"
				class="server-pager">
				<NcPagination :page="page"
					:page-size="pageSize"
					:total-items="total"
					:aria-label="t('tables', 'Pages of rows')"
					@update:page="goToPage" />
				<span aria-live="polite">
					{{ n('tables', 'Page {page} of {pages}, {total} row', 'Page {page} of {pages}, {total} rows', total, { page, pages, total }) }}
				</span>
				<span v-if="hasPageOnlyFilters" data-cy="tablePageOnlyFilters">
					{{ t('tables', 'Some filters apply to the rows of this page only.') }}
				</span>
			</div>
		</div>
	</div>
</template>

<script>

import { mapState, mapActions, storeToRefs } from 'pinia'
import { emit } from '@nextcloud/event-bus'
import CustomView from './View.vue'
import CustomTable from './Table.vue'
import permissionsMixin from '../../../shared/components/ncTable/mixins/permissionsMixin.js'
import exportTableMixin from '../../../shared/components/ncTable/mixins/exportTableMixin.js'
import { useTablesStore } from '../../../store/store.js'
import { useDataStore } from '../../../store/data.js'
import { computed } from 'vue'
import { showError } from '@nextcloud/dialogs'
import { presetViewSetting } from '../../../shared/utils/viewSetting.js'
import NcPagination from '../../../shared/components/ncVue/NcPagination.vue'
import { pagesOnServer, rowsPagingThreshold, scrollToTop } from '../../../shared/utils/rowsPaging.js'
import { DEFAULT_PAGE_SIZE, listingSorting, pageOnlyFilters } from '../../../shared/api/rowsListing.js'

export default {
	name: 'MainWrapper',

	components: {
		CustomView,
		CustomTable,
		NcPagination,
	},

	mixins: [permissionsMixin, exportTableMixin],

	// Above the row threshold the table shows the page it is given and this wrapper renders the one pager
	provide() {
		return {
			serverPaging: computed(() => this.serverPaged),
		}
	},

	props: {
		element: {
			type: Object,
			default: null,
		},
		isView: {
			type: Boolean,
			default: false,
		},
	},

	emits: ['update:layout'],
	setup(props) {
		const store = useDataStore()
		const { getColumns, getRows } = storeToRefs(store)
		// When using storeToRefs, only the top-level state is made reactive.
		// To make nested dynamic keys reactive, you need to use a computed property or watch for changes.
		const rows = computed(() => getRows.value(props.isView, props.element.id))
		const columns = computed(() => getColumns.value(props.isView, props.element.id))
		return { rows, columns, dataStore: store }
	},

	data() {
		return {
			localLoading: false,
			lastActiveElement: null,
			viewSetting: {},
			serverPaged: false,
			page: 1,
			pages: 0,
			total: 0,
			pageLoading: false,
		}
	},

	computed: {
		// Rows per page of the server pager
		pageSize() {
			return DEFAULT_PAGE_SIZE
		},
		...mapState(useTablesStore, ['activeRowId']),
		// Filters the rows listing cannot express, which the table applies to the rows of the page
		hasPageOnlyFilters() {
			return pageOnlyFilters(this.viewSetting?.filter, this.columns).length > 0
		},
		// How often rows of this table changed through the store, so a paged table reads its page again
		rowChangeCount() {
			const tableId = this.isView ? this.element?.tableId : this.element?.id
			return tableId ? useDataStore().rowChangesOf(tableId) : 0
		},
		// What the server sorts, searches and filters a page by
		pageQueryKey() {
			return JSON.stringify({
				sorting: listingSorting(this.viewSetting),
				search: this.viewSetting?.searchString ?? '',
				filters: this.viewSetting?.filter ?? [],
			})
		},
	},

	watch: {
		element() {
			this.reload()
		},
		// The layout a viewer picks for themselves lives in the local view setting, so the
		// page around this wrapper cannot read it from the store and is told instead.
		'viewSetting.layout'(layout) {
			this.$emit('update:layout', layout ?? null)
		},
		activeRowId() {
			this.openActiveRow()
		},
		pageQueryKey(key, previous) {
			if (this.serverPaged && key !== previous && !this.localLoading) {
				this.loadPage(1)
			}
		},
		// A row added or deleted moves the total and the rows of the page; the reader stays on their page
		rowChangeCount() {
			if (this.serverPaged && !this.localLoading) {
				this.loadPage(this.page, true)
			}
		},
	},

	created() {
		// Counts the page reads, so an overtaken read leaves the pager alone
		this.pageRequest = 0
	},

	beforeMount() {
		this.reload(true)
	},

	methods: {
		...mapActions(useDataStore, ['removeRows', 'clearState', 'loadColumnsFromBE', 'loadRowsFromBE', 'loadRowsPageFromBE', 'loadRelationsFromBE']),
		...mapActions(useTablesStore, ['validateExportAccess']),
		createColumn() {
			emit('tables:column:create', { isView: this.isView, element: this.element })
		},
		async downloadCSV() {
			const access = await this.validateExportAccess({
				id: this.element.id,
				isView: this.isView,
			})

			if (!access?.ok) {
				if (access?.reason === 'NO_ACCESS') {
					showError(t('tables', 'Your access was revoked. Reload the page to update your permissions.'))
				}
				return
			}

			await this.exportRows(null, false)
		},
		/**
		 * Downloads rows as CSV; above the row threshold the table holds one page, so the rows are
		 * read from the server.
		 *
		 * @param {Array|null} rows the rows to download, or null to read them from the server
		 * @param {boolean} matching with null rows: only the rows that match the search and filters
		 */
		async exportRows(rows, matching) {
			try {
				const exported = rows ?? (this.serverPaged
					? await this.serverRowsToExport({ type: this.isView ? 'view' : 'table', id: this.element.id }, this.viewSetting, this.columns, matching)
					: this.rows)
				this.downloadCsv(exported, this.columns, this.element.title)
			} catch {
				showError(t('tables', 'The rows could not be exported.'))
			}
		},
		async downloadFilteredCSV(rows) {
			const access = await this.validateExportAccess({
				id: this.element.id,
				isView: this.isView,
			})

			if (!access?.ok) {
				if (access?.reason === 'NO_ACCESS') {
					showError(t('tables', 'Your access was revoked. Reload the page to update your permissions.'))
				}
				return
			}

			await this.exportRows(rows, true)
		},
		toggleShare() {
			emit('tables:sidebar:sharing', { open: true, tab: 'sharing' })
		},
		showIntegration() {
			emit('tables:sidebar:integration', { open: true, tab: 'integration' })
		},
		openImportModal() {
			emit('tables:modal:import', { element: this.element, isView: this.isView })
		},
		openImportSchemeModal() {
			emit('tables:modal:table-scheme-import', { table: this.element })
		},
		deleteRows(rowIds) {
			this.rowsToDelete = rowIds
		},
		async reload(force = false) {
			if (!this.element) {
				return
			}

			// Used to reload View from backend, in case there are Filter updates
			const isLastElementSameAndView = this.element.id === this.lastActiveElement?.id && this.isView === this.lastActiveElement?.isView

			if (!this.lastActiveElement || this.element.id !== this.lastActiveElement.id || isLastElementSameAndView || this.isView !== this.lastActiveElement.isView || force) {
				this.localLoading = true

				// Since we show one page at a time, no need keep other tables in the store
				this.clearState()

				this.viewSetting = presetViewSetting(this.element)

				await this.loadColumnsFromBE({
					view: this.isView ? this.element : null,
					tableId: !this.isView ? this.element.id : null,
				})

				await this.loadRelationsFromBE({
					viewId: this.isView ? this.element.id : null,
					tableId: !this.isView ? this.element.id : null,
					force: true,
				})

				this.serverPaged = pagesOnServer(this.element, rowsPagingThreshold())
				if (this.canReadData(this.element) && this.serverPaged) {
					await this.loadPage(1)
				} else if (this.canReadData(this.element)) {
					await this.loadRowsFromBE({
						viewId: this.isView ? this.element.id : null,
						tableId: !this.isView ? this.element.id : null,
					})
				} else {
					await this.removeRows({
						isView: this.isView,
						elementId: this.element.id,
					})
				}
				this.lastActiveElement = {
					id: this.element.id,
					isView: this.isView,
				}
				this.openActiveRow()
				this.localLoading = false
			}
		},
		/**
		 * Reads one page of rows through the api/2 rows listing, sorted, searched and filtered on the server.
		 *
		 * @param {number} page The page to read, starting at 1
		 * @param {boolean} again Whether the page is read again after rows changed, when it may now lie past the end
		 */
		async loadPage(page, again = false) {
			if (page < 1 || (!again && this.pages > 0 && page > this.pages)) {
				return
			}
			const request = ++this.pageRequest
			this.pageLoading = true
			const result = await this.loadRowsPageFromBE({
				viewId: this.isView ? this.element.id : null,
				tableId: !this.isView ? this.element.id : null,
				request: {
					page,
					limit: this.pageSize,
					sorting: listingSorting(this.viewSetting),
					search: this.viewSetting?.searchString ?? '',
					filters: this.viewSetting?.filter ?? [],
					columns: this.columns,
				},
			})
			if (request !== this.pageRequest) {
				return
			}
			this.pageLoading = false
			// the page lies past the end after rows were deleted, so the last page is shown
			if (result && again && result.pages > 0 && page > result.pages) {
				await this.loadPage(result.pages)
				return
			}
			if (result) {
				this.page = result.page
				this.pages = Math.max(result.pages, 1)
				this.total = result.total
				this.$nextTick(() => scrollToTop(this.$el))
			}
		},
		/**
		 * Shows another page of rows, unless one is still being read.
		 *
		 * @param {number} page the page to show, starting at 1
		 */
		goToPage(page) {
			if (!this.pageLoading) {
				this.loadPage(page)
			}
		},
		openActiveRow() {
			if (!this.activeRowId || !this.element) {
				return
			}
			const row = this.dataStore.getRows(this.isView, this.element.id).find(r => r.id === this.activeRowId)
			if (row) {
				emit('tables:row:edit', { row, columns: this.dataStore.getColumns(this.isView, this.element.id), isView: this.isView, elementId: this.element.id, element: this.element })
			}
		},
	},
}
</script>

<style scoped lang="scss">
.server-pager {
	display: flex;
	flex-wrap: wrap;
	align-items: center;
	justify-content: center;
	gap: var(--default-grid-baseline);
	padding: calc(2 * var(--default-grid-baseline));
}
</style>
