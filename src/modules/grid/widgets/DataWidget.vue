<!--
  - SPDX-FileCopyrightText: 2026 Nextcloud GmbH and Nextcloud contributors
  - SPDX-License-Identifier: AGPL-3.0-or-later
-->
<template>
	<div class="data-widget">
		<p v-if="!target && editable" class="data-widget__empty" data-cy="dataWidgetPickSource">
			{{ t('tables', 'Pick a table or view in the widget settings') }}
		</p>
		<NcEmptyContent v-else-if="!target"
			class="data-widget__no-source"
			:name="t('tables', 'No table or view to show')"
			data-cy="dataWidgetNoSource">
			<template #icon>
				<TableOff :size="20" />
			</template>
		</NcEmptyContent>
		<NcLoadingIcon v-else-if="loading" :size="32" class="data-widget__loading" />
		<p v-else-if="!element" class="data-widget__empty" data-cy="dataWidgetLoadFailed">
			{{ t('tables', 'This table or view could not be loaded') }}
		</p>
		<RowWidget v-else-if="showsDetailRow" :settings="{ part: 'fields' }" />
		<template v-else>
			<CustomView v-if="isView"
				:show-title="showTitle"
				:view="shownElement"
				:columns="columns"
				:rows="rows"
				:view-setting="viewSetting"
				collapse-description
				@create-column="createColumn"
				@import="openImportModal"
				@download-csv="downloadCSV(null, false)"
				@download-filtered-csv="rows => downloadCSV(rows, true)"
				@toggle-share="openSidebar('tables:sidebar:sharing', 'sharing')"
				@show-integration="openSidebar('tables:sidebar:integration', 'integration')"
				@update:view-setting="setViewSetting" />
			<TableWrapper v-else
				:show-title="showTitle"
				:table="shownElement"
				:columns="columns"
				:rows="rows"
				:view-setting="viewSetting"
				@create-column="createColumn"
				@import="openImportModal"
				@import-scheme="openImportSchemeModal"
				@download-csv="downloadCSV(null, false)"
				@download-filtered-csv="rows => downloadCSV(rows, true)"
				@toggle-share="openSidebar('tables:sidebar:sharing', 'sharing')"
				@show-integration="openSidebar('tables:sidebar:integration', 'integration')"
				@update:view-setting="setViewSetting" />
			<div v-if="pages > 1 || total > rows.length"
				class="data-widget__pager"
				data-cy="dataWidgetPager">
				<NcPagination :page="page"
					:page-size="pageSize"
					:total-items="total"
					:aria-label="t('tables', 'Pages of rows')"
					@update:page="goToPage" />
				<span class="data-widget__pager-text" aria-live="polite">
					{{ n('tables', 'Page {page} of {pages}, {total} row', 'Page {page} of {pages}, {total} rows', total, { page, pages: Math.max(pages, 1), total }) }}
				</span>
				<span v-if="hasPageOnlyFilters" class="data-widget__pager-text" data-cy="dataWidgetPageOnlyFilters">
					{{ t('tables', 'Some filters apply to the rows of this page only.') }}
				</span>
			</div>
		</template>
	</div>
</template>

<script>
import { NcEmptyContent, NcLoadingIcon } from '@nextcloud/vue'
import NcPagination from '../../../shared/components/ncVue/NcPagination.vue'
import TableOff from 'vue-material-design-icons/TableOff.vue'
import { mapActions, mapState, storeToRefs } from 'pinia'
import { emit } from '@nextcloud/event-bus'
import { showError } from '@nextcloud/dialogs'
import { translate as t, translatePlural as n } from '@nextcloud/l10n'
import RowWidget from './RowWidget.vue'
import TableWrapper from '../../main/sections/TableWrapper.vue'
import CustomView from '../../main/sections/View.vue'
import { useTablesStore } from '../../../store/store.js'
import { useDataStore } from '../../../store/data.js'
import exportTableMixin from '../../../shared/components/ncTable/mixins/exportTableMixin.js'
import { Filters } from '../../../shared/components/ncTable/mixins/filter.js'
import { presetViewSetting, sortOnLoadedColumns, unlistedColumns, withQuickFilters } from '../../../shared/utils/viewSetting.js'
import { DEFAULT_PAGE_SIZE, listingSorting, pageOnlyFilters, rowsListingParams } from '../../../shared/api/rowsListing.js'
import { rowChangesOf } from './rowChanges.js'
import { showsDetailRow } from './detailRow.js'

/**
 * Shows the rows of one table or view of the application on a grid page, with the
 * components the start page uses.
 */
export default {
	name: 'DataWidget',
	components: {
		NcPagination,
		NcEmptyContent,
		NcLoadingIcon,
		RowWidget,
		TableOff,
		TableWrapper,
		CustomView,
	},
	mixins: [exportTableMixin],
	provide: {
		// The widget pages through the rows listing itself, so the table shows the page it gets
		serverPaging: true,
		// A row of the table layout opens on a click, as a card does
		tablesRowOpensOnClick: true,
	},
	inject: {
		gridDetailRow: { default: () => () => null },
	},
	props: {
		// The table or view to show, as {type: 'table'|'view', id}; null when the widget has none,
		// also when its table or view left the application
		target: {
			type: Object,
			default: null,
		},
		// The prompt to pick a target only shows while the page is edited
		editable: {
			type: Boolean,
			default: false,
		},
		// False inside a widget card, which shows the title of the table or view itself
		showTitle: {
			type: Boolean,
			default: true,
		},
		// Rows per page, read from the rows listing one page at a time
		pageSize: {
			type: Number,
			default: DEFAULT_PAGE_SIZE,
		},
		// The settings of the widget; titleField names the column that names a card
		settings: {
			type: Object,
			default: () => ({}),
		},
		// Sort rules of a list page, as [{columnId, mode}], used in place of the sort of the
		// table or view; empty keeps that sort
		sort: {
			type: Array,
			default: () => [],
		},
		// Column ids a list page shows; the other columns are hidden. Empty shows them all
		shownColumns: {
			type: Array,
			default: () => [],
		},
		// Text typed in the quick filters of a list page, by column id; a row is shown when
		// its cell in each of those columns contains the text
		quickFilterValues: {
			type: Object,
			default: () => ({}),
		},
	},
	setup() {
		const store = useDataStore()
		const { getColumns } = storeToRefs(store)
		return { getColumns }
	},
	data() {
		return {
			loading: false,
			loadFailed: false,
			viewSetting: {},
			// The table or view the view setting was started for
			seededFor: null,
			// The page of rows read from the rows listing
			pageRows: [],
			page: 1,
			pages: 0,
			total: 0,
			pageLoading: false,
		}
	},
	computed: {
		...mapState(useTablesStore, ['tables', 'views']),
		isView() {
			return this.target?.type === 'view'
		},
		targetId() {
			return this.target?.id ?? null
		},
		// The parent builds a new target object on every render, so changes are told by this key
		targetKey() {
			return this.target ? this.target.type + ':' + this.target.id : null
		},
		// What decides the rows and columns of a shown view; null for a table
		viewQueryKey() {
			if (!this.isView || !this.element) {
				return null
			}
			const { filter, sort, columns, columnSettings } = this.element
			return JSON.stringify({ filter, sort, columns, columnSettings })
		},
		element() {
			if (!this.targetId || this.loadFailed) {
				return null
			}
			return this.isView
				? this.views.find(view => view.id === this.targetId) ?? null
				: this.tables.find(table => table.id === this.targetId) ?? null
		},
		columns() {
			if (!this.targetId) {
				return []
			}
			return this.getColumns(this.isView, this.targetId) ?? []
		},
		// The table or view as the widget shows it: a title field of the widget that is a column of
		// it replaces the card title source; any other value leaves the element's own setting
		shownElement() {
			const titleField = parseInt(this.settings?.titleField ?? '')
			if (!this.element || !this.columns.some(column => column.id === titleField)) {
				return this.element
			}
			return { ...this.element, viewSettings: { ...this.element.viewSettings, cardTitleSource: titleField } }
		},
		// On the detail page of its table the widget shows the fields of the page's row
		showsDetailRow() {
			return showsDetailRow(this.target, this.gridDetailRow())
		},
		rows() {
			return this.pageRows
		},
		// Grows when a row of the shown table changes anywhere on the page
		rowChanges() {
			return rowChangesOf(this.target)
		},
		// Filters the rows listing cannot express, which the table applies to the rows of the page
		hasPageOnlyFilters() {
			return pageOnlyFilters(this.viewSetting?.filter, this.columns).length > 0
		},
		// What the server sorts, searches and filters the page by; the view's own filter and sort are its base
		pageQueryKey() {
			return JSON.stringify({
				sorting: listingSorting(this.viewSetting),
				search: this.viewSetting?.searchString ?? '',
				filters: this.viewSetting?.filter ?? [],
			})
		},
	},
	watch: {
		pageQueryKey(key, previous) {
			if (key !== previous && this.element) {
				this.loadPage(1).catch(() => {})
			}
		},
		// Leaving the detail row shows a page of rows, which was not read while it was shown
		showsDetailRow(shows) {
			if (!shows && this.element) {
				this.loadPage(1).catch(() => {})
			}
		},
		rowChanges() {
			if (this.element) {
				this.loadPage(this.page).catch(() => {})
			}
		},
		targetKey() {
			this.pageRows = []
			this.page = 1
			this.pages = 0
			this.total = 0
			this.load()
		},
		columns() {
			this.hideUnlistedColumns()
		},
		// A view saved from inside the widget, for example with a new filter, shows its new rows
		viewQueryKey(key) {
			if (key !== null && this.loadedViewQueryKey !== null && key !== this.loadedViewQueryKey) {
				this.load(true)
			}
		},
		// A loaded table or view starts in the sorting it is saved with. Loading it again keeps
		// what the viewer searched, filtered and sorted; only a change of its saved sorting
		// is taken over.
		element() {
			this.seedViewSetting()
		},
		quickFilterValues: {
			handler() {
				this.applyQuickFilters()
			},
			deep: true,
		},
		'element.sort'(sort, previous) {
			// A table that failed to load has no element; what the viewer did stays until it loads again
			if (!this.element || this.seededFor !== this.targetKey || this.sort.length > 0 || JSON.stringify(sort ?? []) === JSON.stringify(previous ?? [])) {
				return
			}
			const { presetSorting, ...viewSetting } = this.viewSetting
			this.viewSetting = { ...viewSetting, ...presetViewSetting(this.element) }
		},
	},
	created() {
		// Counts the loads, so a load that a newer one overtook leaves the state alone
		this.loadRequest = 0
		// The view query of the last finished load, null while loading
		this.loadedViewQueryKey = null
		// Counts the page reads, so an overtaken read leaves the page alone
		this.pageRequest = 0
		this.resizeObserver = null
	},
	mounted() {
		this.seedViewSetting()
		this.load()
		// The table sizes itself from --app-content-width, which is the width of the widget here
		this.resizeObserver = new ResizeObserver(entries => {
			const width = entries[0]?.contentRect.width ?? 0
			this.$el.style.setProperty('--app-content-width', `${width}px`)
		})
		this.resizeObserver.observe(this.$el)
	},
	beforeUnmount() {
		this.resizeObserver?.disconnect()
		this.resizeObserver = null
	},
	methods: {
		...mapActions(useTablesStore, ['loadContextTable', 'loadContextView', 'setActiveTableId', 'setActiveViewId', 'validateExportAccess']),
		...mapActions(useDataStore, ['fetchRowPage', 'loadColumnsFromBE', 'loadRelationsFromBE']),
		/**
		 * Loads the table or view with its columns, rows and relations.
		 *
		 * @param {boolean} force also load the relations when they were loaded before
		 */
		async load(force = false) {
			const request = ++this.loadRequest
			this.loadFailed = false
			this.loadedViewQueryKey = null
			if (!this.targetId) {
				this.loading = false
				return
			}
			// What the store already has stays on screen while it is fetched again
			this.loading = !this.element || this.pageRows.length === 0
			try {
				if (this.isView) {
					await this.loadContextView({ id: this.targetId })
					const view = this.views.find(view => view.id === this.targetId)
					if (view) {
						await Promise.all([
							this.loadColumnsFromBE({ view }),
							this.loadPage(1, force),
							this.loadRelationsFromBE({ viewId: view.id, force }),
						])
					}
				} else {
					await this.loadContextTable({ id: this.targetId })
					await Promise.all([
						this.loadColumnsFromBE({ view: null, tableId: this.targetId }),
						this.loadPage(1, force),
						this.loadRelationsFromBE({ tableId: this.targetId, force }),
					])
				}
				if (request === this.loadRequest) {
					this.loadedViewQueryKey = this.viewQueryKey
				}
			} catch {
				// The store already reported the error
				if (request === this.loadRequest) {
					this.loadFailed = true
				}
			} finally {
				if (request === this.loadRequest) {
					this.loading = false
				}
			}
		},
		/**
		 * Reads one page of rows through the store's cache of the api/2 rows listing, sorted, searched and filtered on the server.
		 *
		 * @param {number} page the page to read, starting at 1
		 * @param {boolean} force read from the server even when the store has the page
		 */
		async loadPage(page, force = false) {
			if (!this.target || this.showsDetailRow) {
				return
			}
			const target = this.targetKey
			const request = ++this.pageRequest
			this.pageLoading = true
			try {
				const result = await this.fetchRowPage({
					isView: this.isView,
					elementId: this.targetId,
					query: rowsListingParams({
						page,
						limit: this.pageSize,
						sorting: listingSorting(this.viewSetting),
						search: this.viewSetting?.searchString ?? '',
						filters: this.viewSetting?.filter ?? [],
						columns: this.columns,
					}),
					force,
				})
				if (request !== this.pageRequest || target !== this.targetKey) {
					return
				}
				if (result === null) {
					// The store already reported the error; the rows of an earlier query are not shown under it
					this.pageRows = []
					this.pages = 0
					this.total = 0
					throw new Error('The rows could not be read')
				}
				this.pageRows = result.results ?? []
				this.page = result.page ?? page
				this.pages = result.pages ?? 0
				this.total = result.total ?? 0
			} finally {
				if (request === this.pageRequest) {
					this.pageLoading = false
				}
			}
		},
		/**
		 * Shows another page of rows.
		 *
		 * @param {number} page the page to show
		 */
		goToPage(page) {
			if (page < 1 || (this.pages > 0 && page > this.pages)) {
				return
			}
			this.loadPage(page).catch(() => {})
		},
		/**
		 * Starts the view setting of the shown table or view, once for each.
		 */
		seedViewSetting() {
			if (!this.element || this.seededFor === this.targetKey) {
				return
			}
			this.seededFor = this.targetKey
			this.viewSetting = this.sort.length > 0 ? { presetSorting: [...this.sort] } : presetViewSetting(this.element)
			this.hideUnlistedColumns()
			this.applyQuickFilters()
		},
		/**
		 * Filters the rows by the text typed in the quick filters of a list page.
		 */
		applyQuickFilters() {
			const typed = Object.keys(this.quickFilterValues).length > 0
			if (!typed && !(this.viewSetting.filter ?? []).some(filter => filter.quick)) {
				return
			}
			this.viewSetting = withQuickFilters(this.viewSetting, this.quickFilterValues, Filters.Contains)
		},
		/**
		 * Hides the columns a list page does not show, once the columns are loaded.
		 */
		hideUnlistedColumns() {
			if (this.shownColumns.length === 0 || this.columns.length === 0) {
				return
			}
			const loadedIds = this.columns.map(column => column.id)
			const hiddenColumns = unlistedColumns(loadedIds, this.shownColumns)
			const setting = { ...this.viewSetting, hiddenColumns, pageHiddenColumns: hiddenColumns }
			if (this.sort.length > 0 && setting.presetSorting) {
				const sort = sortOnLoadedColumns(this.sort, loadedIds)
				setting.presetSorting = sort.length > 0 ? sort : presetViewSetting(this.element).presetSorting
			}
			this.viewSetting = setting
		},
		/**
		 * Takes the view setting the table view changed. Resetting the local adjustments keeps
		 * the columns, sort and quick filters of the list page.
		 *
		 * @param {object} setting the new view setting
		 */
		setViewSetting(setting) {
			this.viewSetting = setting
			if (Object.keys(setting ?? {}).length === 0) {
				this.seededFor = null
				this.seedViewSetting()
			}
		},
		/**
		 * Asks the app to open the create column dialog for the shown table or view.
		 */
		createColumn() {
			emit('tables:column:create', { isView: this.isView, element: this.element })
		},
		/**
		 * Asks the app to open the import dialog for the shown table or view.
		 */
		openImportModal() {
			emit('tables:modal:import', { element: this.element, isView: this.isView })
		},
		/**
		 * Asks the app to open the scheme import dialog for the shown table.
		 */
		openImportSchemeModal() {
			emit('tables:modal:table-scheme-import', { table: this.element })
		},
		/**
		 * Downloads rows of the shown table or view as CSV, after checking the user may still read it.
		 * The widget holds one page, so every row of the table or view, or every row that matches,
		 * is read from the server.
		 *
		 * @param {Array|null} rows the rows to download, or null to read them from the server
		 * @param {boolean} matching with null rows: only the rows that match the search and filters
		 */
		async downloadCSV(rows, matching) {
			const access = await this.validateExportAccess({ id: this.element.id, isView: this.isView })
			if (!access?.ok) {
				if (access?.reason === 'NO_ACCESS') {
					showError(t('tables', 'Your access was revoked. Reload the page to update your permissions.'))
				}
				return
			}
			try {
				const exported = rows ?? await this.serverRowsToExport(this.target, this.viewSetting, this.columns, matching)
				this.downloadCsv(exported, this.columns, this.element.title)
			} catch {
				showError(t('tables', 'The rows could not be exported.'))
			}
		},
		/**
		 * Opens a tab of the sidebar for the shown table or view, which the sidebar shows as the
		 * active element.
		 *
		 * @param {string} event the event bus event that opens the tab
		 * @param {string} tab the tab to open
		 */
		openSidebar(event, tab) {
			if (this.isView) {
				this.setActiveViewId(this.targetId)
			} else {
				this.setActiveTableId(this.targetId)
			}
			emit(event, { open: true, tab })
		},
	},
}
</script>

<style lang="scss" scoped>
.data-widget {
	height: 100%;
	overflow: auto;

	&__loading {
		margin: calc(4 * var(--default-grid-baseline)) auto;
	}

	&__empty {
		padding: calc(3 * var(--default-grid-baseline));
		color: var(--color-text-maxcontrast);
	}

	&__no-source {
		margin-top: calc(4 * var(--default-grid-baseline));
	}

	&__pager {
		display: flex;
		flex-wrap: wrap;
		align-items: center;
		justify-content: center;
		gap: var(--default-grid-baseline);
		padding: calc(2 * var(--default-grid-baseline));
	}

	&__pager-text {
		color: var(--color-text-maxcontrast);
	}

	:deep(h1) {
		font-size: unset;
		font-size: revert;
	}

	// The title bar of the table lines up with the widget instead of the page
	:deep(.row.first-row) {
		margin-inline-start: 0;
		padding-inline-start: 20px;
	}

	// Without the title row of the table or view, its sticky options and head move up by its height
	&:not(:has(.first-row)) {
		:deep(.options.row) {
			top: 0;
		}

		:deep(thead) {
			top: 48px;
		}
	}
}
</style>
