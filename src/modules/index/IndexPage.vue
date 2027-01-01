<!--
  - SPDX-FileCopyrightText: 2026 Nextcloud GmbH and Nextcloud contributors
  - SPDX-License-Identifier: AGPL-3.0-or-later
-->
<template>
	<div class="index-page" data-cy="indexPage">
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
			<div class="index-page__scroll">
				<CnDataTable :columns="tableColumns"
					:rows="tableRows"
					:loading="loading"
					row-key="id"
					data-cy="indexPageTable" />
			</div>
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
import { getLocale } from '@nextcloud/l10n'
import { generateOcsUrl, generateUrl } from '@nextcloud/router'
import { CnDataTable } from '@conduction/nextcloud-vue'
import { NcButton, NcEmptyContent, NcLoadingIcon } from '@nextcloud/vue'
import { cellText, columnsByProperty, relationsPath } from './indexCells.js'
import { columnsPath, columnTitles, listColumns, listingQuery, rowsPath } from './indexListing.js'

/**
 * The rows of the table or view an index page is bound to, one page at a time on the api/2
 * rows listing. A reader sees what the listing answers for them.
 */
export default {
	name: 'IndexPage',
	components: { CnDataTable, NcButton, NcEmptyContent, NcLoadingIcon },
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
			pageNumber: 1,
			pages: 1,
			loading: false,
			errorMessage: null,
			titles: {},
			columnDefinitions: {},
			relationLabels: {},
		}
	},
	computed: {
		path() {
			return rowsPath(this.context, this.page)
		},
		columns() {
			return listColumns(this.page, this.rows)
		},
		tableColumns() {
			return this.columns.map(column => ({ key: column, label: this.titles[column] ?? column }))
		},
		tableRows() {
			return this.rows.map((row, index) => {
				const cells = { id: row['@self'] ? row['@self'].id : index }
				for (const column of this.columns) {
					const definition = this.columnDefinitions[column]
					cells[column] = cellText(row[column], definition, this.relationLabels[definition?.id] ?? {}, getLocale())
				}
				return cells
			})
		},
	},
	watch: {
		path() {
			this.load(1)
			this.loadTitles()
		},
	},
	mounted() {
		this.load(1)
		this.loadTitles()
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
				const response = await axios.get(generateOcsUrl(this.path), {
					params: listingQuery(this.page, pageNumber),
				})
				if (request !== this.request) {
					return
				}
				const body = response.data.ocs.data
				this.rows = body.results
				this.pageNumber = body.page
				this.pages = body.pages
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
		async loadTitles() {
			const route = columnsPath(this.path)
			if (!route) {
				this.titles = {}
				this.columnDefinitions = {}
				this.relationLabels = {}
				return
			}
			try {
				const response = await axios.get(generateUrl(route))
				this.titles = columnTitles(response.data)
				this.columnDefinitions = columnsByProperty(response.data)
			} catch (error) {
				this.titles = {}
				this.columnDefinitions = {}
			}
			await this.loadRelationLabels()
		},
		async loadRelationLabels() {
			const route = relationsPath(this.path)
			const hasRelation = Object.values(this.columnDefinitions).some(column => column.type === 'relation')
			if (!route || !hasRelation) {
				this.relationLabels = {}
				return
			}
			try {
				const response = await axios.get(generateUrl(route))
				this.relationLabels = response.data ?? {}
			} catch (error) {
				this.relationLabels = {}
			}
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

	&__scroll {
		overflow-x: auto;
	}

	&__paging {
		display: flex;
		align-items: center;
		justify-content: center;
		gap: calc(var(--default-grid-baseline) * 2);
	}
}
</style>
