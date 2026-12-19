<!--
  - SPDX-FileCopyrightText: 2026 Nextcloud GmbH and Nextcloud contributors
  - SPDX-License-Identifier: AGPL-3.0-or-later
-->
<template>
	<div class="card-grid-widget" data-cy="cardGridWidget">
		<NcEmptyContent v-if="unavailable" :name="t('tables', 'This list is not available to you')" />
		<template v-else>
			<ul class="card-grid-widget__grid">
				<li v-for="card in cards" :key="card.id">
					<button type="button"
						class="card-grid-widget__card"
						data-cy="cardGridCard"
						@click="open(card.row)">
						<img v-if="card.image"
							class="card-grid-widget__image"
							:src="card.image"
							alt=""
							loading="lazy">
						<span class="card-grid-widget__title">{{ card.title }}</span>
						<span v-if="card.subtitle" class="card-grid-widget__subtitle">{{ card.subtitle }}</span>
					</button>
				</li>
			</ul>
			<p v-if="!loading && cards.length === 0" class="card-grid-widget__empty">
				{{ t('tables', 'No rows') }}
			</p>
			<div v-if="pages > 1" class="card-grid-widget__pager">
				<NcButton :disabled="page <= 1 || loading" :aria-label="t('tables', 'Previous page')" @click="go(page - 1)">
					‹
				</NcButton>
				<span data-cy="cardGridPage">{{ t('tables', 'Page {page} of {pages}', { page, pages }) }}</span>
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
import { fetchRowsPage } from '../../../shared/api/rowsListing.js'
import { cardOf, fetchColumns, openRow } from './listWidget.js'

/**
 * The rows of a table or view as cards with a title, a subtitle and an image, one page at a
 * time from the rows listing. A card opens its row.
 */
export default {
	name: 'CardGridWidget',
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
			loading: false,
			unavailable: false,
			request: 0,
		}
	},
	computed: {
		cards() {
			return this.rows.map(row => ({ id: row.id, row, ...cardOf(row, this.columns, this.settings) }))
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
		async reload() {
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
		open(row) {
			openRow(this.$router, this.$route, this.target, row, this.columns)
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

	&__card {
		display: flex;
		flex-direction: column;
		align-items: stretch;
		gap: var(--default-grid-baseline);
		width: 100%;
		height: 100%;
		margin: 0;
		padding: calc(2 * var(--default-grid-baseline));
		text-align: start;
		background-color: var(--color-main-background);
		border: 1px solid var(--color-border);
		border-radius: var(--border-radius-large);
		cursor: pointer;

		&:hover {
			background-color: var(--color-background-hover);
		}

		&:focus-visible {
			outline: 2px solid var(--color-main-text);
			outline-offset: 2px;
		}
	}

	&__image {
		width: 100%;
		aspect-ratio: 16 / 9;
		object-fit: cover;
		border-radius: var(--border-radius);
	}

	&__title {
		font-weight: bold;
		overflow-wrap: anywhere;
	}

	&__subtitle {
		color: var(--color-text-maxcontrast);
		overflow-wrap: anywhere;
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
