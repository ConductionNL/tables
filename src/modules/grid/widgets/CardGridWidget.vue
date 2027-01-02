<!--
  - SPDX-FileCopyrightText: 2026 Nextcloud GmbH and Nextcloud contributors
  - SPDX-License-Identifier: AGPL-3.0-or-later
-->
<template>
	<div class="card-grid-widget" data-cy="cardGridWidget">
		<NcEmptyContent v-if="unavailable" :name="t('tables', 'This list is not available to you')" />
		<template v-else>
			<ul class="card-grid-widget__grid">
				<li v-for="card in cards"
					:key="card.id"
					data-cy="cardGridCard"
					@click.exact="open(card.row)">
					<NcCard :label="card.title"
						:description="card.subtitle || undefined"
						:heading-level="4"
						:to="rowLocation(card.row)">
						<img v-if="card.image"
							class="card-grid-widget__image"
							:src="card.image"
							alt=""
							loading="lazy">
					</NcCard>
				</li>
			</ul>
			<p v-if="!loading && cards.length === 0" class="card-grid-widget__empty">
				{{ t('tables', 'No rows') }}
			</p>
			<NcPagination v-if="pages > 1"
				class="card-grid-widget__pager"
				data-cy="cardGridPager"
				:page="page"
				:page-size="Number(settings.pageSize) || 10"
				:total-items="total"
				@update:page="go" />
		</template>
	</div>
</template>

<script>
import { NcEmptyContent } from '@nextcloud/vue'
import NcCard from '../../../shared/components/ncVue/NcCard.vue'
import NcPagination from '../../../shared/components/ncVue/NcPagination.vue'
import { translate as t } from '@nextcloud/l10n'
import { fetchRowsPage } from '../../../shared/api/rowsListing.js'
import { cardOf, fetchColumns, openRow, rowDestination } from './listWidget.js'
import { rowChangesOf } from './rowChanges.js'

/**
 * The rows of a table or view as cards with a title, a subtitle and an image, one page at a
 * time from the rows listing. A card opens its row.
 */
export default {
	name: 'CardGridWidget',
	components: { NcCard, NcEmptyContent, NcPagination },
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
			loading: false,
			unavailable: false,
			request: 0,
			// the target and settings the list was last read for
			loadedConfig: null,
		}
	},
	computed: {
		configKey() {
			return JSON.stringify([this.target, this.settings])
		},
		sourceKey() {
			return JSON.stringify([this.configKey, rowChangesOf(this.target)])
		},
		cards() {
			return this.rows.map(row => ({ id: row.id, row, ...cardOf(row, this.columns, this.settings) }))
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
		// A changed row keeps the reader on their page; a changed source or setting starts over
		refresh() {
			return this.configKey === this.loadedConfig ? this.go(this.page) : this.reload()
		},
		async reload() {
			this.loadedConfig = this.configKey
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
				const result = await fetchRowsPage(this.target, { page, limit: Number(this.settings.pageSize) || 10, sortField: this.settings.sort ?? '' })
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
		rowLocation(row) {
			return rowDestination(this.$route, this.target, row.id, this.tablesRowLink).location
		},
		open(row) {
			openRow(this.$router, this.$route, this.target, row, this.columns, this.tablesRowLink)
		},
	},
}
</script>

<style lang="scss" scoped>
.card-grid-widget {
	display: flex;
	flex-direction: column;
	height: 100%;
	min-width: 0;
	overflow-y: auto;

	&__grid {
		display: grid;
		grid-template-columns: repeat(auto-fill, minmax(min(100%, 12em), 1fr));
		gap: calc(2 * var(--default-grid-baseline));
		padding: calc(2 * var(--default-grid-baseline));
	}

	&__image {
		width: 100%;
		aspect-ratio: 16 / 9;
		object-fit: cover;
		border-radius: var(--border-radius);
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
