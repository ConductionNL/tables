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
			<NcSelect v-if="canEdit"
				v-model="choice"
				class="related-rows-widget__picker"
				data-cy="relatedRowPicker"
				:input-label="t('tables', 'Add a related row')"
				:placeholder="t('tables', 'Search a row to link')"
				:options="candidates"
				:loading="searching"
				:filterable="false"
				:disabled="writing"
				label="title"
				@search="search"
				@open="search('')"
				@update:model-value="add" />
			<ul>
				<NcListItem v-for="item in items"
					:key="item.id"
					:name="item.title"
					:details="item.subtitle"
					:force-display-actions="canEdit"
					data-cy="relatedRow"
					@click="open(item.row)">
					<template v-if="canEdit" #actions>
						<NcActionButton :disabled="writing" data-cy="relatedRowRemove" @click="remove(item.row)">
							<template #icon>
								<LinkOff :size="20" />
							</template>
							{{ t('tables', 'Remove relation to {title}', { title: item.title }) }}
						</NcActionButton>
					</template>
				</NcListItem>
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
import { NcActionButton, NcButton, NcEmptyContent, NcListItem, NcSelect } from '@nextcloud/vue'
import { showError } from '@nextcloud/dialogs'
import { translate as t, translatePlural as n } from '@nextcloud/l10n'
import LinkOff from 'vue-material-design-icons/LinkOff.vue'
import debounce from 'debounce'
import { fetchRowsPage } from '../../../shared/api/rowsListing.js'
import permissionsMixin from '../../../shared/components/ncTable/mixins/permissionsMixin.js'
import { useTablesStore } from '../../../store/store.js'
import { cardOf, fetchColumns, openRow, relatedFilter, relationColumnOf, writeRelation } from './listWidget.js'

const PAGE_SIZE = 20
const PICKER_SIZE = 20

/**
 * The rows of the source that point at the open row through a relation column, read from the
 * rows listing, so only rows the viewer may read are listed and counted.
 */
export default {
	name: 'RelatedRowsWidget',
	components: { LinkOff, NcActionButton, NcButton, NcEmptyContent, NcListItem, NcSelect },
	mixins: [permissionsMixin],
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
			choice: null,
			candidates: [],
			searching: false,
			writing: false,
			refused: false,
		}
	},
	computed: {
		rowId() {
			return Number(this.$route.params.rowId) || null
		},
		items() {
			return this.rows.map(row => this.itemOf(row))
		},
		relationColumn() {
			return relationColumnOf(this.columns, this.settings.relationField)
		},
		/**
		 * Whether the viewer may write the relation cells: the right to update rows of the
		 * table that holds the relation column. The server checks it again on every write.
		 */
		canEdit() {
			if (!this.relationColumn || this.refused || (this.settings.direction ?? 'in') !== 'in') {
				return false
			}
			const table = useTablesStore().getTable(this.relationColumn.tableId)
			return table ? this.canUpdateData(table) : false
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
		itemOf(row) {
			const columns = this.columns.filter(column => column.type !== 'relation')
			return { id: row.id, row, ...cardOf(row, columns, { titleField: this.settings.titleField }) }
		},
		search: debounce(async function(text) {
			if (!this.canEdit) {
				return
			}
			this.searching = true
			try {
				const result = await fetchRowsPage(this.target, { page: 1, limit: PICKER_SIZE, search: text })
				const listed = new Set(this.rows.map(row => row.id))
				this.candidates = result.rows
					.filter(row => !listed.has(row.id))
					.map(row => this.itemOf(row))
			} catch (e) {
				this.candidates = []
			} finally {
				this.searching = false
			}
		}, 300),
		async add(item) {
			if (!item) {
				return
			}
			await this.write(item.row, this.rowId, t('tables', 'Could not add the relation'))
			this.choice = null
		},
		async remove(row) {
			await this.write(row, null, t('tables', 'Could not remove the relation'))
		},
		async write(row, targetRowId, failure) {
			this.writing = true
			try {
				await writeRelation(this.relationColumn, row.id, targetRowId)
				await this.load(this.page)
			} catch (e) {
				if (e?.response?.status === 403) {
					this.refused = true
					showError(t('tables', 'You may not change the relations of these rows'))
				} else {
					showError(failure)
				}
			} finally {
				this.writing = false
			}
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

	&__picker {
		width: 100%;
		margin-bottom: var(--default-grid-baseline);
	}

	&__pager {
		display: flex;
		align-items: center;
		justify-content: center;
		gap: calc(2 * var(--default-grid-baseline));
	}
}
</style>
