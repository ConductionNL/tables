<!--
  - SPDX-FileCopyrightText: 2026 Nextcloud GmbH and Nextcloud contributors
  - SPDX-License-Identifier: AGPL-3.0-or-later
-->
<template>
	<div class="related-rows-widget" data-cy="relatedRowsWidget">
		<NcEmptyContent v-if="!rowId" :name="t('tables', 'Open a row to see the rows related to it')" />
		<NcEmptyContent v-else-if="unavailable" :name="t('tables', 'These rows are not available to you')" />
		<template v-else>
			<p class="related-rows-widget__count" data-cy="relatedRowsCount">
				{{ n('tables', '{count} related row', '{count} related rows', total, { count: total }) }}
			</p>
			<ul>
				<NcListItem v-for="item in items"
					:key="item.id"
					:name="item.title"
					:details="item.subtitle"
					data-cy="relatedRow"
					@click="open(item.row)" />
			</ul>
			<div v-if="pages > 1" class="related-rows-widget__pager">
				<NcButton :disabled="page <= 1" :aria-label="t('tables', 'Previous page')" @click="load(page - 1)">
					‹
				</NcButton>
				<span>{{ t('tables', 'Page {page} of {pages}', { page, pages }) }}</span>
				<NcButton :disabled="page >= pages" :aria-label="t('tables', 'Next page')" @click="load(page + 1)">
					›
				</NcButton>
			</div>
		</template>
	</div>
</template>

<script>
import { NcButton, NcEmptyContent, NcListItem } from '@nextcloud/vue'
import { translate as t, translatePlural as n } from '@nextcloud/l10n'
import { fetchRowsPage } from '../../../shared/api/rowsListing.js'
import { cardOf, fetchColumns, openRow, relatedFilter } from './listWidget.js'

const PAGE_SIZE = 20

/**
 * The rows of the source that point at the open row through a relation column, read from the
 * rows listing, so only rows the viewer may read are listed and counted.
 */
export default {
	name: 'RelatedRowsWidget',
	components: { NcButton, NcEmptyContent, NcListItem },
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
			total: 0,
			page: 1,
			pages: 0,
			unavailable: false,
			request: 0,
		}
	},
	computed: {
		rowId() {
			return Number(this.$route.params.rowId) || null
		},
		items() {
			const columns = this.columns.filter(column => column.type !== 'relation')
			return this.rows.map(row => ({ id: row.id, row, ...cardOf(row, columns, { titleField: this.settings.titleField }) }))
		},
	},
	watch: {
		rowId: 'reload',
		target: 'reload',
		settings: 'reload',
	},
	mounted() {
		this.reload()
	},
	methods: {
		t,
		n,
		async reload() {
			if (!this.rowId) {
				return
			}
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
			await this.load(1)
		},
		async load(page) {
			const request = ++this.request
			try {
				const result = await fetchRowsPage(this.target, { page, limit: PAGE_SIZE, filter: relatedFilter(this.settings.relationField, this.rowId) })
				if (request === this.request) {
					this.rows = result.rows
					this.total = result.total
					this.page = result.page
					this.pages = result.pages
				}
			} catch (e) {
				if (request === this.request) {
					this.unavailable = true
				}
			}
		},
		open(row) {
			openRow(this.$router, this.$route, this.target, row, this.columns)
		},
	},
}
</script>

<style lang="scss" scoped>
.related-rows-widget {
	display: flex;
	flex-direction: column;
	height: 100%;
	min-width: 0;
	overflow-y: auto;
	padding: 0 var(--default-grid-baseline);

	&__count {
		color: var(--color-text-maxcontrast);
		padding: var(--default-grid-baseline);
	}

	&__pager {
		display: flex;
		align-items: center;
		justify-content: center;
		gap: calc(2 * var(--default-grid-baseline));
	}
}
</style>
