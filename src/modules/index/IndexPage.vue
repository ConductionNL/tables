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
					data-cy="indexPageTable"
					@row-click="openSidebar"
					@row-context-menu="openMenu">
					<template #row-actions="{ row }">
						<NcActions v-if="actionsOf(row).length > 0"
							force-menu
							:open="menuRowId === row.id"
							:aria-label="t('tables', 'Actions of this row')"
							@update:open="setMenuOpen(row.id, $event)">
							<NcActionLink v-for="action in actionsOf(row)"
								:key="action.id"
								:href="hrefOf(action)"
								@click="onNavigate($event, action)">
								{{ t('tables', 'Open row') }}
							</NcActionLink>
						</NcActions>
					</template>
				</CnDataTable>
			</div>
			<div v-if="pointerMenu"
				class="index-page__pointer-menu"
				data-cy="indexPagePointerMenu"
				:style="{ left: pointerMenu.x + 'px', top: pointerMenu.y + 'px' }">
				<NcActions force-menu
					:open="true"
					:aria-label="t('tables', 'Actions of this row')"
					@update:open="closePointerMenu">
					<NcActionLink v-for="action in pointerMenu.actions"
						:key="action.id"
						:href="hrefOf(action)"
						@click="onNavigate($event, action)">
						{{ t('tables', 'Open row') }}
					</NcActionLink>
				</NcActions>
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
		<NcAppSidebar v-if="sidebarRow"
			:name="t('tables', 'Row')"
			data-cy="indexRowSidebar"
			@close="closeSidebar">
			<dl class="index-page__summary">
				<template v-for="line in sidebarLines" :key="line.key">
					<dt>
						{{ line.label }}
					</dt>
					<dd>
						{{ line.text }}
					</dd>
				</template>
			</dl>
			<NcButton v-for="action in sidebarActions"
				:key="action.id"
				:href="hrefOf(action)"
				@click="onNavigate($event, action)">
				{{ t('tables', 'Open row') }}
			</NcButton>
		</NcAppSidebar>
	</div>
</template>

<script>
import axios from '@nextcloud/axios'
import { getLocale } from '@nextcloud/l10n'
import { generateOcsUrl, generateUrl } from '@nextcloud/router'
import { CnDataTable } from '@conduction/nextcloud-vue'
import '@conduction/nextcloud-vue/dist/nextcloud-vue.base.css'
import { NcActionLink, NcActions, NcAppSidebar, NcButton, NcEmptyContent, NcLoadingIcon } from '@nextcloud/vue'
import { cellText, columnsByProperty } from './indexCells.js'
import { rowActions, rowSummary } from './indexRowActions.js'
import { columnsPath, columnTitles, listColumns, listingQuery, relationProperties, rowsPath } from './indexListing.js'

/**
 * The rows of the table or view an index page is bound to, one page at a time on the api/2
 * rows listing. A reader sees what the listing answers for them.
 */
export default {
	name: 'IndexPage',
	components: { CnDataTable, NcActionLink, NcActions, NcAppSidebar, NcButton, NcEmptyContent, NcLoadingIcon },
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
			menuRowId: null,
			pointerMenu: null,
			sidebarRowId: null,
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
		sidebarRow() {
			return this.rows.find(row => row['@self']?.id === this.sidebarRowId) ?? null
		},
		sidebarLines() {
			return rowSummary(this.tableColumns, this.columnDefinitions, this.sidebarRow, getLocale())
		},
		sidebarActions() {
			return rowActions(this.context, this.page, this.sidebarRow)
		},
		tableRows() {
			return this.rows.map((row, index) => {
				const cells = { id: row['@self'] ? row['@self'].id : index }
				for (const column of this.columns) {
					const definition = this.columnDefinitions[column]
					cells[column] = cellText(row[column], definition, getLocale())
				}
				return cells
			})
		},
	},
	watch: {
		async path() {
			await this.loadTitles()
			this.load(1)
		},
	},
	async mounted() {
		await this.loadTitles()
		this.load(1)
	},
	methods: {
		rowOf(tableRow) {
			return this.rows.find(row => row['@self']?.id === tableRow.id) ?? null
		},
		actionsOf(tableRow) {
			return rowActions(this.context, this.page, this.rowOf(tableRow))
		},
		hrefOf(action) {
			return this.$router.resolve(action.to).href
		},
		onNavigate(event, action) {
			event.preventDefault()
			this.menuRowId = null
			this.pointerMenu = null
			this.$router.push(action.to)
		},
		openMenu({ row, event }) {
			const actions = this.actionsOf(row)
			if (actions.length === 0) {
				return
			}
			this.menuRowId = null
			this.pointerMenu = { x: event?.clientX ?? 0, y: event?.clientY ?? 0, actions }
		},
		closePointerMenu(open) {
			if (!open) {
				this.pointerMenu = null
			}
		},
		setMenuOpen(rowId, open) {
			this.menuRowId = open ? rowId : null
		},
		openSidebar(payload) {
			const row = payload?.row ?? payload
			this.sidebarRowId = this.rowOf(row)?.['@self']?.id ?? null
		},
		closeSidebar() {
			this.sidebarRowId = null
		},
		async load(pageNumber) {
			if (!this.path) {
				return
			}
			const request = (this.request = (this.request ?? 0) + 1)
			this.loading = true
			this.errorMessage = null
			try {
				const response = await axios.get(generateOcsUrl(this.path), {
					params: listingQuery(this.page, pageNumber, relationProperties(this.columnDefinitions)),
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

	&__pointer-menu {
		position: fixed;
		width: 0;
		height: 0;

		:deep(.action-item__menutoggle) {
			visibility: hidden;
		}
	}

	&__summary {
		display: grid;
		grid-template-columns: max-content 1fr;
		gap: calc(var(--default-grid-baseline) * 2);

		dt {
			color: var(--color-text-maxcontrast);
		}

		dd {
			margin: 0;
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
