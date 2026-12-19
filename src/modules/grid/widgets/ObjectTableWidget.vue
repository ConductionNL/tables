<!--
  - SPDX-FileCopyrightText: 2026 Nextcloud GmbH and Nextcloud contributors
  - SPDX-License-Identifier: AGPL-3.0-or-later
-->
<template>
	<div class="object-table-widget" data-cy="objectTableWidget">
		<NcEmptyContent v-if="unavailable" :name="t('tables', 'This list is not available to you')" />
		<template v-else>
			<div class="object-table-widget__scroll">
				<table class="object-table-widget__table">
					<thead>
						<tr>
							<th v-for="column in shownColumns" :key="column.id" scope="col" :aria-sort="ariaSort(column)">
								<NcButton variant="tertiary-no-background"
									class="object-table-widget__sort"
									:aria-label="t('tables', 'Sort by {column}', { column: column.title })"
									@click="toggleSort(column)">
									{{ column.title }}<span v-if="sortField(column)" aria-hidden="true">{{ sortDescending ? ' ↓' : ' ↑' }}</span>
								</NcButton>
							</th>
						</tr>
					</thead>
					<tbody>
						<tr v-for="row in rows"
							:key="row.id"
							class="object-table-widget__row"
							tabindex="0"
							data-cy="objectTableRow"
							@click="open(row)"
							@keydown.enter.prevent="open(row)"
							@keydown.space.prevent="open(row)">
							<td v-for="column in shownColumns" :key="column.id">
								{{ cellText(row, column) }}
							</td>
						</tr>
					</tbody>
				</table>
				<p v-if="!loading && rows.length === 0" class="object-table-widget__empty">
					{{ t('tables', 'No rows') }}
				</p>
			</div>
			<div v-if="pages > 1" class="object-table-widget__pager">
				<NcButton :disabled="page <= 1 || loading" :aria-label="t('tables', 'Previous page')" @click="go(page - 1)">
					‹
				</NcButton>
				<span data-cy="objectTablePage">{{ t('tables', 'Page {page} of {pages}', { page, pages }) }}</span>
				<NcButton :disabled="page >= pages || loading" :aria-label="t('tables', 'Next page')" @click="go(page + 1)">
					›
				</NcButton>
			</div>
		</template>
	</div>
</template>

<script>
import { NcButton, NcEmptyContent } from '@nextcloud/vue'
import { translate as t } from '@nextcloud/l10n'
import { emit } from '@nextcloud/event-bus'
import { useTablesStore } from '../../../store/store.js'
import { parseCol } from '../../../shared/components/ncTable/mixins/columnParser.js'
import { fetchRowsPage } from '../../../shared/api/rowsListing.js'
import { cellText, chosenColumns, fetchColumns, nextSort, openRowLocation } from './listWidget.js'

/**
 * A light, read-only list of the rows of a table or view with the columns chosen in its
 * settings, one page at a time from the rows listing. A row opens in the row's page.
 */
export default {
	name: 'ObjectTableWidget',
	components: { NcButton, NcEmptyContent },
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
			sort: this.settings.sort ?? '',
			loading: false,
			unavailable: false,
			request: 0,
		}
	},
	computed: {
		shownColumns() {
			return chosenColumns(this.columns, this.settings.columns, 3)
		},
		sortDescending() {
			return this.sort.startsWith('-')
		},
	},
	watch: {
		target: 'reload',
		settings: 'reload',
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
		ariaSort(column) {
			if (!this.sortField(column)) {
				return 'none'
			}
			return this.sortDescending ? 'descending' : 'ascending'
		},
		async reload() {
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
				if (request === this.request) {
					this.rows = result.rows
					this.page = result.page
					this.pages = result.pages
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
		toggleSort(column) {
			this.sort = nextSort(this.sort, column)
			return this.go(1)
		},
		open(row) {
			this.$router.push(openRowLocation(this.$route, row.id)).catch(() => {})
			// the row modal the table views use; a detail page for the table takes its place once there is one
			const store = useTablesStore()
			const isView = this.target.type === 'view'
			emit('tables:row:edit', {
				row,
				columns: this.columns.map(parseCol),
				isView,
				element: isView ? store.getView(this.target.id) : store.getTable(this.target.id),
			})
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

	&__table {
		width: 100%;
		border-collapse: collapse;

		th, td {
			padding: var(--default-grid-baseline) calc(2 * var(--default-grid-baseline));
			text-align: start;
			border-bottom: 1px solid var(--color-border);
			overflow-wrap: anywhere;
		}
	}

	&__row {
		cursor: pointer;

		&:hover, &:focus-visible {
			background-color: var(--color-background-hover);
		}

		&:focus-visible {
			outline: 2px solid var(--color-main-text);
			outline-offset: -2px;
		}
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
