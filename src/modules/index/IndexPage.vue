<!--
  - SPDX-FileCopyrightText: 2026 Nextcloud GmbH and Nextcloud contributors
  - SPDX-License-Identifier: AGPL-3.0-or-later
-->
<template>
	<div class="index-page" data-cy="indexPage">
		<NcTextField v-if="path"
			:value.sync="search"
			:label="t('tables', 'Search rows')"
			trailing-button-icon="close"
			:show-trailing-button="search !== ''"
			data-cy="indexPageSearch"
			@trailing-button-click="search = ''" />
		<NcEmptyContent v-if="!path"
			:name="t('tables', 'Nothing to list')"
			:description="t('tables', 'The table or view of this page is no longer part of the application.')" />
		<NcLoadingIcon v-else-if="loading && rows.length === 0 && search === ''" :size="32" />
		<NcEmptyContent v-else-if="errorMessage"
			:name="t('tables', 'The rows could not be loaded')"
			:description="errorMessage" />
		<NcEmptyContent v-else-if="rows.length === 0"
			:name="search === '' ? t('tables', 'No rows') : t('tables', 'No rows match your search')" />
		<template v-else>
			<div class="index-page__scroll">
				<table class="index-page__table">
					<thead>
						<tr>
							<th v-for="column in columns" :key="column" scope="col">
								{{ titles[column] ?? column }}
							</th>
						</tr>
					</thead>
					<tbody>
						<tr v-for="(row, index) in rows" :key="row['@self'] ? row['@self'].id : index">
							<td v-for="column in columns" :key="column">
								{{ cellText(row[column]) }}
							</td>
						</tr>
					</tbody>
				</table>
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
import { generateOcsUrl, generateUrl } from '@nextcloud/router'
import { NcButton, NcEmptyContent, NcLoadingIcon, NcTextField } from '@nextcloud/vue'
import { columnsPath, columnTitles, listColumns, listingQuery, rowsPath } from './indexListing.js'

/**
 * The rows of the table or view an index page is bound to, one page at a time on the api/2
 * rows listing. A reader sees what the listing answers for them.
 */
export default {
	name: 'IndexPage',
	components: { NcButton, NcEmptyContent, NcLoadingIcon, NcTextField },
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
			search: '',
			searchTimer: null,
		}
	},
	computed: {
		path() {
			return rowsPath(this.context, this.page)
		},
		columns() {
			return listColumns(this.page, this.rows)
		},
	},
	watch: {
		search() {
			clearTimeout(this.searchTimer)
			this.searchTimer = setTimeout(() => this.load(1), 300)
		},
		path() {
			this.load(1)
			this.loadTitles()
		},
	},
	mounted() {
		this.load(1)
		this.loadTitles()
	},
	beforeUnmount() {
		clearTimeout(this.searchTimer)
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
					params: listingQuery(this.page, pageNumber, this.search),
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
				return
			}
			try {
				const response = await axios.get(generateUrl(route))
				this.titles = columnTitles(response.data)
			} catch (error) {
				this.titles = {}
			}
		},
		cellText(value) {
			if (value === null || value === undefined) {
				return ''
			}
			return typeof value === 'object' ? JSON.stringify(value) : String(value)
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

	&__table {
		width: 100%;
		border-collapse: collapse;

		th, td {
			padding: var(--default-grid-baseline) calc(var(--default-grid-baseline) * 2);
			text-align: start;
			border-bottom: 1px solid var(--color-border);
		}
	}

	&__paging {
		display: flex;
		align-items: center;
		justify-content: center;
		gap: calc(var(--default-grid-baseline) * 2);
	}
}
</style>
