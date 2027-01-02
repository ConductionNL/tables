<!--
  - SPDX-FileCopyrightText: 2026 Nextcloud GmbH and Nextcloud contributors
  - SPDX-License-Identifier: AGPL-3.0-or-later
-->
<template>
	<div class="related-rows-widget" data-cy="relatedRowsWidget">
		<NcEmptyContent v-if="!rowId" :name="t('tables', 'Open a row to see the rows related to it')" />
		<NcEmptyContent v-else-if="unavailable" :name="t('tables', 'These rows are not available to you')" />
		<NcEmptyContent v-else-if="loadFailed" :name="t('tables', 'These rows could not be loaded')">
			<template #action>
				<NcButton data-cy="relatedRowsRetry" @click="reload">
					{{ t('tables', 'Try again') }}
				</NcButton>
			</template>
		</NcEmptyContent>
		<template v-else>
			<p class="related-rows-widget__count" data-cy="relatedRowsCount">
				{{ n('tables', '{count} related row', '{count} related rows', count, { count }) }}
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
					:to="item.link"
					data-cy="relatedRow"
					@click="item.link ? null : open(item.row)">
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
			<div v-if="listsIncoming && pages > 1" class="related-rows-widget__pager">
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
import { cardOf, fetchColumns, fetchRow, isAccessRefusal, openRow, pickableRows, relatedFilter, relationColumnOf, relationTargetsOf, writeRelation } from './listWidget.js'

const PAGE_SIZE = 20
const PICKER_SIZE = 20

/**
 * The rows of the source related to the open row. `in`: the rows whose relation column points
 * at the open row, read from the rows listing, so only rows the viewer may read are listed and
 * counted. `out`: the rows the open row's own relation column points at, each read on its own,
 * so a row the viewer may not read is left out. `both`: the two together, read only.
 */
export default {
	name: 'RelatedRowsWidget',
	components: { LinkOff, NcActionButton, NcButton, NcEmptyContent, NcListItem, NcSelect },
	mixins: [permissionsMixin],
	inject: {
		// The detail page route of a row, or null when the application has none for its table
		tablesRowLink: { default: () => () => null },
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
			outRows: [],
			openRelationColumn: null,
			total: 0,
			page: 1,
			pages: 0,
			unavailable: false,
			// a read failed for another reason than access, so it can be tried again
			loadFailed: false,
			request: 0,
			outRequest: 0,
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
		direction() {
			return this.settings.direction ?? 'in'
		},
		listsIncoming() {
			return this.direction === 'in' || this.direction === 'both'
		},
		listsOutgoing() {
			return this.direction === 'out' || this.direction === 'both'
		},
		shownRows() {
			const incoming = this.listsIncoming ? this.rows : []
			const listed = new Set(incoming.map(row => row.id))
			return [...incoming, ...this.outRows.filter(row => !listed.has(row.id))]
		},
		items() {
			return this.shownRows.map(row => this.itemOf(row))
		},
		count() {
			return (this.listsIncoming ? this.total : 0) + this.shownRows.length - (this.listsIncoming ? this.rows.length : 0)
		},
		relationColumn() {
			return relationColumnOf(this.columns, this.settings.relationField)
		},
		/**
		 * Whether the viewer may write the relation cells: the right to update rows of the
		 * table that holds the relation column. The server checks it again on every write.
		 */
		canEdit() {
			const column = this.editedColumn
			if (!column || this.refused) {
				return false
			}
			const table = useTablesStore().getTable(column.tableId)
			return table ? this.canUpdateData(table) : false
		},
		/**
		 * The relation column a write changes: the source's for `in`, the open row's for `out`.
		 * Both directions at once are read only, because a picked row could go either way.
		 */
		editedColumn() {
			if (this.direction === 'in') {
				return this.relationColumn
			}
			return this.direction === 'out' ? this.openRelationColumn : null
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
			// a write refused on another row says nothing about this one
			this.refused = false
			this.loadFailed = false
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
				this.unavailable = isAccessRefusal(e)
				this.loadFailed = !this.unavailable
				return
			}
			await Promise.all([
				this.listsIncoming ? this.load(1) : Promise.resolve(),
				this.loadOutgoing(),
			])
		},
		async loadOutgoing() {
			const request = ++this.outRequest
			if (!this.listsOutgoing) {
				this.outRows = []
				this.openRelationColumn = null
				return
			}
			try {
				const openRow = await fetchRow(this.rowId)
				const column = relationColumnOf(await fetchColumns({ type: 'table', id: openRow.tableId }), this.settings.relationField)
				const targets = column ? relationTargetsOf(openRow, column) : []
				const results = await Promise.allSettled(targets.map(id => fetchRow(id)))
				if (request !== this.outRequest) {
					return
				}
				this.openRelationColumn = column
				this.outRows = results
					.filter(result => result.status === 'fulfilled')
					.map(result => result.value)
					.filter(row => this.target.type !== 'table' || row.tableId === this.target.id)
			} catch (e) {
				if (request === this.outRequest) {
					this.openRelationColumn = null
					this.outRows = []
				}
			}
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
					this.unavailable = isAccessRefusal(e)
					this.loadFailed = !this.unavailable
				}
			}
		},
		open(row) {
			openRow(this.$router, this.$route, this.target, row, this.columns)
		},
		itemOf(row) {
			const columns = this.columns.filter(column => column.type !== 'relation')
			return { id: row.id, row, link: this.rowLink(row), ...cardOf(row, columns, { titleField: this.settings.titleField }) }
		},
		/**
		 * The detail page of the row's own table in this application, so a related row opens
		 * where its fields are shown and not on the page of the open row.
		 *
		 * @param {object} row a listed row
		 * @return {object|null} the route, or null when the application has no detail page for it
		 */
		rowLink(row) {
			if (row.tableId) {
				return this.tablesRowLink({ isView: false, elementId: row.tableId, rowId: row.id })
			}
			return this.tablesRowLink({ isView: this.target.type === 'view', elementId: this.target.id, rowId: row.id })
		},
		search: debounce(async function(text) {
			if (!this.canEdit) {
				return
			}
			this.searching = true
			try {
				const result = await fetchRowsPage(this.target, { page: 1, limit: PICKER_SIZE, search: text })
				const listed = new Set(this.shownRows.map(row => row.id))
				// `in` writes the picked row's own cell; `out` writes the open row's
				const written = this.direction === 'in' ? this.editedColumn : null
				this.candidates = pickableRows(result.rows, written, listed)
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
			const failure = t('tables', 'Could not add the relation')
			if (this.direction === 'out') {
				await this.write(this.rowId, { add: item.row.id }, failure)
			} else {
				await this.write(item.row.id, { add: this.rowId }, failure)
			}
			this.choice = null
		},
		async remove(row) {
			const failure = t('tables', 'Could not remove the relation')
			if (this.direction === 'out') {
				await this.write(this.rowId, { remove: row.id }, failure)
			} else {
				await this.write(row.id, { remove: this.rowId }, failure)
			}
		},
		async write(rowId, change, failure) {
			this.writing = true
			try {
				await writeRelation(this.editedColumn, rowId, change)
				await (this.direction === 'out' ? this.loadOutgoing() : this.load(this.page))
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
