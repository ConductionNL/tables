<!--
  - SPDX-FileCopyrightText: 2026 Nextcloud GmbH and Nextcloud contributors
  - SPDX-License-Identifier: AGPL-3.0-or-later
-->
<template>
	<div class="index-page" data-cy="indexPage">
		<IndexActionsBar v-if="path" :total="total" :shown="rows.length">
			<NcButton data-cy="indexSidebarToggle" @click="sidebarOpen = !sidebarOpen">
				{{ t('tables', 'Filters and columns') }}
			</NcButton>
		</IndexActionsBar>
		<IndexSidebar v-if="sidebarOpen && path"
			:columns="allColumns"
			:shown="shownKeys"
			@close="sidebarOpen = false"
			@search="applySearch"
			@toggle="toggle" />
		<NcEmptyContent v-if="!path"
			:name="t('tables', 'Nothing to list')"
			:description="t('tables', 'The table or view of this page is no longer part of the application.')" />
		<NcLoadingIcon v-else-if="loading && rows.length === 0" :size="32" />
		<NcEmptyContent v-else-if="errorMessage"
			:name="t('tables', 'The rows could not be loaded')"
			:description="errorMessage" />
		<NcEmptyContent v-else-if="rows.length === 0"
			:name="t('tables', 'No rows')" />
		<template v-else>
			<IndexTable :column-definitions="shownColumns" :rows="rows" :row-actions="actionsOf" />
			<nav class="index-page__paging" :aria-label="t('tables', 'Pages of rows')">
				<NcButton :disabled="pageNumber <= 1 || loading" data-cy="indexPagePrevious" @click="load(pageNumber - 1)">
					{{ t('tables', 'Previous') }}
				</NcButton>
				<span data-cy="indexPagePosition">{{ t('tables', 'Page {page} of {pages}', { page: pageNumber, pages }) }}</span>
				<NcButton :disabled="pageNumber >= pages || loading" data-cy="indexPageNext" @click="load(pageNumber + 1)">
					{{ t('tables', 'Next') }}
				</NcButton>
			</nav>
		</template>
	</div>
</template>

<script>
import axios from '@nextcloud/axios'
import { generateOcsUrl } from '@nextcloud/router'
import { NcButton, NcEmptyContent, NcLoadingIcon } from '@nextcloud/vue'
import IndexActionsBar from './IndexActionsBar.vue'
import IndexSidebar from './IndexSidebar.vue'
import IndexTable from './IndexTable.vue'
import { searchTerm, toggleColumn } from './indexSidebarState.js'
import { columnKey, extendParameter } from './indexCells.js'
import { rowActions } from './indexRowActions.js'
import { columnsPath, listColumns, listingQuery, rowsPath } from './indexListing.js'

/**
 * The rows of the table or view an index page is bound to, one page at a time on the api/2
 * rows listing. A reader sees what the listing answers for them.
 */
export default {
	name: 'IndexPage',
	components: { IndexActionsBar, IndexSidebar, IndexTable, NcButton, NcEmptyContent, NcLoadingIcon },
	props: {
		context: {
			type: Object,
			required: true,
		},
		page: {
			type: Object,
			required: true,
		},
	},
	data() {
		return {
			rows: [],
			tableColumns: [],
			sidebarOpen: false,
			search: null,
			chosenKeys: null,
			loadedColumnsPath: null,
			pageNumber: 1,
			pages: 1,
			total: undefined,
			loading: false,
			errorMessage: null,
		}
	},
	computed: {
		path() {
			return rowsPath(this.context, this.page)
		},
		columns() {
			const named = this.page?.settings?.columns
			if (!Array.isArray(named) && this.tableColumns.length > 0) {
				return this.tableColumns.map(columnKey)
			}
			return listColumns(this.page, this.rows)
		},
		allColumns() {
			return this.tableColumns.map(column => ({ key: columnKey(column), title: column.title }))
		},
		shownKeys() {
			return this.chosenKeys ?? this.columns
		},
		shownColumns() {
			const byKey = new Map(this.tableColumns.map(column => [columnKey(column), column]))
			return this.shownKeys.map(name => byKey.get(name) ?? { id: name, technicalName: name, title: name, type: 'text' })
		},
	},
	watch: {
		path() {
			this.load(1)
		},
	},
	mounted() {
		this.load(1)
	},
	methods: {
		async load(pageNumber) {
			if (!this.path) {
				return
			}
			const request = (this.request = (this.request ?? 0) + 1)
			this.loading = true
			this.errorMessage = null
			try {
				await this.loadColumns()
				const response = await axios.get(generateOcsUrl(this.path), {
					params: listingQuery(this.page, pageNumber, extendParameter(this.shownColumns), this.search),
				})
				if (request !== this.request) {
					return
				}
				const body = response.data.ocs.data
				this.rows = body.results
				this.pageNumber = body.page
				this.pages = body.pages
				this.total = body.total
			} catch (error) {
				if (request === this.request) {
					this.errorMessage = error.response?.data?.ocs?.data?.message ?? error.message
				}
			} finally {
				if (request === this.request) {
					this.loading = false
				}
			}
		},
		actionsOf(row) {
			return rowActions(this.context, this.page, row).map(action => ({ ...action, label: this.t('tables', 'Open row') }))
		},
		applySearch(term) {
			this.search = searchTerm(term)
			this.load(1)
		},
		toggle(key) {
			this.chosenKeys = toggleColumn(this.columns, this.shownKeys, key)
			this.load(this.pageNumber)
		},
		async loadColumns() {
			const path = columnsPath(this.context, this.page)
			if (!path || this.loadedColumnsPath === path) {
				return
			}
			const response = await axios.get(generateOcsUrl(path))
			this.tableColumns = response.data.ocs.data
			this.loadedColumnsPath = path
		},
	},
}
</script>

<style lang="scss" scoped>
.index-page {
	display: flex;
	flex-direction: column;
	gap: calc(var(--default-grid-baseline) * 2);
	min-width: 0;

	&__paging {
		display: flex;
		align-items: center;
		justify-content: center;
		gap: calc(var(--default-grid-baseline) * 2);
	}
}
</style>
